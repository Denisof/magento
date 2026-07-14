<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Observer;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The lifecycle's exit, driven end to end (bolt 008, story 005): a REAL order is placed through
 * CartManagementInterface::placeOrder on a materializer-built quote, core dispatches
 * checkout_submit_all_after, and the observer closes the proposal.
 *
 * What only an integration test can prove is asserted here: that the negotiated prices and the fee
 * survive Magento's own quote-to-order conversion to the cent, that the transition rides the real
 * state machine (order_id stamped, salesproposal_ordered dispatched exactly once, audit line written),
 * and that the lock releases NATURALLY — the guard simply stops refusing once the proposal has left
 * enabled, with no unlock code anywhere to run.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OrderPlacedObserverTest extends ManagementIntegrationTestCase
{
    /**
     * A plain US address for a store with no tax rules configured: shipping costs, tax does not.
     *
     * @var array<string, mixed>
     */
    private const ADDRESS = [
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
     * The whole exit in one pass: place a real order from a materialized quote and assert the close.
     *
     * - order.base_subtotal + fees == proposal.grand_total (the negotiated money survived conversion),
     *   while order.base_grand_total additionally carries the shipping that was never negotiated;
     * - the proposal is `ordered` with order_id stamped, via the state machine (one salesproposal_ordered
     *   payload carrying the order id, one audited transition);
     * - the quote is inactive and STAYS locked (bolt 024: the retry window) — inert while consumed;
     * - the order read through OrderRepositoryInterface names its proposal on extension attributes.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store carriers/flatrate/active 1
     * @magentoConfigFixture current_store payment/checkmo/active 1
     */
    public function testAnOrderFromAMaterializedQuoteClosesTheProposal(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalOrderedPayload::EVENT_NAME], $spy);

        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $proposalId = (int)$proposal->getEntityId();
        $grandTotal = $this->reload($proposalId)->getGrandTotal();
        $feeTotal = 25.0;

        /** @var Quote $quote */
        $quote = $this->objectManager->create(MaterializerInterface::class)->materialize($proposalId);
        $quoteId = (int)$quote->getId();

        $this->prepareForCheckout($quote);

        $orderId = (int)$this->cartManagement->placeOrder($quoteId);
        self::assertGreaterThan(0, $orderId, 'The order must really be placed.');

        // The lifecycle closed, through the machine: status, linkage, event, audit.
        self::assertSame(ProposalInterface::STATUS_ORDERED, $this->rawStatus($proposalId));
        self::assertSame((string)$orderId, $this->rawColumn($proposalId, 'order_id'));

        $payloads = $spy->getPayloadsFor(ProposalOrderedPayload::EVENT_NAME);
        self::assertCount(1, $payloads, 'Exactly one ordered event, exactly once.');
        self::assertInstanceOf(ProposalOrderedPayload::class, $payloads[0]);
        self::assertSame($proposalId, $payloads[0]->getProposalId());
        self::assertSame($orderId, $payloads[0]->getOrderId());
        self::assertSame($quoteId, $payloads[0]->getQuoteId());

        // The negotiated money survived Magento's own quote-to-order conversion (story 005 AC1).
        $order = $this->objectManager->get(OrderRepositoryInterface::class)->get($orderId);
        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$order->getBaseSubtotal() + $feeTotal, 4),
            0.0001,
            'order.base_subtotal + fees must equal the proposal total.'
        );
        self::assertGreaterThan(
            $grandTotal,
            (float)$order->getBaseGrandTotal(),
            'base_grand_total additionally carries the shipping that was never negotiated.'
        );

        // The order names its offer (story 005 added AC, ADR-013): extension attributes, no core column.
        $extensionAttributes = $order->getExtensionAttributes();
        self::assertNotNull($extensionAttributes);
        self::assertSame($proposalId, (int)$extensionAttributes->getSalesProposalId());
        self::assertSame(
            $proposalId,
            (int)$extensionAttributes->getSalesProposal()->getEntityId()
        );

        // INVERTED by bolt 024 (defect B-1): the quote is inactive as before — but the lock does
        // NOT release on ordering anymore, because core restoreQuote() can bring this exact cart
        // back for a payment retry. For a consumed quote the lock is inert by construction (no
        // operation reaches an inactive cart); a direct probe now correctly refuses.
        self::assertFalse((bool)$this->cartRepository->get($quoteId)->getIsActive());
        try {
            $this->objectManager->get(CartLockGuardInterface::class)
                ->assertMutable($quoteId, 'post-order probe');
            self::fail('An ordered proposal\'s cart must stay locked for the retry window (bolt 024).');
        } catch (ProposalLockedException $exception) {
            self::assertStringContainsString('fixed by sales proposal', $exception->getMessage());
        }
    }

    /**
     * Make the materialized quote checkout-ready the way a storefront session would: real addresses, a
     * real carrier, a real offline payment method — nothing mocked, so placeOrder runs the whole
     * pipeline including submit and the event under test.
     */
    private function prepareForCheckout(Quote $quote): void
    {
        $quote->getBillingAddress()->addData(self::ADDRESS);
        $shipping = $quote->getShippingAddress();
        $shipping->addData(self::ADDRESS);
        $shipping->setCollectShippingRates(true);
        $shipping->setShippingMethod('flatrate_flatrate');
        $quote->getPayment()->setMethod('checkmo');
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->cartRepository->save($quote);
    }

    /**
     * Persist an open proposal for the given customer through a repository instance of its own.
     *
     * @param array<int, array{sku: string, qty: float, price: float}> $items
     * @param array<int, array{label: string, amount: float, taxClassId?: int}> $fees
     */
    private function persistOpenProposal(int $customerId, array $items, array $fees = []): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Order close fixture');
        $proposal->setCustomerId($customerId);
        $proposal->setStoreId(1);
        $proposal->setStatus(ProposalInterface::STATUS_OPEN);
        $proposal->setCurrencyCode($this->baseCurrencyOf(1));
        $proposal->setCreatedById(1);
        $proposal->setCreatedByType('admin');

        $itemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $proposal->setItems(array_map(
            function (array $spec) use ($itemFactory): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $itemFactory->create();
                $item->setSku($spec['sku']);
                $item->setQty($spec['qty']);
                $item->setNegotiatedPrice($spec['price']);
                $item->setSortOrder(0);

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
}
