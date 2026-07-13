<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Materializer;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Model\Event\ProposalActivatedPayload;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\MaterializerInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Idempotent re-enable against the real quote engine (bolt 008, story 004).
 *
 * The properties under test are exactly the ones a unit test cannot prove: that a second enable leaves
 * ONE quote row in the database, that the active-cart flag really moves between real carts and back,
 * that the negotiated money on the re-activated cart is byte-identical to what was verified at first
 * activation, and that a cart deleted the way Magento's own CleanExpiredQuotes cron would delete it is
 * rebuilt, relinked and re-verified — all without a second activation event, because no transition
 * happened (ADR-008).
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ReEnableTest extends ManagementIntegrationTestCase
{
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
     * Double-enable is convergence, not duplication (story 004 AC3 + the already-active no-op edge):
     * the second call returns the same quote, creates no second row, leaves the linkage untouched —
     * and across BOTH calls exactly one salesproposal_activated is dispatched, because the second call
     * transitions nothing.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testDoubleEnableCreatesNoSecondQuoteAndNoSecondEvent(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalActivatedPayload::EVENT_NAME], $spy);

        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $first = $this->materializer()->materialize($proposalId);
        $rowsAfterFirst = $this->countQuotesFor($customerId);

        $second = $this->materializer()->materialize($proposalId);

        self::assertSame((int)$first->getId(), (int)$second->getId(), 'Re-enable must not build a second quote.');
        self::assertSame((string)$first->getId(), $this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus($proposalId));
        self::assertSame(
            $rowsAfterFirst,
            $this->countQuotesFor($customerId),
            'The second enable must not add a single quote row.'
        );
        self::assertSame(
            1,
            $this->countActiveQuotesFor($customerId),
            'Exactly one active cart at any time.'
        );
        self::assertTrue($this->cartIsActive((int)$second->getId()));
        self::assertCount(
            1,
            $spy->getPayloadsFor(ProposalActivatedPayload::EVENT_NAME),
            'The second enable transitions nothing, so it must announce nothing.'
        );
    }

    /**
     * The deterministic switch (story 004 AC2 + AC5): another cart has become the active cart since
     * activation; re-enable deactivates it (kept, is_active = 0) and makes the materialized quote the
     * active cart again — with its items, custom prices and totals byte-identical to what the first
     * activation verified. No rebuild, no drift.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testReEnableSwitchesBackAndLeavesTheMoneyUntouched(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $materializedId = (int)$this->materializer()->materialize($proposalId)->getId();
        $before = $this->moneySnapshot($materializedId);

        // Another cart takes over — the state a customer produces by shopping on after activation.
        $this->forceQuoteInactive($materializedId);
        $regularCartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        self::assertNotSame($materializedId, $regularCartId, 'The takeover cart must be a genuinely new quote.');
        self::assertTrue($this->cartIsActive($regularCartId));

        $switched = $this->materializer()->materialize($proposalId);

        self::assertSame($materializedId, (int)$switched->getId(), 'The existing materialized quote switches back.');
        self::assertTrue($this->cartIsActive($materializedId));
        self::assertFalse($this->cartIsActive($regularCartId), 'The regular cart is kept, deactivated.');
        self::assertSame((string)$materializedId, $this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus($proposalId));
        self::assertSame(
            $before,
            $this->moneySnapshot($materializedId),
            'The switch is an active-flag move: every negotiated number must be byte-identical.'
        );
    }

    /**
     * The gone-cart path (story 004 CORRECTED AC, ADR-013): the materialized quote is deleted the way
     * CleanExpiredQuotes would delete it; re-enable builds a FRESH quote, relinks the proposal, and the
     * negotiated invariant verifies exactly as on first activation — while the status stays activated
     * and no second activation event fires.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testAGoneCartIsRematerializedAndRelinked(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalActivatedPayload::EVENT_NAME], $spy);

        $proposal = $this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]],
            [['label' => 'Pallet deposit', 'amount' => 25.0, 'taxClassId' => 2]]
        );
        $proposalId = (int)$proposal->getEntityId();
        $grandTotal = $this->reload($proposalId)->getGrandTotal();

        $firstQuoteId = (int)$this->materializer()->materialize($proposalId)->getId();

        // The cron's move: the quote row disappears; the proposal's link now dangles (no FK — ADR-013).
        $this->cartRepository->delete($this->cartRepository->get($firstQuoteId));

        /** @var Quote $rebuilt */
        $rebuilt = $this->materializer()->materialize($proposalId);
        $rebuiltId = (int)$rebuilt->getId();

        self::assertNotSame($firstQuoteId, $rebuiltId, 'A vanished cart must be rebuilt, not resurrected.');
        self::assertSame((string)$rebuiltId, $this->rawColumn($proposalId, 'materialized_quote_id'));
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $this->rawStatus($proposalId));
        self::assertTrue($this->cartIsActive($rebuiltId));
        self::assertEqualsWithDelta(
            $grandTotal,
            round((float)$rebuilt->getBaseSubtotal() + $this->feeBaseAmount($rebuilt), 4),
            0.0001,
            'The rebuilt cart must verify against the offer exactly as the first one did.'
        );
        self::assertCount(
            1,
            $spy->getPayloadsFor(ProposalActivatedPayload::EVENT_NAME),
            'Re-materialization is not a transition and must not announce one.'
        );
    }

    /**
     * The materializer built by DI for the customer currently acting.
     */
    private function materializer(): MaterializerInterface
    {
        return $this->objectManager->create(MaterializerInterface::class);
    }

    /**
     * Every negotiated number on the quote, straight from the database, for byte-identity assertions.
     *
     * @return array<string, mixed>
     */
    private function moneySnapshot(int $quoteId): array
    {
        $quote = $this->connection->fetchRow(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['base_subtotal', 'base_grand_total'])
                ->where('entity_id = ?', $quoteId)
        );
        $items = $this->connection->fetchAll(
            $this->connection->select()
                ->from(
                    $this->resource->getTableName('quote_item'),
                    ['sku', 'qty', 'custom_price', 'base_price', 'base_row_total']
                )
                ->where('quote_id = ?', $quoteId)
                ->order('item_id ASC')
        );

        return ['quote' => $quote, 'items' => $items];
    }

    /**
     * Whether the quote with the given id is currently active.
     */
    private function cartIsActive(int $quoteId): bool
    {
        return (bool)$this->cartRepository->get($quoteId)->getIsActive();
    }

    /**
     * Deactivate a quote through the repository, modelling the moment another cart takes over.
     */
    private function forceQuoteInactive(int $quoteId): void
    {
        $quote = $this->cartRepository->get($quoteId);
        $quote->setIsActive(false);
        $this->cartRepository->save($quote);
    }

    /**
     * How many quote rows the customer owns — compared before/after, because the shared sandbox
     * database may carry quote rows older than this test.
     */
    private function countQuotesFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
        );
    }

    /**
     * How many of the customer's quote rows are active — the "exactly one active cart" assertion.
     */
    private function countActiveQuotesFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
                ->where('is_active = 1')
        );
    }

    /**
     * The base-currency fee amount the collector wrote onto the shipping address.
     */
    private function feeBaseAmount(Quote $quote): float
    {
        return (float)$quote->getShippingAddress()->getData('base_salesproposal_fee_amount');
    }

    /**
     * Persist an open proposal for the given customer through a repository instance of its own, so the
     * fixture write never warms the identity map of the instance under test.
     *
     * @param array<int, array{sku: string, qty: float, price: float}> $items
     * @param array<int, array{label: string, amount: float, taxClassId?: int}> $fees
     */
    private function persistOpenProposal(int $customerId, array $items, array $fees = []): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Re-enable fixture');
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
