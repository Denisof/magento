<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Plugin\SalesRule;

use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;

/**
 * FR-8, against a real, ACTIVE, site-wide cart price rule and the real discount collector.
 *
 * The whole of FR-8 is a PAIR of facts, and either one alone is worthless:
 *
 *   - a MATERIALIZED quote gets ZERO discount — the business already negotiated the price down once
 *     and must not pay for it twice, and a stacked discount would move `base_subtotal` and make bolt
 *     007's ADR-012 verification abort the activation of a perfectly good offer;
 *   - an ORDINARY cart with the same product, in the same store, on the same request, still gets its
 *     10% — proving the module disabled the rule for LOCKED CARTS, not for the shop.
 *
 * The rule fixture is unconditional on purpose (see _files/cart_rule_10_percent_off_everything.php):
 * a rule that failed to apply for its own reasons would let the first half of the pair pass while
 * proving nothing at all. The second half is what stops that.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ExcludeMaterializedQuotesTest extends QuoteTotalsIntegrationTestCase
{
    /**
     * The pair. Same store, same product, same negotiated prices, same live 10%-off-everything rule:
     * the locked cart is untouched, the ordinary cart is discounted.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/cart_rule_10_percent_off_everything.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testAMaterializedQuoteIsExcludedFromASiteWideRuleAndAnOrdinaryCartIsNot(): void
    {
        // --- the locked cart ---
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal(
            $locked,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_NONE]]
        );
        $this->recollect($locked);

        // --- the ordinary cart, identical in every other respect ---
        $ordinary = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->recollect($ordinary);

        $lockedAddress = $this->addressOf($locked);
        $ordinaryAddress = $this->addressOf($ordinary);

        // The rule is alive and it bites: 10% of 160.00 off the ordinary cart. (The address carries the
        // discount as a NEGATIVE total amount — Discount::aggregateItemDiscount() adds -discount — so
        // -16.00 is a discount granted, and 0.0 is a discount refused.)
        self::assertEqualsWithDelta(
            -16.0,
            (float)$ordinaryAddress->getBaseDiscountAmount(),
            0.001,
            'The site-wide rule did not discount an ordinary cart, so this test proves nothing yet.'
        );

        // ...and it does not touch the negotiated one.
        self::assertEqualsWithDelta(
            0.0,
            (float)$lockedAddress->getBaseDiscountAmount(),
            0.001,
            'A cart price rule stacked on top of prices the sales side already negotiated down.'
        );
        self::assertEqualsWithDelta(0.0, (float)$lockedAddress->getDiscountAmount(), 0.001);
        self::assertSame('', (string)$lockedAddress->getDiscountDescription());

        // The negotiated money is exactly what was agreed — which is FR-8's actual point, and the
        // condition bolt 007's activation check will refuse to proceed without (ADR-012).
        self::assertEqualsWithDelta(160.0, (float)$locked->getBaseSubtotal(), 0.001);
        self::assertEqualsWithDelta(
            $proposal->getGrandTotal(),
            (float)$locked->getBaseSubtotal() + $this->feeBaseAmount($locked),
            0.001,
            'ADR-012 must still hold with a live cart price rule in the store.'
        );

        // The mechanism, stated once: core's own "this line receives no cart-rule benefit" flag, on the
        // items of the locked cart only. Nothing in the module re-implements a discount. The flag stays
        // raised for the rest of the pipeline, which is exactly why free shipping is refused too — see
        // testAMaterializedQuoteReceivesNoCartRuleBenefitsAtAllIncludingFreeShipping.
        foreach ($locked->getAllItems() as $item) {
            self::assertTrue((bool)$item->getNoDiscount(), 'Every item of a locked cart is no_discount.');
        }
        foreach ($ordinary->getAllItems() as $item) {
            self::assertFalse((bool)$item->getNoDiscount(), 'An ordinary cart is left entirely alone.');
        }
    }

    /**
     * The exclusion survives a re-collect, because a checkout re-collects.
     *
     * The plugin fires before EVERY Discount::collect(), so the second and third pass of the checkout
     * cannot quietly re-admit a discount the first pass excluded.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/cart_rule_10_percent_off_everything.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testTheExclusionHoldsAcrossRepeatedCollects(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);

        for ($run = 1; $run <= 3; $run++) {
            $this->recollect($locked);
            self::assertEqualsWithDelta(
                0.0,
                (float)$this->addressOf($locked)->getBaseDiscountAmount(),
                0.001,
                sprintf('A discount appeared on collect #%d of a locked cart.', $run)
            );
            self::assertEqualsWithDelta(160.0, (float)$locked->getBaseSubtotal(), 0.001);
        }
    }

    /**
     * A MATERIALIZED QUOTE RECEIVES NO CART-RULE BENEFIT AT ALL — INCLUDING FREE SHIPPING.
     *
     * This is a deliberate decision, and it corrects what ADR-012 and ddd-02 originally claimed. They
     * said a free-shipping rule would still apply to a materialized quote, on the reasoning that
     * `no_discount` excludes only ITEM discounts and carriage was never negotiated. That is not what
     * `no_discount` means to Magento. Free shipping is not implemented in Magento_SalesRule at all; it
     * lives in Magento_OfflineShipping, and `OfflineShipping\Model\Quote\Address\FreeShipping
     * ::isFreeShipping()` opens with:
     *
     *     foreach ($items as $item) {
     *         if ($item->getNoDiscount()) {
     *             $addressFreeShipping = false;
     *             $item->setFreeShipping(false);
     *             continue;                    // processFreeShipping() is never reached
     *         }
     *
     * `no_discount` is core's single flag for "this line receives no cart-rule BENEFIT", and free
     * shipping is one of those benefits. THE DECISION: we keep core's semantics. A materialized
     * proposal is the complete commercial agreement — the negotiated prices ARE the deal — and no
     * automatic rule adds anything on top of it. Carving free shipping back out would mean lowering the
     * flag between the discount collector (300) and the shipping collector (350), which is fragile and
     * breaks the day core reorders them.
     *
     * THE COST, STATED RATHER THAN HIDDEN: a customer holding a negotiated quote does NOT get a
     * site-wide free-shipping promotion that an ordinary customer would get. That is a visible product
     * consequence, and a trade-off, not an oversight.
     *
     * Both halves are asserted, so the day someone lowers the flag this test fails rather than the
     * customer: the SAME rule DOES waive carriage on an ordinary cart.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/cart_rule_free_shipping_everything.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testAMaterializedQuoteReceivesNoCartRuleBenefitsAtAllIncludingFreeShipping(): void
    {
        $ordinary = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->recollect($ordinary);

        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal(
            $locked,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_NONE]]
        );
        $this->recollect($locked);

        // The control: the rule really does waive carriage in this store, on a cart nobody negotiated.
        self::assertEqualsWithDelta(
            0.0,
            (float)$this->addressOf($ordinary)->getBaseShippingAmount(),
            0.001,
            'The free-shipping rule did not waive carriage on an ordinary cart; the fixture is broken '
            . 'and the other half of this test would prove nothing.'
        );
        self::assertSame(1, (int)$this->addressOf($ordinary)->getFreeShipping());

        // The decision: the negotiated cart pays for its carriage. The benefit is refused with the
        // discount, because to Magento they are one and the same exclusion.
        self::assertGreaterThan(
            0.0,
            (float)$this->addressOf($locked)->getBaseShippingAmount(),
            'A materialized quote must receive NO cart-rule benefit, free shipping included.'
        );
        self::assertSame(0, (int)$this->addressOf($locked)->getFreeShipping());

        // And the thing FR-8 actually exists for is intact: the negotiated money is untouched.
        self::assertEqualsWithDelta(160.0, (float)$locked->getBaseSubtotal(), 0.001);
        self::assertEqualsWithDelta(0.0, (float)$this->addressOf($locked)->getBaseDiscountAmount(), 0.001);
    }

    /**
     * WHY the test above reads the way it does: `no_discount` is what refuses the free shipping, and it
     * is CORE that reads it that way — this module is not even in the picture here.
     *
     * The experiment isolates the flag. Two ORDINARY carts, no proposal on either, so
     * ExcludeMaterializedQuotes never runs and never sets anything. The only difference between them is
     * that one has `no_discount` set on its item BY HAND. If the flagged cart loses its free shipping,
     * then the cause of the behaviour above is core's meaning of the flag and not our plugin's wiring,
     * not the fixture, and not the totals order.
     *
     * Kept as a permanent test because it is the evidence behind a decision that will look wrong to the
     * next reader — and because if a future Magento release makes `no_discount` mean "item discounts
     * only" after all, this is the test that will tell us the decision can be revisited.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/cart_rule_free_shipping_everything.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testCoreItselfRefusesFreeShippingToAnyItemFlaggedNoDiscount(): void
    {
        $unflagged = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->recollect($unflagged);

        $flaggedByHand = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        foreach ($flaggedByHand->getAllItems() as $item) {
            $item->setNoDiscount(true);
        }
        $this->recollect($flaggedByHand);

        self::assertEqualsWithDelta(
            0.0,
            (float)$this->addressOf($unflagged)->getBaseShippingAmount(),
            0.001,
            'The rule waives carriage for an ordinary, unflagged cart.'
        );

        self::assertGreaterThan(
            0.0,
            (float)$this->addressOf($flaggedByHand)->getBaseShippingAmount(),
            'Core refuses free shipping to a no_discount item — OfflineShipping\Model\Quote\Address'
            . '\FreeShipping::isFreeShipping() skips it before processFreeShipping() is ever reached. '
            . 'No proposal, no plugin, no module: the flag alone does this.'
        );
        self::assertSame(0, (int)$this->addressOf($flaggedByHand)->getFreeShipping());
    }
}
