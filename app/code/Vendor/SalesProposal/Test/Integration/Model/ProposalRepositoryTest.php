<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Integration coverage for the proposal aggregate's persistence core.
 *
 * These tests hit a real database. Besides the CRUD and SearchCriteria contract they assert the two
 * things a mock can never prove:
 *
 * - the NFR query counts (ADR-005): an uncached read costs 2 queries, a repeat read 0, and the cart
 *   lock guard's getByQuoteId() costs 1 query for an unlinked cart and 0 on repeat — measured with
 *   the connection's Zend_Db profiler, not inferred;
 * - that the four declared indexes are actually chosen by the optimizer (EXPLAIN) — including the
 *   order_id one, whose absence made every order read a full table scan until it was declared.
 *
 * ObjectManager use is the integration-test bootstrap exception to the constructor-injection rule.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class ProposalRepositoryTest extends TestCase
{
    /**
     * Customer ids of the fixture proposals; arbitrary, and deliberately not real customers — the
     * aggregate holds customer_id as a plain column with no foreign key into core (ADR-002).
     */
    private const CUSTOMER_A = 9001;
    private const CUSTOMER_B = 9002;

    /**
     * Customer of the setUp warm-up fixture, kept out of the customer range every assertion counts.
     */
    private const CUSTOMER_WARMUP = 9099;

    /**
     * Every property below is nullable on purpose. The integration framework nulls out all test-case
     * properties once the suite ends (TestFramework\Workaround\Cleanup\TestCaseProperties), which is
     * a TypeError on a non-nullable typed property.
     */
    private ?ObjectManagerInterface $objectManager = null;

    /**
     * The repository under test: a cold instance whose identity map is empty, i.e. a fresh request.
     */
    private ?ProposalRepositoryInterface $repository = null;

    /**
     * A second repository instance used to write fixtures, so that fixture writes never warm the
     * identity map of the instance whose query count is being measured.
     */
    private ?ProposalRepositoryInterface $fixtureRepository = null;

    private ?AdapterInterface $connection = null;

    private ?ResourceConnection $resource = null;

    private ?ProposalInterfaceFactory $proposalFactory = null;

    private ?ProposalItemInterfaceFactory $itemFactory = null;

    private ?FeeInterfaceFactory $feeFactory = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->repository = $this->objectManager->create(ProposalRepositoryInterface::class);
        $this->fixtureRepository = $this->objectManager->create(ProposalRepositoryInterface::class);
        $this->resource = $this->objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->proposalFactory = $this->objectManager->get(ProposalInterfaceFactory::class);
        $this->itemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $this->feeFactory = $this->objectManager->get(FeeInterfaceFactory::class);

        // Warm the adapter's DDL cache: describeTable() issues SQL of its own, and it must not land
        // inside a measured window. Saving a fixture describes both tables. It belongs to its own
        // customer so that it can never be counted by a getList assertion.
        $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_WARMUP],
            [['sku' => 'WARM-UP', 'qty' => 1.0, 'price' => 1.0, 'sort' => 0]]
        );
    }

    /**
     * A saved aggregate comes back from the database with every column intact.
     */
    public function testSaveAndGetRoundTripEveryColumn(): void
    {
        $proposal = $this->createProposal(
            [
                ProposalInterface::NAME => 'Q3 negotiated offer — Ünïcode ✓',
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::STORE_ID => 1,
                ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
                ProposalInterface::CURRENCY_CODE => 'EUR',
                ProposalInterface::CUSTOMER_REFERENCE => 'PO-4711',
                ProposalInterface::EXPIRES_AT => '2026-12-31 23:59:59',
                ProposalInterface::TERMS_ACCEPTED_AT => '2026-07-01 10:15:30',
                ProposalInterface::ACTIVATED_AT => '2026-07-02 08:00:00',
                ProposalInterface::MATERIALIZED_QUOTE_ID => 4242,
                ProposalInterface::ORDER_ID => 777,
                ProposalInterface::CREATED_BY_ID => 3,
                ProposalInterface::CREATED_BY_TYPE => 'admin',
            ],
            [
                ['sku' => 'SKU-A', 'qty' => 2.5, 'price' => 1234.5678, 'sort' => 10],
                ['sku' => 'SKU-B', 'qty' => 3.0, 'price' => 10.0001, 'sort' => 20],
            ],
            [
                ['label' => 'Rush handling', 'amount' => 19.99, 'taxClassId' => 2],
                ['label' => 'Pallet deposit', 'amount' => 5.5, 'taxClassId' => 0],
            ]
        );
        $proposalId = (int)$proposal->getEntityId();

        $loaded = $this->repository->get($proposalId);

        self::assertSame('Q3 negotiated offer — Ünïcode ✓', $loaded->getName());
        self::assertSame(self::CUSTOMER_A, $loaded->getCustomerId());
        self::assertSame(1, $loaded->getStoreId());
        self::assertSame(ProposalInterface::STATUS_OPEN, $loaded->getStatus());
        self::assertSame('EUR', $loaded->getCurrencyCode());
        self::assertSame('PO-4711', $loaded->getCustomerReference());
        self::assertSame('2026-12-31 23:59:59', $loaded->getExpiresAt());
        self::assertSame('2026-07-01 10:15:30', $loaded->getTermsAcceptedAt());
        self::assertSame('2026-07-02 08:00:00', $loaded->getActivatedAt());
        self::assertSame(4242, $loaded->getMaterializedQuoteId());
        self::assertSame(777, $loaded->getOrderId());
        self::assertSame(3, $loaded->getCreatedById());
        self::assertSame('admin', $loaded->getCreatedByType());
        self::assertNotNull($loaded->getCreatedAt());
        self::assertNotNull($loaded->getUpdatedAt());

        // Decimal precision: 2.5 * 1234.5678 = 3086.4195 and 3 * 10.0001 = 30.0003, to the scale of
        // the decimal(20,4) columns — not to whatever a float happened to look like in PHP.
        $items = $loaded->getItems();
        self::assertCount(2, $items);
        self::assertSame('SKU-A', $items[0]->getSku());
        self::assertSame(2.5, $items[0]->getQty());
        self::assertSame(1234.5678, $items[0]->getNegotiatedPrice());
        self::assertSame(10, $items[0]->getSortOrder());
        self::assertSame(3086.4195, $items[0]->getRowTotal());
        self::assertSame('SKU-B', $items[1]->getSku());
        self::assertSame(30.0003, $items[1]->getRowTotal());

        // grand_total = 3086.4195 + 30.0003 + 19.99 + 5.5
        self::assertSame(3141.9098, $loaded->getGrandTotal());
        self::assertSame(
            '3141.9098',
            $this->connection->fetchOne(
                $this->connection->select()
                    ->from($this->resource->getTableName('sales_proposal'), ['grand_total'])
                    ->where('entity_id = ?', $proposalId)
            ),
            'The database must hold the grand total at decimal(20,4) precision, not a rounded float.'
        );

        // Fees survive the custom_fees JSON round-trip as FeeInterface value objects (ADR-002).
        $fees = $loaded->getFees();
        self::assertCount(2, $fees);
        self::assertContainsOnlyInstancesOf(FeeInterface::class, $fees);
        self::assertSame('Rush handling', $fees[0]->getLabel());
        self::assertSame(19.99, $fees[0]->getAmount());
        self::assertSame(2, $fees[0]->getTaxClassId());
        self::assertSame('Pallet deposit', $fees[1]->getLabel());
        self::assertSame(5.5, $fees[1]->getAmount());
        self::assertSame(0, $fees[1]->getTaxClassId());
    }

    /**
     * Optional fields the caller never set come back as NULL, not as coerced empty values.
     */
    public function testUnsetOptionalFieldsRoundTripAsNull(): void
    {
        $proposal = $this->createProposal([ProposalInterface::CUSTOMER_ID => self::CUSTOMER_B]);

        $loaded = $this->repository->get((int)$proposal->getEntityId());

        self::assertNull($loaded->getCustomerReference());
        self::assertNull($loaded->getExpiresAt());
        self::assertNull($loaded->getTermsAcceptedAt());
        self::assertNull($loaded->getActivatedAt());
        self::assertNull($loaded->getMaterializedQuoteId());
        self::assertNull($loaded->getOrderId());
        self::assertSame([], $loaded->getFees());
        self::assertSame([], $loaded->getItems());
        self::assertSame(0.0, $loaded->getGrandTotal());

        // No fees means SQL NULL in custom_fees, not an empty JSON array.
        self::assertFalse(
            $this->connection->fetchOne(
                $this->connection->select()
                    ->from($this->resource->getTableName('sales_proposal'), ['custom_fees'])
                    ->where('entity_id = ?', (int)$proposal->getEntityId())
                    ->where('custom_fees IS NOT NULL')
            ),
            'custom_fees must be stored as SQL NULL when the proposal carries no fees.'
        );
    }

    /**
     * Items sharing a sort_order still come back in a stable order, resolved by item_id.
     */
    public function testItemsHydrateInDeterministicOrderOnSortOrderCollision(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A],
            [
                ['sku' => 'FIRST', 'qty' => 1.0, 'price' => 1.0, 'sort' => 5],
                ['sku' => 'SECOND', 'qty' => 1.0, 'price' => 1.0, 'sort' => 5],
                ['sku' => 'THIRD', 'qty' => 1.0, 'price' => 1.0, 'sort' => 1],
            ]
        );

        $items = $this->repository->get((int)$proposal->getEntityId())->getItems();

        self::assertSame(
            ['THIRD', 'FIRST', 'SECOND'],
            array_map(static fn (ProposalItemInterface $item): string => $item->getSku(), $items)
        );
    }

    /**
     * A proposal that does not exist is a NoSuchEntityException, never an empty model.
     */
    public function testGetOfMissingIdThrowsNoSuchEntityException(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository->get(999999);
    }

    /**
     * delete() removes the aggregate root.
     */
    public function testDeleteRemovesTheAggregate(): void
    {
        $proposal = $this->createProposal([ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A]);
        $proposalId = (int)$proposal->getEntityId();

        self::assertTrue($this->repository->delete($this->repository->get($proposalId)));

        $this->expectException(NoSuchEntityException::class);
        $this->repository->get($proposalId);
    }

    /**
     * deleteById() removes the aggregate and purges the identity map, so a later get() in the same
     * request cannot be served a stale instance.
     */
    public function testDeleteByIdRemovesTheAggregateAndPurgesTheIdentityMap(): void
    {
        $proposal = $this->createProposal([ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A]);
        $proposalId = (int)$proposal->getEntityId();

        // Warm the identity map first: this is the edge case where a stale hit would be possible.
        $this->repository->get($proposalId);

        self::assertTrue($this->repository->deleteById($proposalId));

        $this->expectException(NoSuchEntityException::class);
        $this->repository->get($proposalId);
    }

    /**
     * deleteById() of an id that does not exist is a NoSuchEntityException.
     */
    public function testDeleteByIdOfMissingIdThrowsNoSuchEntityException(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository->deleteById(999999);
    }

    /**
     * Deleting a proposal takes its item rows with it, at database level.
     *
     * Asserted against the table rather than through the repository: the point is the foreign key's
     * ON DELETE CASCADE, not what the repository believes about it.
     */
    public function testDeleteCascadesItemRowsAtDatabaseLevel(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A],
            [
                ['sku' => 'CASCADE-1', 'qty' => 1.0, 'price' => 5.0, 'sort' => 0],
                ['sku' => 'CASCADE-2', 'qty' => 2.0, 'price' => 5.0, 'sort' => 1],
            ]
        );
        $proposalId = (int)$proposal->getEntityId();

        self::assertSame(2, $this->countItemRows($proposalId), 'Fixture must have persisted its items.');

        $this->repository->delete($this->repository->get($proposalId));

        self::assertSame(
            0,
            $this->countItemRows($proposalId),
            'sales_proposal_item rows must be gone: the foreign key declares ON DELETE CASCADE.'
        );
    }

    /**
     * getList() filters on customer_id and on status, and reports an accurate total_count.
     */
    public function testGetListFiltersByCustomerAndStatus(): void
    {
        $this->createListFixtures();

        $byCustomer = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, self::CUSTOMER_A)
                ->create()
        );

        self::assertSame(3, $byCustomer->getTotalCount());
        self::assertCount(3, $byCustomer->getItems());
        foreach ($byCustomer->getItems() as $item) {
            self::assertSame(self::CUSTOMER_A, $item->getCustomerId());
        }

        $byStatus = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, [self::CUSTOMER_A, self::CUSTOMER_B], 'in')
                ->addFilter(ProposalInterface::STATUS, ProposalInterface::STATUS_OPEN)
                ->create()
        );

        self::assertSame(2, $byStatus->getTotalCount());
        self::assertCount(2, $byStatus->getItems());

        $combined = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, self::CUSTOMER_A)
                ->addFilter(ProposalInterface::STATUS, ProposalInterface::STATUS_DRAFT)
                ->create()
        );

        self::assertSame(2, $combined->getTotalCount());
        self::assertCount(2, $combined->getItems());
        self::assertSame(
            ['A-draft-1', 'A-draft-2'],
            $this->namesOf($combined->getItems())
        );
    }

    /**
     * getList() paginates, and total_count stays the size of the whole result set, not of the page.
     */
    public function testGetListPaginates(): void
    {
        $this->createListFixtures();

        $criteria = $this->criteriaBuilder()
            ->addFilter(ProposalInterface::CUSTOMER_ID, [self::CUSTOMER_A, self::CUSTOMER_B], 'in')
            ->addSortOrder($this->sortOrder(ProposalInterface::NAME, SortOrder::SORT_ASC))
            ->setPageSize(2)
            ->setCurrentPage(2)
            ->create();

        $page = $this->repository->getList($criteria);

        self::assertSame(5, $page->getTotalCount(), 'total_count must count the whole result set.');
        self::assertCount(2, $page->getItems(), 'A page must hold at most page_size proposals.');
        self::assertSame(['A-open-1', 'B-draft-1'], $this->namesOf($page->getItems()));

        $lastPage = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, [self::CUSTOMER_A, self::CUSTOMER_B], 'in')
                ->addSortOrder($this->sortOrder(ProposalInterface::NAME, SortOrder::SORT_ASC))
                ->setPageSize(2)
                ->setCurrentPage(3)
                ->create()
        );

        self::assertSame(5, $lastPage->getTotalCount());
        self::assertSame(['B-open-1'], $this->namesOf($lastPage->getItems()));
    }

    /**
     * getList() honours the requested sort order, ascending and descending.
     */
    public function testGetListSorts(): void
    {
        $this->createListFixtures();

        $descending = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, [self::CUSTOMER_A, self::CUSTOMER_B], 'in')
                ->addSortOrder($this->sortOrder(ProposalInterface::NAME, SortOrder::SORT_DESC))
                ->create()
        );

        self::assertSame(
            ['B-open-1', 'B-draft-1', 'A-open-1', 'A-draft-2', 'A-draft-1'],
            $this->namesOf($descending->getItems())
        );

        $byTotal = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::CUSTOMER_ID, [self::CUSTOMER_A, self::CUSTOMER_B], 'in')
                ->addSortOrder($this->sortOrder(ProposalInterface::GRAND_TOTAL, SortOrder::SORT_ASC))
                ->create()
        );

        $totals = array_map(
            static fn (ProposalInterface $proposal): float => $proposal->getGrandTotal(),
            $byTotal->getItems()
        );
        $sorted = $totals;
        sort($sorted);
        self::assertSame($sorted, $totals, 'Results must be ordered by grand_total ascending.');
    }

    /**
     * ADR-006: list results carry root-level fields and fees, never items.
     *
     * This is a documented contract, not an accident: hydrating items per row would be the N+1 the
     * performance NFR forbids.
     */
    public function testGetListDoesNotHydrateItems(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_B, ProposalInterface::NAME => 'has-items'],
            [['sku' => 'LIST-1', 'qty' => 2.0, 'price' => 15.0, 'sort' => 0]],
            [['label' => 'Handling', 'amount' => 4.0, 'taxClassId' => 0]]
        );

        self::assertCount(1, $this->repository->get((int)$proposal->getEntityId())->getItems());

        $results = $this->repository->getList(
            $this->criteriaBuilder()
                ->addFilter(ProposalInterface::ENTITY_ID, (int)$proposal->getEntityId())
                ->create()
        );

        self::assertCount(1, $results->getItems());
        $listed = $results->getItems()[0];
        self::assertSame(
            [],
            $listed->getItems(),
            'getList() must not hydrate items (ADR-006) — callers needing items must call get().'
        );
        // Fees, unlike items, live on the root row and therefore cost nothing extra in a listing.
        self::assertCount(1, $listed->getFees());
        self::assertSame(34.0, $listed->getGrandTotal());
    }

    /**
     * Saving a list-sourced proposal must not destroy the items it never carried.
     *
     * The sharp edge ADR-006 accepts: a proposal from getList() has no items, and so does one whose
     * items a caller deliberately cleared. If save() cannot tell the two apart, renaming a proposal
     * straight from a grid row deletes every line it has and zeroes its total. This is the
     * integration-level guard for that.
     */
    public function testSavingAListSourcedProposalKeepsItsItems(): void
    {
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_B,
                ProposalInterface::NAME => 'from-the-grid',
            ],
            [
                ['sku' => 'GRID-1', 'qty' => 2.0, 'price' => 30.0, 'sort' => 0],
                ['sku' => 'GRID-2', 'qty' => 1.0, 'price' => 40.0, 'sort' => 1],
            ]
        );
        $proposalId = (int)$proposal->getEntityId();

        $listed = $this->repository->getList(
            $this->criteriaBuilder()->addFilter(ProposalInterface::ENTITY_ID, $proposalId)->create()
        )->getItems()[0];
        self::assertSame([], $listed->getItems(), 'Precondition: a list row carries no items.');

        $listed->setName('renamed-from-the-grid');
        $this->repository->save($listed);

        $reloaded = $this->objectManager->create(ProposalRepositoryInterface::class)->get($proposalId);
        self::assertSame('renamed-from-the-grid', $reloaded->getName());
        self::assertCount(2, $reloaded->getItems(), 'A partial update must not delete the items it never loaded.');
        self::assertSame(100.0, $reloaded->getGrandTotal(), 'The grand total must survive a partial update.');
        self::assertSame(2, $this->countItemRows($proposalId));
    }

    /**
     * An explicitly emptied item list is still honoured as an instruction to remove every item.
     */
    public function testExplicitlyClearingItemsRemovesThem(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_B],
            [['sku' => 'DOOMED', 'qty' => 1.0, 'price' => 10.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $loaded = $this->repository->get($proposalId);
        $loaded->setItems([]);
        $this->repository->save($loaded);

        $reloaded = $this->objectManager->create(ProposalRepositoryInterface::class)->get($proposalId);
        self::assertSame([], $reloaded->getItems());
        self::assertSame(0.0, $reloaded->getGrandTotal());
        self::assertSame(0, $this->countItemRows($proposalId));
    }

    /**
     * NFR: a full load of an uncached proposal costs exactly two queries — the root row and one item
     * collection. No N+1, no lazy per-item lookup.
     */
    public function testUncachedGetCostsTwoQueries(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A],
            [
                ['sku' => 'Q-1', 'qty' => 1.0, 'price' => 1.0, 'sort' => 0],
                ['sku' => 'Q-2', 'qty' => 1.0, 'price' => 2.0, 'sort' => 1],
                ['sku' => 'Q-3', 'qty' => 1.0, 'price' => 3.0, 'sort' => 2],
            ]
        );
        $proposalId = (int)$proposal->getEntityId();

        $queries = $this->captureQueries(function () use ($proposalId): void {
            $loaded = $this->repository->get($proposalId);
            // Touch the aggregate: neither items nor fees may issue SQL of their own.
            self::assertCount(3, $loaded->getItems());
            self::assertSame([], $loaded->getFees());
        });

        self::assertCount(2, $queries, $this->explainQueries('An uncached get() must cost 2 queries', $queries));
    }

    /**
     * NFR: a repeat get() within the same request is served from the identity map and costs nothing.
     */
    public function testRepeatGetCostsNoQueries(): void
    {
        $proposal = $this->createProposal(
            [ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A],
            [['sku' => 'CACHED', 'qty' => 1.0, 'price' => 9.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        $first = $this->repository->get($proposalId);

        $queries = $this->captureQueries(function () use ($proposalId, $first): void {
            $second = $this->repository->get($proposalId);
            $third = $this->repository->get($proposalId);
            self::assertSame($first, $second);
            self::assertSame($first, $third);
        });

        self::assertCount(
            0,
            $queries,
            $this->explainQueries('A repeat get() must be served from the identity map', $queries)
        );
    }

    /**
     * NFR, and the assertion that carries the whole design: the cart lock guard asks "is this cart
     * linked to a proposal?" on every cart mutation, and for an ordinary (unlinked) cart the answer
     * costs exactly one indexed query per request — and nothing at all on repeat, because the
     * negative answer is cached too (ADR-005). Without that, every normal checkout in the shop would
     * pay a query per guard check to protect the rare locked cart.
     */
    public function testGetByQuoteIdForUnlinkedQuoteCostsOneQueryAndNothingOnRepeat(): void
    {
        $unlinkedQuoteId = 987654;

        $firstCall = $this->captureQueries(function () use ($unlinkedQuoteId): void {
            self::assertNull($this->repository->getByQuoteId($unlinkedQuoteId));
        });

        self::assertCount(
            1,
            $firstCall,
            $this->explainQueries('The guard check must cost a single query', $firstCall)
        );

        $repeatCalls = $this->captureQueries(function () use ($unlinkedQuoteId): void {
            self::assertNull($this->repository->getByQuoteId($unlinkedQuoteId));
            self::assertNull($this->repository->getByQuoteId($unlinkedQuoteId));
            self::assertNull($this->repository->getByQuoteId($unlinkedQuoteId));
        });

        self::assertCount(
            0,
            $repeatCalls,
            $this->explainQueries('A cached null must be a hit, not a miss', $repeatCalls)
        );
    }

    /**
     * A linked quote resolves to its proposal, hydrated, within the two-query budget — and repeat
     * lookups are free.
     */
    public function testGetByQuoteIdForLinkedQuoteCostsTwoQueriesAndNothingOnRepeat(): void
    {
        $quoteId = 55555;
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::MATERIALIZED_QUOTE_ID => $quoteId,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ACTIVATED,
            ],
            [['sku' => 'LINKED', 'qty' => 2.0, 'price' => 12.5, 'sort' => 0]]
        );

        $linked = null;
        $firstCall = $this->captureQueries(function () use ($quoteId, &$linked): void {
            $linked = $this->repository->getByQuoteId($quoteId);
        });

        self::assertInstanceOf(ProposalInterface::class, $linked);
        self::assertSame((int)$proposal->getEntityId(), $linked->getEntityId());
        self::assertCount(1, $linked->getItems());
        self::assertCount(
            2,
            $firstCall,
            $this->explainQueries('A linked lookup must cost the root row plus one item query', $firstCall)
        );

        $repeat = $this->captureQueries(function () use ($quoteId, $linked): void {
            self::assertSame($linked, $this->repository->getByQuoteId($quoteId));
        });

        self::assertCount(0, $repeat, $this->explainQueries('A repeat guard check must be free', $repeat));
    }

    /**
     * The order-side twin of the guard's lookup, measured the same way: an ordinary order — one that was
     * never negotiated, i.e. nearly every order in the store — costs one indexed query to ask about, and
     * nothing at all on repeat.
     */
    public function testGetByOrderIdForAnUnNegotiatedOrderCostsOneQueryAndNothingOnRepeat(): void
    {
        $unNegotiatedOrderId = 876543;

        $firstCall = $this->captureQueries(function () use ($unNegotiatedOrderId): void {
            self::assertNull($this->repository->getByOrderId($unNegotiatedOrderId));
        });

        self::assertCount(
            1,
            $firstCall,
            $this->explainQueries('An order read must cost a single proposal query', $firstCall)
        );

        $repeatCalls = $this->captureQueries(function () use ($unNegotiatedOrderId): void {
            self::assertNull($this->repository->getByOrderId($unNegotiatedOrderId));
            self::assertNull($this->repository->getByOrderId($unNegotiatedOrderId));
        });

        self::assertCount(
            0,
            $repeatCalls,
            $this->explainQueries('A cached null must be a hit, not a miss', $repeatCalls)
        );
    }

    /**
     * An order placed from a proposal resolves back to it, hydrated, and the repeat lookup is free.
     */
    public function testGetByOrderIdResolvesTheNegotiatedOrderToItsProposal(): void
    {
        $orderId = 55556;
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::MATERIALIZED_QUOTE_ID => 55555,
                ProposalInterface::ORDER_ID => $orderId,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ORDERED,
            ],
            [['sku' => 'ORDERED', 'qty' => 2.0, 'price' => 12.5, 'sort' => 0]]
        );

        $linked = $this->repository->getByOrderId($orderId);

        self::assertInstanceOf(ProposalInterface::class, $linked);
        self::assertSame((int)$proposal->getEntityId(), $linked->getEntityId());
        self::assertCount(1, $linked->getItems(), 'A single-entity lookup hydrates the whole aggregate.');

        $repeat = $this->captureQueries(function () use ($orderId, $linked): void {
            self::assertSame($linked, $this->repository->getByOrderId($orderId));
        });

        self::assertCount(0, $repeat, $this->explainQueries('A repeat order lookup must be free', $repeat));
    }

    /**
     * THE REFUSAL, against a real database: a proposal an order was placed from cannot be deleted, and
     * the row — and its items — are still there afterwards.
     *
     * The order's grand total carries this proposal's fee, and the fee's breakdown exists nowhere else.
     * An ordered proposal is history, and history is not deletable (ADR-013).
     */
    public function testAnOrderedProposalCannotBeDeleted(): void
    {
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ORDERED,
                ProposalInterface::MATERIALIZED_QUOTE_ID => 71001,
                ProposalInterface::ORDER_ID => 88001,
            ],
            [['sku' => 'ORDERED', 'qty' => 1.0, 'price' => 99.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->repository->deleteById($proposalId);
            self::fail('A proposal an order was placed from must not be deletable.');
        } catch (CouldNotDeleteException $exception) {
            self::assertStringContainsString('cannot be deleted', $exception->getMessage());
        }

        self::assertSame(
            $proposalId,
            $this->repository->get($proposalId)->getEntityId(),
            'The refused proposal must still be there.'
        );
        self::assertSame(1, $this->countItemRows($proposalId), 'Its items must not have cascaded away.');
    }

    /**
     * THE SECURITY RULE, against a real database: deleting a proposal takes its cart with it, so no
     * unlocked cart full of negotiated prices is ever left behind (ADR-013).
     *
     * The guard decides whether a cart is locked by asking getByQuoteId(). Delete the proposal alone
     * and that answer becomes null: the cart is no longer locked, a qty change makes core wipe
     * custom_price, and the negotiated prices simply fall out of the cart. Here the cart goes with it —
     * asserted against the real quote table, not a mock.
     */
    public function testDeletingAProposalTakesItsCartWithIt(): void
    {
        $quote = $this->createQuote();
        $quoteId = (int)$quote->getId();

        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ACTIVATED,
                ProposalInterface::MATERIALIZED_QUOTE_ID => $quoteId,
            ],
            [['sku' => 'LOCKED', 'qty' => 1.0, 'price' => 99.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        self::assertTrue($this->repository->deleteById($proposalId));

        self::assertSame(
            0,
            $this->countQuoteRows($quoteId),
            'The cart must be gone: a cart left behind without its proposal is an UNLOCKED cart holding '
            . 'negotiated prices, and one qty change wipes them.'
        );

        $this->expectException(NoSuchEntityException::class);
        $this->repository->get($proposalId);
    }

    /**
     * A proposal whose cart Magento already cleaned up (Sales\Cron\CleanExpiredQuotes runs on a
     * schedule) is still deletable — a dead link is harmless, because there is no cart left to unlock.
     */
    public function testAProposalWhoseCartIsAlreadyGoneIsStillDeletable(): void
    {
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ACTIVATED,
                ProposalInterface::MATERIALIZED_QUOTE_ID => 999999,
            ],
            [['sku' => 'ORPHAN', 'qty' => 1.0, 'price' => 10.0, 'sort' => 0]]
        );
        $proposalId = (int)$proposal->getEntityId();

        self::assertTrue($this->repository->deleteById($proposalId));
        self::assertSame(0, $this->countItemRows($proposalId));
    }


    /**
     * After a save, get() returns the freshly persisted state — the identity map is purged on every
     * write, so a stale instance can never be served within the request.
     */
    public function testGetAfterSaveReturnsFreshDataNotAStaleCachedInstance(): void
    {
        $proposal = $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::NAME => 'before',
            ],
            [
                ['sku' => 'KEEP', 'qty' => 1.0, 'price' => 10.0, 'sort' => 0],
                ['sku' => 'DROP', 'qty' => 1.0, 'price' => 40.0, 'sort' => 1],
            ]
        );
        $proposalId = (int)$proposal->getEntityId();

        // Warm the identity map, then mutate through the very same repository instance.
        $cached = $this->repository->get($proposalId);
        self::assertSame('before', $cached->getName());
        self::assertSame(50.0, $cached->getGrandTotal());

        $cached->setName('after');
        $cached->setCustomerReference('PO-CHANGED');
        $cached->setItems([$cached->getItems()[0]]);
        $this->repository->save($cached);

        $reread = $this->repository->get($proposalId);
        self::assertSame('after', $reread->getName());
        self::assertSame('PO-CHANGED', $reread->getCustomerReference());
        self::assertCount(1, $reread->getItems());
        self::assertSame(10.0, $reread->getGrandTotal(), 'grand_total must be recomputed on save.');

        // And the database agrees — the in-request instance is not the only thing that moved on.
        $fresh = $this->objectManager->create(ProposalRepositoryInterface::class)->get($proposalId);
        self::assertSame('after', $fresh->getName());
        self::assertSame('PO-CHANGED', $fresh->getCustomerReference());
        self::assertCount(1, $fresh->getItems());
        self::assertSame('KEEP', $fresh->getItems()[0]->getSku());
        self::assertSame(10.0, $fresh->getGrandTotal());
        self::assertSame(1, $this->countItemRows($proposalId), 'The removed item must be gone from the table.');
    }

    /**
     * The account listing pattern is index-backed: (customer_id, status).
     */
    public function testCustomerStatusListingUsesItsIndex(): void
    {
        $this->createListFixtures();

        $plan = $this->explainProposalQuery(
            'customer_id = ? AND status = ?',
            [self::CUSTOMER_A, ProposalInterface::STATUS_DRAFT]
        );

        self::assertSame('SALES_PROPOSAL_CUSTOMER_ID_STATUS', $plan['key'], $this->describePlan($plan));
    }

    /**
     * The cart lock guard's lookup is index-backed: (materialized_quote_id).
     */
    public function testMaterializedQuoteLookupUsesItsIndex(): void
    {
        $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::MATERIALIZED_QUOTE_ID => 31337,
            ]
        );

        $plan = $this->explainProposalQuery('materialized_quote_id = ?', [31337]);

        self::assertSame('SALES_PROPOSAL_MATERIALIZED_QUOTE_ID', $plan['key'], $this->describePlan($plan));
    }

    /**
     * The order lookup is index-backed: (order_id).
     *
     * It shipped without this index and every order read scanned the whole proposal table. The
     * assertion is the optimizer's own answer, not the presence of the declaration.
     */
    public function testOrderLookupUsesItsIndex(): void
    {
        $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::MATERIALIZED_QUOTE_ID => 31338,
                ProposalInterface::ORDER_ID => 424242,
                ProposalInterface::STATUS => ProposalInterface::STATUS_ORDERED,
            ]
        );

        $plan = $this->explainProposalQuery('order_id = ?', [424242]);

        self::assertSame('SALES_PROPOSAL_ORDER_ID', $plan['key'], $this->describePlan($plan));
    }

    /**
     * The expiration sweep is index-backed: (status, expires_at).
     *
     * The cron asks status = 'open' AND expires_at <= NOW(), and the index is declared in that
     * column order, so the equality leads and the range follows it.
     */
    public function testExpirationSweepUsesItsIndex(): void
    {
        $this->createProposal(
            [
                ProposalInterface::CUSTOMER_ID => self::CUSTOMER_A,
                ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
                ProposalInterface::EXPIRES_AT => '2026-01-01 00:00:00',
            ]
        );

        $plan = $this->explainProposalQuery(
            'status = ? AND expires_at <= ?',
            [ProposalInterface::STATUS_OPEN, '2026-07-12 00:00:00']
        );

        self::assertSame('SALES_PROPOSAL_STATUS_EXPIRES_AT', $plan['key'], $this->describePlan($plan));
    }

    /**
     * Run the given operation with the connection profiler on and return the SQL it issued.
     *
     * Transaction and connect profiles are skipped: only statements count. The framework's database
     * isolation already holds an outer transaction open, so the repository's own BEGIN/COMMIT nest
     * and issue no statement of their own.
     *
     * @return string[]
     */
    private function captureQueries(callable $operation): array
    {
        $profiler = $this->profiler();
        $profiler->clear();
        $profiler->setEnabled(true);

        try {
            $operation();
        } finally {
            $profiler->setEnabled(false);
        }

        $queries = [];
        foreach ($profiler->getQueryProfiles() ?: [] as $profile) {
            $isBookkeeping = $profile->getQueryType()
                & (\Zend_Db_Profiler::TRANSACTION | \Zend_Db_Profiler::CONNECT);
            if ($isBookkeeping) {
                continue;
            }
            $queries[] = $profile->getQuery();
        }
        $profiler->clear();

        return $queries;
    }

    /**
     * The connection's query profiler.
     *
     * getProfiler() lives on the Zend adapter behind Magento's AdapterInterface, so the concrete
     * type is asserted rather than assumed.
     */
    private function profiler(): \Zend_Db_Profiler
    {
        $connection = $this->connection;
        self::assertInstanceOf(
            Mysql::class,
            $connection,
            'Query counting requires the PDO MySQL adapter and its Zend_Db profiler.'
        );

        return $connection->getProfiler();
    }

    /**
     * Turn a measured query window into a readable assertion message.
     *
     * @param string[] $queries
     */
    private function explainQueries(string $message, array $queries): string
    {
        return $message . '. Queries actually issued (' . count($queries) . '):' . PHP_EOL
            . implode(PHP_EOL, array_map(static fn (string $sql): string => '  - ' . $sql, $queries));
    }

    /**
     * EXPLAIN a query against sales_proposal and return its single plan row.
     *
     * @param array<int, mixed> $bind
     * @return array<string, mixed>
     */
    private function explainProposalQuery(string $where, array $bind): array
    {
        $table = $this->resource->getTableName('sales_proposal');
        $plan = $this->connection->fetchRow(
            sprintf('EXPLAIN SELECT * FROM %s WHERE %s', $this->connection->quoteIdentifier($table), $where),
            $bind
        );

        self::assertIsArray($plan, 'EXPLAIN must return a plan row.');

        return $plan;
    }

    /**
     * Render an EXPLAIN row for an assertion message.
     *
     * @param array<string, mixed> $plan
     */
    private function describePlan(array $plan): string
    {
        return sprintf(
            'The query must be served by its index, not by a scan. EXPLAIN says: type=%s, '
            . 'possible_keys=%s, key=%s, rows=%s.',
            (string)($plan['type'] ?? ''),
            (string)($plan['possible_keys'] ?? 'NULL'),
            (string)($plan['key'] ?? 'NULL'),
            (string)($plan['rows'] ?? '')
        );
    }

    /**
     * Persist a proposal fixture through the repository.
     *
     * @param array<string, mixed> $data Root-level field values, keyed by ProposalInterface constant.
     * @param array<int, array<string, mixed>> $items Item specs: sku, qty, price, sort.
     * @param array<int, array<string, mixed>> $fees Fee specs: label, amount, taxClassId.
     */
    private function createProposal(array $data = [], array $items = [], array $fees = []): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->proposalFactory->create();
        $proposal->setName($data[ProposalInterface::NAME] ?? 'Fixture proposal');
        $proposal->setCustomerId($data[ProposalInterface::CUSTOMER_ID] ?? self::CUSTOMER_A);
        $proposal->setStoreId($data[ProposalInterface::STORE_ID] ?? 1);
        $proposal->setStatus($data[ProposalInterface::STATUS] ?? ProposalInterface::STATUS_DRAFT);
        $proposal->setCurrencyCode($data[ProposalInterface::CURRENCY_CODE] ?? 'USD');
        $proposal->setCreatedById($data[ProposalInterface::CREATED_BY_ID] ?? 1);
        $proposal->setCreatedByType($data[ProposalInterface::CREATED_BY_TYPE] ?? 'admin');
        $proposal->setCustomerReference($data[ProposalInterface::CUSTOMER_REFERENCE] ?? null);
        $proposal->setExpiresAt($data[ProposalInterface::EXPIRES_AT] ?? null);
        $proposal->setTermsAcceptedAt($data[ProposalInterface::TERMS_ACCEPTED_AT] ?? null);
        $proposal->setActivatedAt($data[ProposalInterface::ACTIVATED_AT] ?? null);
        $proposal->setMaterializedQuoteId($data[ProposalInterface::MATERIALIZED_QUOTE_ID] ?? null);
        $proposal->setOrderId($data[ProposalInterface::ORDER_ID] ?? null);

        $proposal->setItems(array_map(
            function (array $spec): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $this->itemFactory->create();
                $item->setSku((string)$spec['sku']);
                $item->setQty((float)$spec['qty']);
                $item->setNegotiatedPrice((float)$spec['price']);
                $item->setSortOrder((int)($spec['sort'] ?? 0));

                return $item;
            },
            $items
        ));

        if ($fees !== []) {
            $proposal->setFees(array_map(
                fn (array $spec): FeeInterface => $this->feeFactory->create([
                    'label' => (string)$spec['label'],
                    'amount' => (float)$spec['amount'],
                    'taxClassId' => (int)($spec['taxClassId'] ?? 0),
                ]),
                $fees
            ));
        }

        return $this->fixtureRepository->save($proposal);
    }

    /**
     * Five proposals across two customers and two statuses, for the getList matrix.
     */
    private function createListFixtures(): void
    {
        $specs = [
            ['A-draft-1', self::CUSTOMER_A, ProposalInterface::STATUS_DRAFT, 10.0],
            ['A-draft-2', self::CUSTOMER_A, ProposalInterface::STATUS_DRAFT, 40.0],
            ['A-open-1', self::CUSTOMER_A, ProposalInterface::STATUS_OPEN, 20.0],
            ['B-draft-1', self::CUSTOMER_B, ProposalInterface::STATUS_DRAFT, 50.0],
            ['B-open-1', self::CUSTOMER_B, ProposalInterface::STATUS_OPEN, 30.0],
        ];

        foreach ($specs as [$name, $customerId, $status, $price]) {
            $this->createProposal(
                [
                    ProposalInterface::NAME => $name,
                    ProposalInterface::CUSTOMER_ID => $customerId,
                    ProposalInterface::STATUS => $status,
                ],
                [['sku' => $name . '-SKU', 'qty' => 1.0, 'price' => $price, 'sort' => 0]]
            );
        }
    }

    /**
     * Create a real, persisted cart so the delete cascade has something to actually delete.
     */
    private function createQuote(): CartInterface
    {
        $quote = Bootstrap::getObjectManager()->create(CartInterface::class);
        $quote->setStoreId(1);
        $quote->setIsActive(true);
        $quote->setCustomerIsGuest(true);
        Bootstrap::getObjectManager()->get(CartRepositoryInterface::class)->save($quote);

        return $quote;
    }

    /**
     * Count the quote rows with the given id, straight from the table — the cascade is only proven if
     * the row is really gone.
     */
    private function countQuoteRows(int $quoteId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['COUNT(*)'])
                ->where('entity_id = ?', $quoteId)
        );
    }

    /**
     * Count the item rows a proposal owns, straight from the table.
     */
    private function countItemRows(int $proposalId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal_item'), ['COUNT(*)'])
                ->where('proposal_id = ?', $proposalId)
        );
    }

    /**
     * @param ProposalInterface[] $proposals
     * @return string[]
     */
    private function namesOf(array $proposals): array
    {
        return array_map(static fn (ProposalInterface $proposal): string => $proposal->getName(), $proposals);
    }

    /**
     * A search criteria builder, fresh for each criteria so filter groups never leak between them.
     */
    private function criteriaBuilder(): SearchCriteriaBuilder
    {
        return $this->objectManager->create(SearchCriteriaBuilder::class);
    }

    /**
     * Build a sort order for the given field.
     */
    private function sortOrder(string $field, string $direction): SortOrder
    {
        /** @var SortOrderBuilder $builder */
        $builder = $this->objectManager->create(SortOrderBuilder::class);

        return $builder->setField($field)->setDirection($direction)->create();
    }
}
