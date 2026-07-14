<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Manager as EventManager;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Defect B-1, the payment-retry window, end to end against the real quote engine (bolt 024).
 *
 * The chain under test is exactly the one a failed payment produces in production: an order is
 * placed from the materialized quote (enabled -> ordered), the payment fails, core's
 * Checkout\Session::restoreQuote() reactivates the SAME quote for the retry, and the customer walks
 * checkout again. Before bolt 024 this chain had two holes, and this test would have failed on
 * both: the guard answered "mutable" for the restored ordered cart (a qty change wipes
 * custom_price), and the retried order was never linked — the observer's ordered -> ordered
 * transition was refused and swallowed, leaving order_id on the dead first order.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PaymentRetryWindowTest extends ManagementIntegrationTestCase
{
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
     * The whole window in one pass: place -> fail -> restore -> (blocked mutation) -> retry ->
     * re-link -> replay no-op.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoConfigFixture current_store carriers/flatrate/active 1
     * @magentoConfigFixture current_store payment/checkmo/active 1
     */
    public function testTheRetryWindowStaysLockedAndTheRetriedOrderIsRelinked(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalOrderedPayload::EVENT_NAME], $spy);

        $proposalId = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]]
        )->getEntityId();

        /** @var Quote $quote */
        $quote = $this->objectManager->create(MaterializerInterface::class)->materialize($proposalId);
        $quoteId = (int)$quote->getId();
        $this->prepareForCheckout($quote);

        // First placement: the ordinary close (enabled -> ordered).
        $firstOrderId = (int)$this->cartManagement->placeOrder($quoteId);
        self::assertSame(ProposalInterface::STATUS_ORDERED, $this->rawStatus($proposalId));
        self::assertSame((string)$firstOrderId, $this->rawColumn($proposalId, 'order_id'));

        // The payment fails; core restores the quote for the retry — the REAL restoreQuote(), fed
        // the session state checkout leaves behind, not a hand-rolled setIsActive.
        $firstOrder = $this->objectManager->get(OrderRepositoryInterface::class)->get($firstOrderId);
        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->setLastRealOrderId($firstOrder->getIncrementId());
        self::assertTrue($checkoutSession->restoreQuote(), 'Core must be able to restore the quote.');

        $restored = $this->cartRepository->get($quoteId);
        self::assertEquals(1, (int)$restored->getIsActive(), 'The negotiated cart is live again.');

        // THE FIRST HOLE: during the retry window the composition must be locked, not mutable.
        try {
            $this->objectManager->create(CartLockGuardInterface::class)
                ->assertMutable($quoteId, CartLockOperation::CART_ITEM_SAVE);
            self::fail('A restored ordered cart must refuse mutation — the retry window was open.');
        } catch (ProposalLockedException $exception) {
            self::assertStringContainsString('fixed by sales proposal', $exception->getMessage());
        }

        // Checkout itself stays un-intercepted: the retry walks the same pipeline and succeeds,
        // with the negotiated money intact on the second order.
        $retryQuote = $this->cartRepository->get($quoteId);
        $this->prepareForCheckout($retryQuote);
        $secondOrderId = (int)$this->cartManagement->placeOrder($quoteId);
        self::assertGreaterThan($firstOrderId, $secondOrderId, 'The retry must produce a NEW order.');

        $secondOrder = $this->objectManager->get(OrderRepositoryInterface::class)->get($secondOrderId);
        self::assertEqualsWithDelta(
            160.0,
            (float)$secondOrder->getBaseSubtotal(),
            0.001,
            'The negotiated line prices survived the retry unchanged.'
        );

        // THE SECOND HOLE: the link follows the money to the order that actually succeeded.
        self::assertSame(ProposalInterface::STATUS_ORDERED, $this->rawStatus($proposalId));
        self::assertSame(
            (string)$secondOrderId,
            $this->rawColumn($proposalId, 'order_id'),
            'order_id must point at the retried, successful order — not the dead first one.'
        );

        $payloads = $spy->getPayloadsFor(ProposalOrderedPayload::EVENT_NAME);
        self::assertCount(2, $payloads, 'First close + one audited re-link.');
        self::assertNull($payloads[0]->getPreviousOrderId(), 'The first close is not a re-link.');
        self::assertSame($secondOrderId, $payloads[1]->getOrderId());
        self::assertSame(
            $firstOrderId,
            $payloads[1]->getPreviousOrderId(),
            'The re-link names the dead order it moved away from — the audit line carries both ids.'
        );

        // The at-least-once replay of the SAME order: a silent idempotent no-op — nothing dispatched,
        // nothing rewritten.
        $this->objectManager->get(EventManager::class)->dispatch(
            'checkout_submit_all_after',
            ['order' => $secondOrder, 'quote' => $this->cartRepository->get($quoteId)]
        );
        self::assertCount(
            2,
            $spy->getPayloadsFor(ProposalOrderedPayload::EVENT_NAME),
            'A replayed delivery of the same order announces nothing.'
        );
        self::assertSame((string)$secondOrderId, $this->rawColumn($proposalId, 'order_id'));
    }

    /**
     * Make the quote checkout-ready the way a storefront session would (mirrors
     * OrderPlacedObserverTest): real addresses, a real carrier, a real offline payment method.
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
     */
    private function persistOpenProposal(int $customerId, array $items): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Retry-window fixture');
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

        return $this->objectManager->create(ProposalRepositoryInterface::class)->save($proposal);
    }
}
