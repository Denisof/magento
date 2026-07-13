<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Total\Quote;

use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The fee collector, against the REAL totals pipeline — the only place it can be proved.
 *
 * A unit test can prove that collect() calls setTotalAmount() with 25.0. It cannot prove that 25.0
 * survives Grand::collect, that core's tax engine taxes it, that a second collectTotals() does not
 * make it 50, or that an ordinary cart pays nothing for the privilege. Those are properties of the
 * PIPELINE, and this file exercises the pipeline: every test below runs a real collectTotals() on a
 * real, persisted quote with real addresses, a real carrier and a real tax rate.
 *
 * The invariant that governs the whole bolt (ADR-012):
 *
 *     quote.base_subtotal + <fee segment base amount>  ==  proposal.grand_total
 *
 * NOT base_grand_total, which additionally carries tax and shipping — neither of which was ever
 * negotiated, and neither of which can be known when a sales rep writes an offer. Bolt 007's
 * post-flight verification is this line; if it does not hold here, bolt 007 cannot be built.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ProposalFeeTest extends QuoteTotalsIntegrationTestCase
{
    /**
     * The fee reaches the totals as its own segment, with its own money and its own negotiated label,
     * and it sits where sales.xml says it sits: after the subtotal it must not disturb, before the tax
     * that has to see it.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testFeeLandsInTheTotalsAsItsOwnSegment(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal(
            $quote,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_TAXABLE]]
        );

        $this->recollect($quote);

        $segment = $this->feeSegment($quote);
        self::assertNotNull($segment, 'The proposal has a fee, so the totals must carry a fee segment.');
        self::assertSame(self::FEE_CODE, $segment->getCode());
        // Rendered, because the title must be a Phrase: TotalsConverter drops a plain-string title
        // and the storefront row shows an amount with no label (live-testing finding).
        self::assertSame(
            'Pallet deposit',
            (string)$segment->getTitle(),
            'The segment carries the NEGOTIATED label.'
        );
        self::assertEqualsWithDelta(25.0, (float)$segment->getValue(), 0.001);

        self::assertEqualsWithDelta(25.0, $this->feeAmount($quote), 0.001, 'Display-currency fee amount.');
        self::assertEqualsWithDelta(25.0, $this->feeBaseAmount($quote), 0.001, 'Base-currency fee amount.');

        // The per-fee breakdown travels with the segment, so a renderer can list the labels.
        $fees = $segment->getData('fees');
        self::assertIsArray($fees);
        self::assertCount(1, $fees);
        self::assertSame('Pallet deposit', $fees[0]['label']);
        self::assertEqualsWithDelta(25.0, (float)$fees[0]['amount'], 0.001);
        self::assertEqualsWithDelta(25.0, (float)$fees[0]['base_amount'], 0.001);

        // Position: subtotal (100) < salesproposal_fee (230) < tax (450). Read off the real, sorted
        // output of TotalsReader, not off sales.xml — the file could say 230 and the pipeline disagree.
        $codes = array_keys($this->segments($quote));
        $subtotalAt = array_search('subtotal', $codes, true);
        $feeAt = array_search(self::FEE_CODE, $codes, true);
        $taxAt = array_search('tax', $codes, true);
        self::assertIsInt($subtotalAt);
        self::assertIsInt($feeAt);
        self::assertIsInt($taxAt);
        self::assertGreaterThan($subtotalAt, $feeAt, 'The fee segment must come after the subtotal.');
        self::assertLessThan($taxAt, $feeAt, 'The fee segment must come before the tax that taxes it.');
    }

    /**
     * THE INVARIANT (ADR-012). In a store that charges tax and carriage:
     *
     *     base_subtotal + fee  ==  proposal.grand_total     the negotiated money, intact
     *     base_grand_total     >   proposal.grand_total     because tax and shipping are legitimately
     *                                                       on top, and were never negotiated
     *
     * This is the check bolt 007 performs before it lets a customer accept an offer. The first line is
     * why the check cannot be `base_grand_total == grand_total`: that comparison aborts every
     * activation in any store that has tax — which is every store.
     *
     * The composition of base_grand_total is asserted too, because "greater than" is satisfied by a
     * fee that got counted twice just as happily as by a correct total.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/shipping_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testNegotiatedMoneyIsIntactWhileTaxAndShippingRideOnTop(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal(
            $quote,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_TAXABLE]]
        );

        $this->recollect($quote);

        $address = $this->addressOf($quote);
        $baseSubtotal = (float)$quote->getBaseSubtotal();
        $fee = $this->feeBaseAmount($quote);
        $tax = (float)$address->getBaseTaxAmount();
        $shipping = (float)$address->getBaseShippingAmount();
        $baseGrandTotal = (float)$quote->getBaseGrandTotal();
        $proposalTotal = $proposal->getGrandTotal();

        // The store really is charging tax and carriage — otherwise this test proves nothing at all.
        self::assertGreaterThan(0.0, $tax, 'The tax fixture did not tax this cart; the invariant is untested.');
        self::assertGreaterThan(0.0, $shipping, 'No carrier was selected; the invariant is untested.');

        // The negotiated prices survived the pipeline: 2 x 80.00, not 2 x the catalog's 100.00.
        self::assertEqualsWithDelta(160.0, $baseSubtotal, 0.001, 'base_subtotal must be the NEGOTIATED money.');
        self::assertEqualsWithDelta(25.0, $fee, 0.001);
        self::assertEqualsWithDelta(185.0, $proposalTotal, 0.001, 'proposal.grand_total = 2x80 + 25.');

        // ---- ADR-012, the line bolt 007 will run ----
        self::assertEqualsWithDelta(
            $proposalTotal,
            $baseSubtotal + $fee,
            0.001,
            sprintf(
                'ADR-012: base_subtotal (%.4f) + fee (%.4f) must equal proposal.grand_total (%.4f).',
                $baseSubtotal,
                $fee,
                $proposalTotal
            )
        );

        // ---- and the reason it is not base_grand_total ----
        self::assertGreaterThan(
            $proposalTotal,
            $baseGrandTotal,
            sprintf(
                'base_grand_total (%.4f) carries tax (%.4f) and shipping (%.4f) on top of the offer (%.4f).',
                $baseGrandTotal,
                $tax,
                $shipping,
                $proposalTotal
            )
        );

        // "Greater than" is not enough: it is also satisfied by a fee counted twice. Pin the whole sum.
        self::assertEqualsWithDelta(
            $baseSubtotal + $fee + $tax + $shipping,
            $baseGrandTotal,
            0.001,
            sprintf(
                'base_grand_total must be subtotal + fee + tax + shipping exactly. '
                . 'subtotal=%.4f fee=%.4f tax=%.4f shipping=%.4f => expected %.4f, got %.4f.',
                $baseSubtotal,
                $fee,
                $tax,
                $shipping,
                $baseSubtotal + $fee + $tax + $shipping,
                $baseGrandTotal
            )
        );

        // 10% of (160 negotiated goods + 25 taxable fee) = 18.50. Shipping is out of the tax base
        // (shipping tax class 0), so the number is exact and not a range.
        self::assertEqualsWithDelta(18.5, $tax, 0.001, 'Tax is 10% of the goods AND the fee.');
    }

    /**
     * The fee is taxed by CORE, not by us — and the proof is that core CONSUMED the taxables we
     * declared on the address.
     *
     * The module never computes a tax. It states an amount and a tax class on
     * $address->setAssociatedTaxables(), and Tax::mapQuoteExtraTaxables() picks them up,
     * CommonTaxCollector prices them and processExtraTaxables() folds the result into the `tax` total.
     * The evidence is extra_taxable_details on the address: it exists only because core walked our
     * declaration. A tax we had computed ourselves would leave that structure empty.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testTheFeeIsTaxedByCoreAndTheDeclaredTaxablesAreConsumed(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal(
            $quote,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_TAXABLE]]
        );
        $this->recollect($quote);

        $taxWithFee = (float)$this->addressOf($quote)->getBaseTaxAmount();

        // The same cart, the same goods, but the fee is declared under tax class 0 ("None"): core
        // charges it and taxes it at nothing.
        $untaxedFeeQuote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal(
            $untaxedFeeQuote,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Admin charge', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_NONE]]
        );
        $this->recollect($untaxedFeeQuote);

        $taxOnGoodsAlone = (float)$this->addressOf($untaxedFeeQuote)->getBaseTaxAmount();

        // 10% of 160 goods = 16.00 either way; the taxable fee adds 10% of 25 = 2.50 on top.
        self::assertEqualsWithDelta(16.0, $taxOnGoodsAlone, 0.001, 'A tax-class-0 fee is taxed at nothing.');
        self::assertEqualsWithDelta(18.5, $taxWithFee, 0.001, 'A taxable fee is taxed at 10%.');
        self::assertGreaterThan(
            $taxOnGoodsAlone,
            $taxWithFee,
            'The tax total must include tax on the fee, not merely tax on the items.'
        );

        // ...but the fee itself is CHARGED in both carts. Tax class 0 means "taxed at nothing", not
        // "free".
        self::assertEqualsWithDelta(25.0, $this->feeBaseAmount($untaxedFeeQuote), 0.001);

        // The proof that CORE did the taxing: core walked the associated taxables we declared on the
        // address and wrote the result back as extra_taxable_details, keyed by our taxable type.
        $details = $this->addressOf($quote)->getExtraTaxableDetails();
        self::assertIsArray($details);
        self::assertArrayHasKey(
            self::FEE_CODE,
            $details,
            'Core did not consume the associated taxables the collector declared on the ADDRESS.'
        );

        $consumed = array_merge(...array_values($details[self::FEE_CODE]));
        self::assertCount(1, $consumed, 'One fee was declared, so exactly one taxable must be consumed.');
        self::assertSame(self::FEE_CODE . '_0', $consumed[0]['code']);
        self::assertEqualsWithDelta(10.0, (float)$consumed[0]['tax_percent'], 0.001);
        self::assertEqualsWithDelta(2.5, (float)$consumed[0]['base_row_tax'], 0.001, '10% of the 25.00 fee.');
    }

    /**
     * IDEMPOTENCE. A checkout collects a quote many times — shipping estimate, payment step, place
     * order — and the fee must be the same number every time.
     *
     * This is the test that would have caught a 25.00 fee arriving at the order as 75.00: a collector
     * that used addTotalAmount() (accumulate) instead of setTotalAmount() (assign), or that appended
     * its associated taxables without first stripping the ones it left on the address last time. Both
     * failure modes are invisible on the first collect and only appear on the second.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testCollectingThreeTimesChangesNothing(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal(
            $quote,
            [['qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_TAXABLE]]
        );

        $observed = [];
        for ($run = 1; $run <= 3; $run++) {
            $this->recollect($quote);
            $observed[] = [
                'fee' => $this->feeBaseAmount($quote),
                'fee_display' => $this->feeAmount($quote),
                'tax' => (float)$this->addressOf($quote)->getBaseTaxAmount(),
                'base_grand_total' => (float)$quote->getBaseGrandTotal(),
                'grand_total' => (float)$quote->getGrandTotal(),
                'our_taxables' => count($this->ourAssociatedTaxables($quote)),
            ];
        }

        self::assertEqualsWithDelta(25.0, $observed[0]['fee'], 0.001, 'The fee is 25.00 on the first collect.');
        self::assertSame(
            $observed[0],
            $observed[1],
            'The second collectTotals() changed the money. A fee that accumulates is the 25-becomes-50 bug.'
        );
        self::assertSame(
            $observed[0],
            $observed[2],
            'The third collectTotals() changed the money. This is the 25-becomes-75 bug, at place-order.'
        );

        // And the declaration to the tax engine did not accumulate either: one fee, one taxable, after
        // three runs. Without the array_filter in collect() there would be three, taxed three times.
        //
        // OURS is the operative word. The address's associated_taxables is a shared bus — another module
        // installed in this sandbox (Mollie) declares a taxable of its own there, and appends it afresh
        // on every collect without removing its previous one. The collector must strip only what it
        // wrote, and leave the rest alone, which is what taxablesOfOtherModules() is for. Counting the
        // whole array would make this assertion a test of somebody else's module.
        self::assertSame(1, $observed[2]['our_taxables'], 'The associated taxables were appended, not replaced.');
    }

    /**
     * The associated taxables THIS module declared on the address.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ourAssociatedTaxables(Quote $quote): array
    {
        return array_values(array_filter(
            (array)$this->addressOf($quote)->getAssociatedTaxables(),
            static fn (array $taxable): bool => ($taxable['type'] ?? null) === self::FEE_CODE
        ));
    }

    /**
     * ORDINARY CARTS PAY NOTHING. Every cart in the shop runs this collector; a pricing extension that
     * taxes the whole shop to serve a handful of carts is a bug, not a feature.
     *
     * Three things are asserted, and the third is the one that matters at scale: the collector's cost
     * for a cart with no proposal is ONE cached-negative lookup (ADR-005) — and the SalesRule plugin,
     * which asks the same question on the same request, pays nothing on top of it.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testAnOrdinaryCartHasNoFeeSegmentAndCostsOneCachedLookup(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);

        $queries = $this->captureQueries(function () use ($quote): void {
            $this->recollect($quote);
        });

        // No segment at all — not an empty 0.00 line, which is a line a customer would have to read.
        self::assertArrayNotHasKey(
            self::FEE_CODE,
            $this->segments($quote),
            'A cart with no proposal must not carry a fee segment.'
        );

        // The collector's amounts on the address are a hard 0.00 — AbstractTotal::collect() zeroes them
        // on every address before our early return, which is the reset idempotence depends on. Zero
        // money, and no line to render it on.
        self::assertEqualsWithDelta(0.0, $this->feeAmount($quote), 0.001);
        self::assertEqualsWithDelta(0.0, $this->feeBaseAmount($quote), 0.001);

        // The totals are what a store without the module would have produced: goods + tax + carriage,
        // and nothing else.
        $address = $this->addressOf($quote);
        self::assertEqualsWithDelta(160.0, (float)$quote->getBaseSubtotal(), 0.001);
        self::assertEqualsWithDelta(16.0, (float)$address->getBaseTaxAmount(), 0.001);
        self::assertEqualsWithDelta(
            160.0 + 16.0 + (float)$address->getBaseShippingAmount(),
            (float)$quote->getBaseGrandTotal(),
            0.001,
            'An ordinary cart is byte-identical to a store without this module.'
        );

        // The whole cost of the module on an ordinary cart: one SELECT on sales_proposal, whose
        // negative answer is then cached — for the collector AND for the SalesRule plugin, which both
        // ask on the same request.
        $ours = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'sales_proposal') !== false
        ));
        self::assertCount(
            1,
            $ours,
            sprintf(
                'A collectTotals() on an ordinary cart must touch sales_proposal exactly once. It issued %d:%s%s',
                count($ours),
                PHP_EOL,
                implode(PHP_EOL, array_map(static fn (string $sql): string => '  - ' . $sql, $ours))
            )
        );
        self::assertStringContainsStringIgnoringCase('materialized_quote_id', $ours[0]);
    }

    /**
     * SEVERAL FEES, SEVERAL TAX CLASSES. A proposal may negotiate more than one charge, and they are
     * not necessarily taxed alike — a pallet deposit and a rush-handling charge can sit in different
     * classes, and the module must not flatten that.
     *
     * All three are charged; each is taxed at its own class's rate, by core; and every label survives
     * into the segment, because "Pallet deposit 25.00" and "Fee 25.00" are two different conversations
     * with a customer.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testSeveralFeesWithDifferentTaxClassesAreEachChargedAndEachTaxedCorrectly(): void
    {
        $reducedClassId = $this->productTaxClassId(self::TAX_CLASS_REDUCED_NAME);

        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal(
            $quote,
            [['qty' => 2.0, 'price' => 80.0]],
            [
                ['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => self::TAX_CLASS_TAXABLE],
                ['label' => 'Rush handling', 'amount' => 40.0, 'taxClassId' => $reducedClassId],
            ]
        );

        $this->recollect($quote);

        // Both charged: the segment is their sum, in base and in display currency.
        self::assertEqualsWithDelta(65.0, $this->feeBaseAmount($quote), 0.001, '25.00 + 40.00, both charged.');
        self::assertEqualsWithDelta(65.0, $this->feeAmount($quote), 0.001);

        // Both labels survive, in order, on the segment and in its breakdown.
        $segment = $this->feeSegment($quote);
        self::assertNotNull($segment);
        self::assertSame('Pallet deposit, Rush handling', (string)$segment->getTitle());
        $breakdown = $segment->getData('fees');
        self::assertSame(['Pallet deposit', 'Rush handling'], array_column($breakdown, 'label'));
        self::assertSame([25.0, 40.0], array_map('floatval', array_column($breakdown, 'base_amount')));

        // Both taxed, each at ITS OWN class's rate, by core:
        //   goods   160.00 @ 10% = 16.00
        //   deposit  25.00 @ 10% =  2.50   (Taxable Goods)
        //   rush     40.00 @  5% =  2.00   (SalesProposalReducedRate)
        $tax = (float)$this->addressOf($quote)->getBaseTaxAmount();
        self::assertEqualsWithDelta(20.5, $tax, 0.001, 'Two fees, two rates: 16.00 + 2.50 + 2.00.');

        $consumed = array_merge(...array_values($this->addressOf($quote)->getExtraTaxableDetails()[self::FEE_CODE]));
        $byCode = array_column($consumed, null, 'code');
        self::assertEqualsWithDelta(10.0, (float)$byCode[self::FEE_CODE . '_0']['tax_percent'], 0.001);
        self::assertEqualsWithDelta(2.5, (float)$byCode[self::FEE_CODE . '_0']['base_row_tax'], 0.001);
        self::assertEqualsWithDelta(5.0, (float)$byCode[self::FEE_CODE . '_1']['tax_percent'], 0.001);
        self::assertEqualsWithDelta(2.0, (float)$byCode[self::FEE_CODE . '_1']['base_row_tax'], 0.001);

        // And the invariant still holds with several fees, which is the point of asserting it here too:
        // 160 + 65 == 225 == proposal.grand_total.
        self::assertEqualsWithDelta(
            $proposal->getGrandTotal(),
            (float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote),
            0.001,
            'ADR-012 holds for a proposal with several fees.'
        );
    }

    /**
     * A proposal that negotiated NO fee produces no segment — not an empty 0.00 line.
     *
     * The quote is locked, the prices are negotiated, and there is simply nothing to charge on top.
     * The customer should not have to read a line that says zero.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testAProposalWithNoFeesProducesNoSegment(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $proposal = $this->linkProposal($quote, [['qty' => 2.0, 'price' => 80.0]]);

        $this->recollect($quote);

        self::assertSame([], $proposal->getFees());
        self::assertNull($this->feeSegment($quote), 'No fees negotiated, so no fee line.');
        self::assertEqualsWithDelta(
            $proposal->getGrandTotal(),
            (float)$quote->getBaseSubtotal(),
            0.001,
            'With no fees, ADR-012 degenerates to base_subtotal == proposal.grand_total.'
        );
    }

    /**
     * The fee is a BASE-currency snapshot on the aggregate (ADR-002), and the display amount is
     * converted from it — never the other way round.
     *
     * Verified here with the identity conversion of a single-currency store: base and display agree,
     * and both agree with the proposal. A store with a live rate is a currency-drift question that
     * belongs to the materializer's pre-flight refusal (ADR-012), not to the collector.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testTheFeeSegmentAgreesWithTheAggregateItWasSnapshotFrom(): void
    {
        $quote = $this->createCart([['qty' => 1.0, 'price' => 99.99]]);
        $proposal = $this->linkProposal(
            $quote,
            [['qty' => 1.0, 'price' => 99.99]],
            [['label' => 'Certificate of analysis', 'amount' => 12.34, 'taxClassId' => self::TAX_CLASS_NONE]]
        );

        $this->recollect($quote);

        /** @var ProposalInterface $reloaded */
        $reloaded = $this->reload((int)$proposal->getEntityId());
        $fees = $reloaded->getFees();
        self::assertCount(1, $fees);

        self::assertEqualsWithDelta($fees[0]->getAmount(), $this->feeBaseAmount($quote), 0.001);
        self::assertEqualsWithDelta($this->feeBaseAmount($quote), $this->feeAmount($quote), 0.001);
        self::assertEqualsWithDelta(
            $reloaded->getGrandTotal(),
            (float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote),
            0.001,
            'ADR-012, against the aggregate as the DATABASE holds it.'
        );
    }

    /**
     * Guard for the harness itself: the quote these tests build really is a taxed, carried, negotiated
     * cart, and not an accidentally empty one.
     *
     * Without this, a fixture that silently failed to add the product would leave every assertion above
     * comparing zero with zero and passing.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     */
    public function testTheHarnessBuildsARealTaxedCarriedCart(): void
    {
        $quote = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->recollect($quote);

        self::assertInstanceOf(Quote::class, $quote);
        self::assertNotNull($quote->getId(), 'The cart must be persisted before it can be linked.');
        self::assertCount(1, $quote->getAllVisibleItems());
        self::assertEqualsWithDelta(160.0, (float)$quote->getBaseSubtotal(), 0.001);
        self::assertGreaterThan(0.0, (float)$this->addressOf($quote)->getBaseTaxAmount());
        self::assertGreaterThan(0.0, (float)$this->addressOf($quote)->getBaseShippingAmount());
        self::assertSame('flatrate_flatrate', $this->addressOf($quote)->getShippingMethod());
    }
}
