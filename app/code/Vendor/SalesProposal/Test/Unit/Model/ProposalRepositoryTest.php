<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Fee;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\ProposalFactory;
use Vendor\SalesProposal\Model\ProposalItem;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposal\Model\ResourceModel\Proposal\Collection as ProposalCollection;
use Vendor\SalesProposal\Model\ResourceModel\Proposal\CollectionFactory as ProposalCollectionFactory;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\Collection as ProposalItemCollection;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\CollectionFactory as ProposalItemCollectionFactory;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterfaceFactory;

/**
 * The repository's two load-bearing behaviors are the request-scope identity map (ADR-005) and the
 * server-side recomputation of derived money (ADR-004). Both are asserted here by counting how often
 * the resource is actually touched — a query-count assertion is the only kind that can fail loudly
 * when someone "optimizes" the map away.
 */
class ProposalRepositoryTest extends TestCase
{
    /**
     * @var ProposalResource&MockObject
     */
    private ProposalResource $proposalResource;

    /**
     * @var ProposalItemResource&MockObject
     */
    private ProposalItemResource $itemResource;

    /**
     * @var ProposalCollectionFactory&MockObject
     */
    private ProposalCollectionFactory $proposalCollectionFactory;

    /**
     * @var ProposalItemCollectionFactory&MockObject
     */
    private ProposalItemCollectionFactory $itemCollectionFactory;

    /**
     * @var CollectionProcessorInterface&MockObject
     */
    private CollectionProcessorInterface $collectionProcessor;

    /**
     * @var ProposalSearchResultsInterfaceFactory&MockObject
     */
    private ProposalSearchResultsInterfaceFactory $searchResultsFactory;

    /**
     * @var AdapterInterface&MockObject
     */
    private AdapterInterface $connection;

    /**
     * The proposal row the stubbed resource "finds", or null when no row matches.
     *
     * @var array<string, mixed>|null
     */
    private ?array $rootRow = null;

    /**
     * Items the stubbed item collection returns, i.e. the item rows currently in the database.
     *
     * @var ProposalItem[]
     */
    private array $persistedItems = [];

    /**
     * How many item-collection queries the repository issued.
     *
     * @var int
     */
    private int $itemQueries = 0;

    /**
     * @var ProposalRepository
     */
    private ProposalRepository $repository;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->proposalResource = $this->createMock(ProposalResource::class);
        $this->itemResource = $this->createMock(ProposalItemResource::class);
        $this->proposalCollectionFactory = $this->createMock(ProposalCollectionFactory::class);
        $this->itemCollectionFactory = $this->createMock(ProposalItemCollectionFactory::class);
        $this->collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $this->searchResultsFactory = $this->createMock(ProposalSearchResultsInterfaceFactory::class);
        $this->connection = $this->createMock(AdapterInterface::class);

        $this->proposalResource->method('getConnection')->willReturn($this->connection);
        $this->itemCollectionFactory->method('create')->willReturnCallback(
            function (): ProposalItemCollection {
                $this->itemQueries++;

                return $this->makeItemCollection($this->persistedItems);
            }
        );
        $this->stubResourceBehavior();

        $proposalFactory = $this->createMock(ProposalFactory::class);
        $proposalFactory->method('create')->willReturnCallback(fn(): Proposal => $this->makeProposal());

        $this->repository = new ProposalRepository(
            $this->proposalResource,
            $proposalFactory,
            $this->itemResource,
            $this->proposalCollectionFactory,
            $this->itemCollectionFactory,
            $this->collectionProcessor,
            $this->searchResultsFactory
        );
    }

    public function testGetLoadsTheAggregateOnceAndServesRepeatsFromTheIdentityMap(): void
    {
        $this->persistedItems = [
            $this->makeItem(['item_id' => 11, 'proposal_id' => 1, 'sku' => 'A', 'sort_order' => 0]),
            $this->makeItem(['item_id' => 12, 'proposal_id' => 1, 'sku' => 'B', 'sort_order' => 1]),
        ];
        $this->stubRootLoad(['entity_id' => 1, 'name' => 'Offer']);

        $first = $this->repository->get(1);
        $second = $this->repository->get(1);

        self::assertSame($first, $second, 'A repeat get() must return the very instance already loaded.');
        self::assertCount(2, $first->getItems());
        self::assertSame(1, $this->itemQueries, 'A repeat get() must not re-query the items.');
    }

    public function testGetThrowsNoSuchEntityExceptionForAnUnknownProposal(): void
    {
        $this->stubRootLoad(null);

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage('No sales proposal with ID "404" exists.');

        $this->repository->get(404);
    }

    /**
     * The critical identity-map case: an ordinary, unlinked cart. The guard asks on every cart
     * mutation, so the "no proposal here" answer must be cached — the resource is hit exactly once,
     * never twice.
     */
    public function testGetByQuoteIdCachesTheNegativeAnswer(): void
    {
        $this->stubRootLoad(null);
        $this->proposalResource->expects(self::once())->method('load');

        self::assertNull($this->repository->getByQuoteId(42));
        self::assertNull($this->repository->getByQuoteId(42));
        self::assertNull($this->repository->getByQuoteId(42));
        self::assertSame(0, $this->itemQueries, 'An unlinked quote must not trigger an item query.');
    }

    public function testGetByQuoteIdServesRepeatLookupsFromTheIdentityMap(): void
    {
        $this->stubRootLoad(['entity_id' => 3, 'materialized_quote_id' => 77]);

        $first = $this->repository->getByQuoteId(77);
        $second = $this->repository->getByQuoteId(77);

        self::assertNotNull($first);
        self::assertSame($first, $second);
        self::assertSame(1, $this->itemQueries);
    }

    public function testSaveRecomputesTotalsAndIgnoresTheValuesTheCallerSupplied(): void
    {
        $proposal = $this->makeProposal([
            'entity_id' => 7,
            'grand_total' => 0.01,
            'custom_fees' => '[{"label":"Rush","amount":5,"tax_class_id":2}]',
        ]);
        $proposal->setItems([
            $this->makeItem(['item_id' => 11, 'qty' => 2.0, 'negotiated_price' => 10.0, 'row_total' => 999.0]),
            $this->makeItem(['item_id' => 12, 'qty' => 3.0, 'negotiated_price' => 1.5, 'row_total' => -1.0]),
        ]);

        $saved = $this->repository->save($proposal);

        $items = $saved->getItems();
        self::assertSame(20.0, $items[0]->getRowTotal(), 'row_total must be qty * negotiated_price.');
        self::assertSame(4.5, $items[1]->getRowTotal());
        self::assertSame(29.5, $saved->getGrandTotal(), 'grand_total must be the item rows plus the fees.');
    }

    public function testSaveRunsInATransactionAndPersistsItemsThroughTheItemResource(): void
    {
        $proposal = $this->makeProposal(['entity_id' => 7]);
        $proposal->setItems([$this->makeItem(['item_id' => 11, 'qty' => 1.0, 'negotiated_price' => 4.0])]);

        $this->connection->expects(self::once())->method('beginTransaction');
        $this->connection->expects(self::once())->method('commit');
        $this->connection->expects(self::never())->method('rollBack');
        $this->itemResource->expects(self::once())->method('save');

        $this->repository->save($proposal);
    }

    public function testSaveDeletesTheItemsTheAggregateNoLongerCarries(): void
    {
        $kept = $this->makeItem(['item_id' => 11, 'qty' => 1.0, 'negotiated_price' => 4.0]);
        $removed = $this->makeItem(['item_id' => 12, 'qty' => 1.0, 'negotiated_price' => 4.0]);
        $this->persistedItems = [$kept, $removed];

        $proposal = $this->makeProposal(['entity_id' => 7]);
        $proposal->setItems([$kept]);

        $this->itemResource->expects(self::once())
            ->method('delete')
            ->with(self::identicalTo($removed))
            ->willReturn($this->itemResource);

        $this->repository->save($proposal);
    }

    /**
     * The identity map must not outlive the request that built it.
     *
     * php-fpm throws the process away, but a queue consumer or an application-server worker keeps this
     * singleton alive, and a second request would otherwise be served the first request's proposals —
     * and its cached "this quote is not linked" answers. Both maps must be empty afterwards, which is
     * observable as: the next lookup queries the database again.
     */
    public function testResetStateClearsBothIdentityMapsSoALongLivedWorkerCannotServeStaleProposals(): void
    {
        $this->stubRootLoad(['entity_id' => 1, 'name' => 'From the first request']);
        $this->repository->get(1);
        self::assertNull($this->repository->getByQuoteId(55));

        $this->repository->_resetState();

        // Both maps are cold again: each lookup goes back to the resource.
        $this->proposalResource->expects(self::exactly(2))
            ->method('load');

        $this->repository->get(1);
        $this->repository->getByQuoteId(55);
    }

    /**
     * The aggregate-destroying case, and the reason hydrateItemsIfNeverLoaded() exists.
     *
     * getList() hands back proposals with no items by design (ADR-006). Passing such a proposal to
     * save() — say, to correct its name — must not diff its empty item list against the persisted
     * rows and delete every one of them. The items are loaded from the database first, survive the
     * save untouched, and the grand total is recomputed from them, not zeroed.
     */
    public function testSaveOfAListSourcedProposalDoesNotDestroyTheItemsItNeverLoaded(): void
    {
        $persisted = $this->makeItem(['item_id' => 21, 'qty' => 2.0, 'negotiated_price' => 10.0]);
        $this->persistedItems = [$persisted];

        // Exactly what getList() produces: a hydrated root row that was never given its items.
        $listSourced = $this->makeProposal(['entity_id' => 7, 'name' => 'Renamed in a grid']);

        $this->itemResource->expects(self::never())
            ->method('delete');

        $saved = $this->repository->save($listSourced);

        self::assertSame([$persisted], $saved->getItems(), 'The persisted items must survive the save.');
        self::assertSame(20.0, $saved->getGrandTotal(), 'The total must be recomputed from the real items.');
    }

    /**
     * The other side of that coin: an explicitly emptied item list is an instruction, not an
     * accident, and must still remove every item.
     */
    public function testSaveOfAnExplicitlyClearedItemListStillRemovesEveryItem(): void
    {
        $persisted = $this->makeItem(['item_id' => 22, 'qty' => 1.0, 'negotiated_price' => 5.0]);
        $this->persistedItems = [$persisted];

        $proposal = $this->makeProposal(['entity_id' => 8]);
        $proposal->setItems([]);

        $this->itemResource->expects(self::once())
            ->method('delete')
            ->with(self::identicalTo($persisted))
            ->willReturn($this->itemResource);

        $saved = $this->repository->save($proposal);

        self::assertSame([], $saved->getItems());
        self::assertSame(0.0, $saved->getGrandTotal());
    }

    /**
     * Save must purge both maps: the entry holding the previously loaded (now stale) instance, and
     * the cached "no proposal on this quote" answer for the quote the proposal has just been linked
     * to. Afterwards the freshly saved instance is what both maps serve.
     */
    public function testSavePurgesBothIdentityMapsAndReRegistersTheFreshInstance(): void
    {
        $this->stubRootLoad(['entity_id' => 1, 'name' => 'Stale']);
        $stale = $this->repository->get(1);
        self::assertNull($this->repository->getByQuoteId(99), 'Quote 99 is unlinked at this point.');

        $fresh = $this->makeProposal(['entity_id' => 1, 'name' => 'Fresh', 'materialized_quote_id' => 99]);

        $this->repository->save($fresh);

        self::assertSame($fresh, $this->repository->get(1), 'get() must not serve the stale instance.');
        self::assertNotSame($stale, $this->repository->get(1));
        self::assertSame(
            $fresh,
            $this->repository->getByQuoteId(99),
            'The cached negative answer for quote 99 must have been purged by the save.'
        );
    }

    /**
     * Unlinking a proposal from its quote must drop the quote key it used to occupy, so the next
     * guard lookup for that quote re-queries instead of being handed the entity that no longer
     * claims it.
     */
    public function testSavePurgesTheQuoteKeyOfAnEntityThatWasUnlinked(): void
    {
        $this->stubRootLoad(['entity_id' => 1, 'materialized_quote_id' => 50]);
        $linked = $this->repository->getByQuoteId(50);
        self::assertNotNull($linked);

        $linked->setMaterializedQuoteId(null);
        $this->repository->save($linked);

        $this->stubRootLoad(null);
        self::assertNull($this->repository->getByQuoteId(50), 'The stale quote linkage must have been purged.');
    }

    public function testSaveWrapsPersistenceFailuresInCouldNotSaveExceptionWithTheOriginalCause(): void
    {
        $cause = new \RuntimeException('deadlock found when trying to get lock');
        $this->proposalResource->method('save')->willThrowException($cause);
        $this->connection->expects(self::once())->method('rollBack');

        $proposal = $this->makeProposal(['entity_id' => 7]);

        try {
            $this->repository->save($proposal);
            self::fail('A persistence failure must surface as a CouldNotSaveException.');
        } catch (CouldNotSaveException $exception) {
            self::assertSame('The sales proposal could not be saved.', $exception->getMessage());
            self::assertSame($cause, $exception->getPrevious(), 'The original exception must be chained.');
        }
    }

    public function testDeletePurgesTheIdentityMapSoTheProposalIsGoneFromTheRequest(): void
    {
        $this->stubRootLoad(['entity_id' => 1, 'name' => 'Doomed']);
        $proposal = $this->repository->get(1);

        self::assertTrue($this->repository->delete($proposal));

        $this->stubRootLoad(null);
        $this->expectException(NoSuchEntityException::class);
        $this->repository->get(1);
    }

    public function testDeleteWrapsFailuresInCouldNotDeleteExceptionWithTheOriginalCause(): void
    {
        $cause = new \RuntimeException('cannot delete or update a parent row');
        $this->proposalResource->method('delete')->willThrowException($cause);

        try {
            $this->repository->delete($this->makeProposal(['entity_id' => 7]));
            self::fail('A deletion failure must surface as a CouldNotDeleteException.');
        } catch (CouldNotDeleteException $exception) {
            self::assertSame('The sales proposal could not be deleted.', $exception->getMessage());
            self::assertSame($cause, $exception->getPrevious(), 'The original exception must be chained.');
        }
    }

    public function testDeleteByIdThrowsNoSuchEntityExceptionForAnUnknownProposal(): void
    {
        $this->stubRootLoad(null);

        $this->expectException(NoSuchEntityException::class);

        $this->repository->deleteById(404);
    }

    public function testDeleteByIdDeletesTheLoadedAggregate(): void
    {
        $this->stubRootLoad(['entity_id' => 1]);
        $this->proposalResource->expects(self::once())->method('delete')->willReturn($this->proposalResource);

        self::assertTrue($this->repository->deleteById(1));
    }

    /**
     * ADR-006: a listing must never pay for line items it does not render.
     */
    public function testGetListDoesNotHydrateItems(): void
    {
        $listed = $this->makeProposal(['entity_id' => 1, 'name' => 'Listed']);
        $searchCriteria = $this->createMock(SearchCriteriaInterface::class);

        $collection = $this->createMock(ProposalCollection::class);
        $collection->method('getItems')->willReturn([1 => $listed]);
        $collection->method('getSize')->willReturn(1);
        $this->proposalCollectionFactory->method('create')->willReturn($collection);

        $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);
        $this->collectionProcessor->expects(self::once())
            ->method('process')
            ->with($searchCriteria, $collection);
        $searchResults->expects(self::once())->method('setSearchCriteria')->with($searchCriteria);
        $searchResults->expects(self::once())->method('setItems')->with([$listed]);
        $searchResults->expects(self::once())->method('setTotalCount')->with(1);

        $result = $this->repository->getList($searchCriteria);

        self::assertSame($searchResults, $result);
        self::assertSame(0, $this->itemQueries, 'getList() must not issue a single item query.');
        self::assertSame([], $listed->getItems());
    }

    /**
     * Teach the mocked resources to behave like the database: load() finds whatever row the test has
     * put in place, save() stamps an id on a brand-new row, delete() succeeds.
     *
     * Registered once, in setUp: the tests then only move $rootRow around, and any expects() they add
     * on top counts invocations without replacing this behavior.
     */
    private function stubResourceBehavior(): void
    {
        $this->proposalResource->method('load')->willReturnCallback(
            function (AbstractModel $proposal, $value, $field = null): ProposalResource {
                $field = $field ?? ProposalInterface::ENTITY_ID;
                $row = $this->rootRow;
                if ($row !== null && isset($row[$field]) && (int)$row[$field] === (int)$value) {
                    $proposal->setData($row);
                }

                return $this->proposalResource;
            }
        );
        $this->proposalResource->method('save')->willReturnCallback(
            function (AbstractModel $proposal): ProposalResource {
                if ($proposal->getData(ProposalInterface::ENTITY_ID) === null) {
                    $proposal->setData(ProposalInterface::ENTITY_ID, 1);
                }

                return $this->proposalResource;
            }
        );
        $this->proposalResource->method('delete')->willReturn($this->proposalResource);
        $this->itemResource->method('save')->willReturn($this->itemResource);
        $this->itemResource->method('delete')->willReturn($this->itemResource);
    }

    /**
     * Put a proposal row (or no row at all) behind the resource's load().
     *
     * @param array<string, mixed>|null $row
     */
    private function stubRootLoad(?array $row): void
    {
        $this->rootRow = $row;
    }

    /**
     * Build an item collection stub returning the given rows.
     *
     * @param ProposalItem[] $items
     * @return ProposalItemCollection&MockObject
     */
    private function makeItemCollection(array $items): ProposalItemCollection
    {
        $keyed = [];
        foreach ($items as $item) {
            $keyed[(int)$item->getItemId()] = $item;
        }

        $collection = $this->createMock(ProposalItemCollection::class);
        $collection->method('addFieldToFilter')->willReturn($collection);
        $collection->method('setOrder')->willReturn($collection);
        $collection->method('getItems')->willReturn($keyed);

        return $collection;
    }

    /**
     * Build a real proposal model on mocked framework plumbing.
     *
     * @param array<string, mixed> $data
     */
    private function makeProposal(array $data = []): Proposal
    {
        $resource = $this->createMock(ProposalResource::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        $feeFactory = $this->createMock(FeeInterfaceFactory::class);
        $feeFactory->method('create')->willReturnCallback(
            fn(array $feeData): Fee => new Fee($feeData['label'], $feeData['amount'], $feeData['taxClassId'])
        );

        return new Proposal(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            new Json(),
            $feeFactory,
            $resource,
            null,
            $data
        );
    }

    /**
     * Build a real item model on mocked framework plumbing.
     *
     * @param array<string, mixed> $data
     */
    private function makeItem(array $data = []): ProposalItem
    {
        $resource = $this->createMock(ProposalItemResource::class);
        $resource->method('getIdFieldName')->willReturn('item_id');

        return new ProposalItem(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            $resource,
            null,
            $data
        );
    }
}
