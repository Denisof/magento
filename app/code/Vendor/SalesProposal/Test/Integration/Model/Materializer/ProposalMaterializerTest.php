<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Materializer;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Materializer\ProposalMaterializer;
use Vendor\SalesProposal\Test\Integration\Support\FailingStateMachine;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The materializer against the REAL quote engine, the only place it can be proved (ddd-02 verification
 * list). A unit test can prove the coordinator calls verify() before transition(); it cannot prove that
 * a real collectTotals() on a real, customer-owned quote lands the negotiated money to the cent, that a
 * rollback leaves no quote row behind, or that the customer's previous cart is active again afterwards.
 * Those are properties of the pipeline and the transaction, and every test below exercises both.
 *
 * The invariant that governs the bolt (ADR-012):
 *
 *     round(quote.base_subtotal + <fee segment base amount>)  ==  proposal.grand_total
 *
 * asserted at materialization time (no address, no carrier) and again after a real address and carrier
 * are chosen — where base_grand_total legitimately grows by tax and shipping while the negotiated money
 * does not move.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ProposalMaterializerTest extends ManagementIntegrationTestCase
{
    /**
     * A US / California address: the jurisdiction tax_rate_and_rules.php taxes.
     *
     * @var array<string, mixed>
     */
    private const CALIFORNIA_ADDRESS = [
        'firstname' => 'Negotiated',
        'lastname' => 'Buyer',
        'street' => ['1 Market Street'],
        'city' => 'Los Angeles',
        'region_id' => 12,
        'region' => 'California',
        'postcode' => '90210',
        'country_id' => 'US',
        'telephone' => '5550100',
        'save_in_address_book' => 0,
    ];

    private ?CartRepositoryInterface $cartRepository = null;

    private ?CartManagementInterface $cartManagement = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cartRepository = $this->objectManager->get(CartRepositoryInterface::class);
        $this->cartManagement = $this->objectManager->get(CartManagementInterface::class);
    }

    /**
     * Deactivate-kept + fresh cart + status only via the state machine (verification list #1, #8).
     *
     * The customer already has an ordinary active cart. After materialize(): that old cart still exists
     * but is inactive, a NEW active quote holds the negotiated line, the proposal points at it,
     * status is activated and activated_at is stamped.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testActivationDeactivatesTheKeptCartAndActivatesViaTheStateMachine(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $oldCartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        $proposal = $this->persistOpenProposal($customerId, [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]]);

        $quote = $this->materializer()->materialize((int)$proposal->getEntityId());
        $newQuoteId = (int)$quote->getId();

        self::assertNotSame($oldCartId, $newQuoteId, 'A fresh quote must be built, not the old cart reused.');
        self::assertFalse($this->cartIsActive($oldCartId), 'The old cart must be kept but deactivated.');
        self::assertTrue($this->cartIsActive($newQuoteId), 'The materialized quote must be the active cart.');

        $proposalId = (int)$proposal->getEntityId();
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus($proposalId));
        self::assertSame((string)$newQuoteId, $this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertNotNull($this->rawColumn($proposalId, 'activated_at'), 'activated_at must be stamped.');
    }

    /**
     * No active cart is an edge, not an error (verification list #2): nothing to deactivate, a quote is
     * created and activated normally.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testActivationWithNoPreExistingCart(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal($customerId, [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 50.0]]);

        $quote = $this->materializer()->materialize((int)$proposal->getEntityId());

        self::assertTrue($this->cartIsActive((int)$quote->getId()));
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus((int)$proposal->getEntityId()));
    }

    /**
     * THE INVARIANT (ADR-012), materializer-built, before AND after checkout (verification list #6, #7).
     *
     * At materialization the customer has chosen no address and no carrier, so tax and shipping are
     * zero — and base_subtotal + fee already equals grand_total. Choose a taxed address and a carrier,
     * re-collect, and the equality still holds while base_grand_total now exceeds grand_total by exactly
     * the tax and shipping that were never negotiated.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/tax_rate_and_rules.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/shipping_includes_tax 0
     * @magentoConfigFixture current_store tax/calculation/based_on shipping
     * @magentoConfigFixture current_store tax/classes/shipping_tax_class 0
     * @magentoConfigFixture current_store carriers/flatrate/active 1
     */
    public function testNegotiatedInvariantHoldsBeforeAndAfterCheckout(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $grandTotal = $this->reload((int)$proposal->getEntityId())->getGrandTotal();

        /** @var Quote $quote */
        $quote = $this->materializer()->materialize((int)$proposal->getEntityId());

        // Pre-checkout: the check the materializer itself just made, re-asserted on the built quote.
        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote), 4),
            0.0001,
            'base_subtotal + fee must equal the negotiated grand total before any address is chosen.'
        );

        // Post-checkout: real address, real carrier, real tax.
        $quote->getBillingAddress()->addData(self::CALIFORNIA_ADDRESS);
        $shipping = $quote->getShippingAddress();
        $shipping->addData(self::CALIFORNIA_ADDRESS);
        $shipping->setCollectShippingRates(true);
        $shipping->setShippingMethod('flatrate_flatrate');
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote), 4),
            0.0001,
            'The negotiated money is still intact after a carrier and a taxed address are chosen.'
        );
        self::assertGreaterThan(
            $grandTotal,
            (float)$quote->getBaseGrandTotal(),
            'base_grand_total legitimately exceeds the offer by the tax and shipping riding on top.'
        );
    }

    /**
     * FR-6's currency behaviour, proven against a real rate (verification list #3, #5): the store
     * displays CNY at 7.0000 to the USD base, and the negotiated BASE money is untouched by it.
     *
     * Every quote item carries the CONVERTED price as its custom price (display currency), while
     * base_price and base_row_total equal the negotiated base numbers exactly — display rounding can
     * never reach the money the module protects, because the verification runs in base currency. The
     * rate-1.0 case (list #4) is every other test in this class: display == base goes through the same
     * PriceCurrency::convert() call, one code path.
     *
     * The items are handed over in REVERSED sort order on purpose (list #5): the repository returns
     * them by sort_order, the builder inserts in that order, and the quote preserves insertion order —
     * so the quote lines must come out in the negotiated sequence, not the array's.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Magento/Directory/_files/usd_cny_rate.php
     * @magentoConfigFixture current_store currency/options/allow CNY,USD
     * @magentoConfigFixture current_store currency/options/default CNY
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testConvertedCustomPriceWithDifferingDisplayCurrency(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $this->createProduct('sp-widget-b');

        // Array order deliberately disagrees with sort order; the negotiated sequence must win.
        $proposal = $this->persistOpenProposal(
            $customerId,
            [
                ['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0, 'sort' => 2],
                ['sku' => 'sp-widget-b', 'qty' => 1.0, 'price' => 40.0, 'sort' => 1],
            ],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $grandTotal = $this->reload((int)$proposal->getEntityId())->getGrandTotal();

        /** @var Quote $quote */
        $quote = $this->materializer()->materialize((int)$proposal->getEntityId());

        self::assertSame('USD', (string)$quote->getBaseCurrencyCode());
        self::assertSame('CNY', (string)$quote->getQuoteCurrencyCode());

        $items = array_values($quote->getAllVisibleItems());
        self::assertSame(
            ['sp-widget-b', 'sp-widget'],
            array_map(static fn ($item): string => (string)$item->getSku(), $items),
            'Quote lines must follow the negotiated sort order, not the input array order.'
        );

        // sp-widget-b: negotiated 40.00 base -> 280.00 display; sp-widget: 80.00 base -> 560.00 display.
        // The DISPLAY value lives on custom_price (what the builder set); the BASE fields are what
        // Magento computed back from it. quote_item.price is asserted as BASE deliberately: core's own
        // tax collector rewrites it to the base amount after collect ("The price should be base price",
        // CommonTaxCollector::updateItemTaxInfo), so base everywhere is the persisted contract.
        self::assertEqualsWithDelta(280.0, (float)$items[0]->getCustomPrice(), 0.0001);
        self::assertEqualsWithDelta(40.0, (float)$items[0]->getBasePrice(), 0.0001);
        self::assertEqualsWithDelta(40.0, (float)$items[0]->getBaseRowTotal(), 0.0001);
        self::assertEqualsWithDelta(560.0, (float)$items[1]->getCustomPrice(), 0.0001);
        self::assertEqualsWithDelta(80.0, (float)$items[1]->getBasePrice(), 0.0001);
        self::assertEqualsWithDelta(160.0, (float)$items[1]->getBaseRowTotal(), 0.0001);

        // The negotiated invariant, and — pre-checkout, no tax and no carrier — the whole grand total.
        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote), 4),
            0.0001,
            'base_subtotal + fee must equal the negotiated grand total under a differing display currency.'
        );
        self::assertEqualsWithDelta(
            $grandTotal,
            (float)$quote->getBaseGrandTotal(),
            0.0001,
            'Before an address or carrier exists, base_grand_total IS the negotiated total.'
        );
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus((int)$proposal->getEntityId()));
    }

    /**
     * A live site-wide cart rule cannot drift the negotiated total (verification list #16, ADR-012).
     *
     * The control comes first: the SAME customer's ordinary cart, same product, is really discounted by
     * the rule — proving the rule bites. Then materialization succeeds anyway, because the bolt-006
     * no_discount exclusion holds for a materializer-built quote; had the exclusion failed, the
     * discount would have moved subtotal + fee off the offer and the post-flight TOTAL_MISMATCH
     * rollback (list #14) would have refused the activation. The equality is the assertion.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/cart_rule_10_percent_off_every_group.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testSiteWideCartRuleCannotDriftTheNegotiatedTotal(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        // Control: the rule discounts an ordinary cart of this very customer. ONE unit on purpose: the
        // installation carries the Luma sample cart rules, and "20% off every $200+ purchase" would
        // stack onto a $200 control subtotal (-20 - 36 = -56) and make the expected number depend on
        // sample data. At $100 only this test's own 10% rule applies, so the control is exact.
        $ordinaryId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        /** @var Quote $ordinary */
        $ordinary = $this->cartRepository->get($ordinaryId);
        $ordinary->addProduct(
            $this->objectManager->get(ProductRepositoryInterface::class)->get('sp-widget'),
            1
        );
        $this->cartRepository->save($ordinary);
        self::assertEqualsWithDelta(
            -10.0,
            (float)$ordinary->getShippingAddress()->getBaseDiscountAmount(),
            0.001,
            'The site-wide rule did not discount an ordinary cart, so this test proves nothing yet.'
        );

        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $grandTotal = $this->reload((int)$proposal->getEntityId())->getGrandTotal();

        /** @var Quote $quote */
        $quote = $this->materializer()->materialize((int)$proposal->getEntityId());

        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus((int)$proposal->getEntityId()));
        self::assertEqualsWithDelta(
            0.0,
            (float)$quote->getShippingAddress()->getBaseDiscountAmount(),
            0.001,
            'A cart price rule stacked onto prices the sales side already negotiated down.'
        );
        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote), 4),
            0.0001,
            'The negotiated money must be exactly the offer, with the rule live in the store.'
        );
        foreach ($quote->getAllItems() as $item) {
            self::assertTrue((bool)$item->getNoDiscount(), 'Every materialized line is no_discount.');
        }
    }

    /**
     * Currency drift is refused, nothing is materialized (verification list #9).
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testCurrencyDriftIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 10.0]],
            [],
            [ProposalInterface::CURRENCY_CODE => 'EUR']
        );

        $this->assertRefusedWithCode(ErrorCode::CURRENCY_MISMATCH, (int)$proposal->getEntityId());
        $this->assertNothingMaterialized((int)$proposal->getEntityId());
    }

    /**
     * A tax-inclusive store is refused with a message that explains the ex-tax meaning (list #10).
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 1
     */
    public function testTaxInclusiveStoreIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal($customerId, [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 10.0]]);

        $this->assertRefusedWithCode(ErrorCode::TAX_INCLUSIVE_NOT_SUPPORTED, (int)$proposal->getEntityId());
        $this->assertNothingMaterialized((int)$proposal->getEntityId());
    }

    /**
     * An out-of-stock line is refused, the refusal is audited, and the proposal's qty is untouched
     * (verification list #11). Requesting more than the fixture stock holds is not salable.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testOutOfStockLineIsRefusedAuditedAndLeavesQtyUntouched(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        // The fixture stocks 1000; asking for far more is not salable in the requested qty.
        $proposal = $this->persistOpenProposal($customerId, [['sku' => 'sp-widget', 'qty' => 5000.0, 'price' => 10.0]]);
        $proposalId = (int)$proposal->getEntityId();

        $this->assertRefusedWithCode(ErrorCode::SKU_NOT_SALABLE, $proposalId);
        $this->assertNothingMaterialized($proposalId);

        $rows = $this->itemRows($proposalId);
        self::assertCount(1, $rows);
        self::assertEqualsWithDelta(
            5000.0,
            (float)$rows[0]['qty'],
            0.0001,
            'The negotiated qty must never be reduced.'
        );

        $record = $this->singleAuditRecord();
        self::assertSame('blocked', $record['result'] ?? null, 'The refusal must be audited as blocked.');
    }

    /**
     * An open proposal past its expiry is refused before the sweep records it (verification list #12).
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testExpiredProposalIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 10.0]],
            [],
            [ProposalInterface::EXPIRES_AT => $this->utc('-1 hour')]
        );

        $this->assertRefusedWithCode(ErrorCode::PROPOSAL_EXPIRED, (int)$proposal->getEntityId());
        $this->assertNothingMaterialized((int)$proposal->getEntityId());
    }

    /**
     * A wrong-status proposal is refused with the contract's InvalidTransitionException (list #13).
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testWrongStatusIsRefused(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 10.0]],
            [],
            [ProposalInterface::STATUS => ProposalInterface::STATUS_REVOKED]
        );
        $proposalId = (int)$proposal->getEntityId();

        $this->expectException(InvalidTransitionException::class);
        try {
            $this->materializer()->materialize($proposalId);
        } finally {
            self::assertSame(ProposalInterface::STATUS_REVOKED, $this->rawStatus($proposalId));
            self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
        }
    }

    /**
     * Post-flight mismatch → full rollback, leaving zero trace (verification list #14).
     *
     * The drift is manufactured through the shared-repository hazard the totals harness documents: the
     * materializer is built with a repository instance of its OWN, so the fee collector — which holds
     * the SHARED instance — never sees the link the private instance made, collects the fee as zero, and
     * base_subtotal + 0 no longer equals the fee-inclusive grand total. The real TotalVerifier throws,
     * the transaction rolls back, and afterwards: no quote row persists, materialized_quote_id is null,
     * the status is still open, and the customer's previous cart is active again.
     *
     * DB isolation is DISABLED here, deliberately: the framework's isolation wraps the test in an
     * outer transaction on the same connection, which turns the materializer's inner rollBack() into
     * a transaction-level decrement that undoes nothing (Magento's adapter has no savepoints) — the
     * test would then "see" linkage that production's REAL rollback removes. Without the wrapper, the
     * materializer's transaction is at level 1 and the rollback under test is the genuine article.
     * The rows the test creates are cleaned in the finally block; the product fixture has a rollback
     * file for exactly this mode.
     *
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testPostFlightMismatchRollsBackLeavingNoTrace(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $oldCartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $privateRepository = $this->objectManager->create(ProposalRepositoryInterface::class);
        $materializer = $this->objectManager->create(
            ProposalMaterializer::class,
            ['proposalRepository' => $privateRepository]
        );

        try {
            try {
                $materializer->materialize($proposalId);
                self::fail('A fee-inclusive total the collector could not see must fail verification.');
            } catch (ProposalValidationException $e) {
                self::assertSame(ErrorCode::TOTAL_MISMATCH, $e->getErrorCode());
            }

            self::assertSame(
                ProposalInterface::STATUS_OPEN,
                $this->rawStatus($proposalId),
                'Status must be unchanged.'
            );
            self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'), 'No linkage may persist.');
            self::assertTrue($this->cartIsActive($oldCartId), 'The previous cart must be active again.');
        } finally {
            $this->cleanUpUnisolated($proposalId, $oldCartId);
        }
    }

    /**
     * A throw after linkage but before commit rolls everything back the same way (verification list #15):
     * no quote, no linkage, no status change, and no orphaned linkage. The failure is injected at the
     * transition seam — the last step inside the transaction — with the real FailingStateMachine.
     *
     * DB isolation disabled for the same reason as the post-flight test above: the rollback under
     * test must be a real level-1 rollback, not a no-op decrement inside the framework's wrapper.
     *
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testMidSequenceThrowRollsBackEverything(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $oldCartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        $proposal = $this->persistOpenProposal($customerId, [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 40.0]]);
        $proposalId = (int)$proposal->getEntityId();

        $failingStateMachine = new FailingStateMachine(
            $this->objectManager->get(ProposalRepositoryInterface::class),
            $this->objectManager->get(ManagerInterface::class),
            $this->objectManager->get(DateTime::class),
            $this->objectManager->get(ExpiryChecker::class),
            $proposalId
        );
        $materializer = $this->objectManager->create(
            ProposalMaterializer::class,
            ['stateMachine' => $failingStateMachine]
        );

        try {
            try {
                $materializer->materialize($proposalId);
                self::fail('A transition failure inside the transaction must abort the whole materialization.');
            } catch (ProposalValidationException $e) {
                self::assertSame(ErrorCode::MATERIALIZATION_FAILED, $e->getErrorCode());
            }

            self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
            self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
            self::assertTrue($this->cartIsActive($oldCartId), 'The previous cart must be active again.');
        } finally {
            $this->cleanUpUnisolated($proposalId, $oldCartId);
        }
    }

    /**
     * The materializer built by DI for the customer currently acting.
     */
    private function materializer(): MaterializerInterface
    {
        return $this->objectManager->create(MaterializerInterface::class);
    }

    /**
     * Cleanup for the @magentoDbIsolation-disabled rollback tests: without the framework's wrapping
     * transaction, the proposal and the carts the test created outlive it unless deleted here.
     * Deleting the proposal through the repository exercises the production cascade (an unordered
     * proposal takes its materialized quote with it, ADR-013); the old cart is removed directly.
     * Best-effort on purpose — cleanup must never mask the assertion that brought us here.
     */
    private function cleanUpUnisolated(int $proposalId, int $oldCartId): void
    {
        $repository = $this->objectManager->get(ProposalRepositoryInterface::class);
        try {
            $repository->deleteById($proposalId);
        } catch (\Throwable $e) {
            // Row already gone, or a failed test left it undeletable — the next run is isolated anyway.
        }
        try {
            $this->cartRepository->delete($this->cartRepository->get($oldCartId));
        } catch (\Throwable $e) {
            // Same: best-effort.
        }
        if ($repository instanceof \Magento\Framework\ObjectManager\ResetAfterRequestInterface) {
            $repository->_resetState();
        }
    }

    /**
     * Persist an open proposal for the given customer through a repository of its own.
     *
     * A separate instance so the fixture write never warms the identity map of the instance under test,
     * exactly as ProposalIntegrationTestCase does for its own fixtures.
     *
     * @param array<int, array{sku: string, qty: float, price: float, sort?: int}> $items
     * @param array<int, array{label: string, amount: float, taxClassId?: int}> $fees
     * @param array<string, mixed> $overrides
     */
    private function persistOpenProposal(
        int $customerId,
        array $items,
        array $fees = [],
        array $overrides = []
    ): ProposalInterface {
        $storeId = (int)($overrides[ProposalInterface::STORE_ID] ?? 1);

        /** @var ProposalInterface $proposal */
        $proposal = $this->objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Materialization fixture');
        $proposal->setCustomerId($customerId);
        $proposal->setStoreId($storeId);
        $proposal->setStatus($overrides[ProposalInterface::STATUS] ?? ProposalInterface::STATUS_OPEN);
        $proposal->setCurrencyCode($overrides[ProposalInterface::CURRENCY_CODE] ?? $this->baseCurrencyOf($storeId));
        $proposal->setCreatedById(1);
        $proposal->setCreatedByType('admin');
        $proposal->setExpiresAt($overrides[ProposalInterface::EXPIRES_AT] ?? null);

        $itemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $proposal->setItems(array_map(
            function (array $spec) use ($itemFactory): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $itemFactory->create();
                $item->setSku($spec['sku']);
                $item->setQty($spec['qty']);
                $item->setNegotiatedPrice($spec['price']);
                $item->setSortOrder((int)($spec['sort'] ?? 0));

                return $item;
            },
            $items
        ));

        if ($fees !== []) {
            $feeFactory = $this->objectManager->get(FeeInterfaceFactory::class);
            $proposal->setFees(array_map(
                fn (array $spec): FeeInterface => $feeFactory->create([
                    'label' => (string)$spec['label'],
                    'amount' => (float)$spec['amount'],
                    'taxClassId' => (int)($spec['taxClassId'] ?? 0),
                ]),
                $fees
            ));
        }

        return $this->objectManager->create(ProposalRepositoryInterface::class)->save($proposal);
    }

    /**
     * Whether the quote with the given id is currently the customer's active cart.
     */
    private function cartIsActive(int $quoteId): bool
    {
        return (bool)$this->cartRepository->get($quoteId)->getIsActive();
    }

    /**
     * The base-currency fee amount the collector wrote onto the shipping address.
     */
    private function feeBaseAmount(Quote $quote): float
    {
        return (float)$quote->getShippingAddress()->getData('base_salesproposal_fee_amount');
    }

    /**
     * Assert materialize() refuses the proposal with a ProposalValidationException carrying the code.
     */
    private function assertRefusedWithCode(string $expectedCode, int $proposalId): void
    {
        try {
            $this->materializer()->materialize($proposalId);
            self::fail('The proposal should have been refused.');
        } catch (ProposalValidationException $e) {
            self::assertSame($expectedCode, $e->getErrorCode());
        }
    }

    /**
     * Assert a refusal left zero trace: still open, no linkage.
     */
    private function assertNothingMaterialized(int $proposalId): void
    {
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        self::assertNull($this->rawColumn($proposalId, 'materialized_quote_id'));
    }
}
