<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\CartRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Fee;
use Vendor\SalesProposal\Model\Proposal;
use Vendor\SalesProposal\Model\ProposalFactory;
use Vendor\SalesProposal\Model\ProposalRepository;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposal\Model\ResourceModel\Proposal\CollectionFactory as ProposalCollectionFactory;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\Collection as ProposalItemCollection;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\CollectionFactory as ProposalItemCollectionFactory;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterfaceFactory;

/**
 * The narrow invalidate(int $quoteId) the materializer's rollback path needs (bolt 007).
 *
 * A rolled-back materialization has already registered the proposal in the byQuoteId map through
 * save(); the DB is rolled back but the map is not, so a same-request re-read would be handed a link the
 * database no longer has — a stale negotiated price surviving a rollback, exactly what ADR-005 prevents.
 * These tests prove invalidate() drops both the quote key and the byId entry the same instance was
 * parked under, observed as: the next lookup goes back to the resource.
 */
class ProposalRepositoryInvalidateTest extends TestCase
{
    /**
     * @var ProposalResource&MockObject
     */
    private ProposalResource $proposalResource;

    /**
     * The proposal row the stubbed resource "finds", or null when no row matches.
     *
     * @var array<string, mixed>|null
     */
    private ?array $rootRow = null;

    /**
     * How many root-row loads the repository issued.
     */
    private int $loads = 0;

    private ProposalRepository $repository;

    protected function setUp(): void
    {
        $this->proposalResource = $this->createMock(ProposalResource::class);
        $this->proposalResource->method('load')->willReturnCallback(
            function (AbstractModel $proposal, $value, $field = null): ProposalResource {
                $this->loads++;
                $field = $field ?? ProposalInterface::ENTITY_ID;
                $row = $this->rootRow;
                if ($row !== null && isset($row[$field]) && (int)$row[$field] === (int)$value) {
                    $proposal->setData($row);
                }

                return $this->proposalResource;
            }
        );

        $itemCollectionFactory = $this->createMock(ProposalItemCollectionFactory::class);
        $itemCollectionFactory->method('create')->willReturnCallback(
            function (): ProposalItemCollection {
                $collection = $this->createMock(ProposalItemCollection::class);
                $collection->method('addFieldToFilter')->willReturn($collection);
                $collection->method('setOrder')->willReturn($collection);
                $collection->method('getItems')->willReturn([]);

                return $collection;
            }
        );

        $proposalFactory = $this->createMock(ProposalFactory::class);
        $proposalFactory->method('create')->willReturnCallback(fn(): Proposal => $this->makeProposal());

        $this->repository = new ProposalRepository(
            $this->proposalResource,
            $proposalFactory,
            $this->createMock(ProposalItemResource::class),
            $this->createMock(ProposalCollectionFactory::class),
            $itemCollectionFactory,
            $this->createMock(CollectionProcessorInterface::class),
            $this->createMock(ProposalSearchResultsInterfaceFactory::class),
            $this->createMock(CartRepositoryInterface::class)
        );
    }

    /**
     * After invalidate(), the quote key is cold again: the next getByQuoteId() re-queries the resource
     * instead of being served the link the rollback undid.
     */
    public function testInvalidateDropsTheQuoteLinkageFromTheMap(): void
    {
        $this->rootRow = ['entity_id' => 3, 'materialized_quote_id' => 77];

        $first = $this->repository->getByQuoteId(77);
        self::assertNotNull($first);
        // A repeat lookup is cached — proving the map holds the linkage.
        $this->repository->getByQuoteId(77);
        self::assertSame(1, $this->loads, 'The linkage must be cached before invalidation.');

        $this->repository->invalidate(77);

        $this->repository->getByQuoteId(77);
        self::assertSame(2, $this->loads, 'After invalidate() the quote key must re-query the resource.');
    }

    /**
     * invalidate() also evicts the byId entry the same instance was registered under, so a get() by
     * entity id cannot serve the instance the rollback invalidated either.
     */
    public function testInvalidateAlsoEvictsTheByIdEntryOfTheLinkedProposal(): void
    {
        $this->rootRow = ['entity_id' => 3, 'materialized_quote_id' => 77];
        $this->repository->getByQuoteId(77);

        // get(3) is served from the byId map registered by the quote lookup: no extra load.
        $this->repository->get(3);
        self::assertSame(1, $this->loads, 'get() must be served from the identity map here.');

        $this->repository->invalidate(77);

        $this->repository->get(3);
        self::assertSame(2, $this->loads, 'After invalidate() get() by id must re-query too.');
    }

    /**
     * Invalidating a quote that was never cached is a harmless no-op — the rollback path must not care
     * whether save() had reached the map yet.
     */
    public function testInvalidatingAnUncachedQuoteIsANoOp(): void
    {
        $this->repository->invalidate(999);

        $this->addToAssertionCount(1);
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
}
