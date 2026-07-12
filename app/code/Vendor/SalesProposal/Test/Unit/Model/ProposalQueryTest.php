<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\ObjectFactory;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Expiry\EffectiveStatusProjector;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\OwnershipValidator;
use Vendor\SalesProposal\Model\ProposalQuery;
use Vendor\SalesProposalApi\Api\Data\ProposalExtension;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The customer plane's two failure modes, both tested from the inside.
 *
 * getMine: does the access decision actually get made, or is the proposal simply returned? A test that
 * only checks the happy path would pass against a getMine() that never asks anybody anything.
 *
 * listMine: this is the injection test, and it asserts the CRITERIA HANDED TO getList(), not the rows
 * that came back. Asserting the rows would pass against a broken implementation whose leak the mocked
 * repository happens not to reproduce — the leak lives in the criteria, so that is where the assertion
 * has to be. Magento ORs filters within a group and ANDs between groups, so a caller-supplied
 * customer_id sitting in a group beside our own would OR with it and return another customer's
 * proposals.
 */
class ProposalQueryTest extends TestCase
{
    private const NOW = '2026-07-12 12:00:00';
    private const OWNER_ID = 7;
    private const FOREIGN_ID = 42;
    private const PROPOSAL_ID = 5;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * The criteria the repository was actually asked to run — the subject of the injection test.
     */
    private ?SearchCriteriaInterface $criteriaPassedToGetList = null;

    private SearchCriteriaBuilder $searchCriteriaBuilder;

    private FilterBuilder $filterBuilder;

    private FilterGroupBuilder $filterGroupBuilder;

    private EffectiveStatusProjector $projector;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        // Real builders on a stubbed factory: the criteria under assertion must be a real
        // SearchCriteria with real FilterGroups, or the test proves nothing about grouping.
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturnCallback(
            static fn (string $type, array $arguments = []): object => new $type($arguments['data'] ?? [])
        );
        $objectFactory = new ObjectFactory($objectManager);

        $this->filterBuilder = new FilterBuilder($objectFactory);
        $this->filterGroupBuilder = new FilterGroupBuilder($objectFactory, $this->filterBuilder);
        $this->searchCriteriaBuilder = new SearchCriteriaBuilder(
            $objectFactory,
            $this->filterGroupBuilder,
            $this->filterBuilder
        );

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);
        $extensionFactory = $this->createMock(ProposalExtensionFactory::class);
        $extensionFactory->method('create')->willReturnCallback(
            static fn (): ProposalExtension => new ProposalExtension()
        );
        $this->projector = new EffectiveStatusProjector(new ExpiryChecker($dateTime), $extensionFactory);

        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
    }

    /**
     * THE INJECTION TEST.
     *
     * The caller sends a criteria that names another customer twice — once beside a legitimate filter
     * in a shared group (the OR-leak shape), once in a group of its own. Neither reaches the
     * repository: the surviving criteria carries exactly one customer_id filter, it is the caller's
     * own, and it stands alone in its own group so that it can only AND.
     */
    public function testListMineStripsACallerSuppliedCustomerIdAndForcesItsOwn(): void
    {
        $hostileCriteria = $this->searchCriteriaBuilder
            ->setFilterGroups([
                // Group 0: the dangerous shape — a foreign customer_id OR'd with a filter the caller
                // is entitled to send.
                $this->group([
                    $this->filter(ProposalInterface::CUSTOMER_ID, self::FOREIGN_ID),
                    $this->filter(ProposalInterface::STATUS, ProposalInterface::STATUS_OPEN),
                ]),
                // Group 1: a foreign customer_id all by itself.
                $this->group([$this->filter(ProposalInterface::CUSTOMER_ID, 99)]),
            ])
            ->create();

        $this->givenTheRepositoryReturns([]);

        $this->query()->listMine(self::OWNER_ID, $hostileCriteria);

        $criteria = $this->criteriaPassedToGetList;
        self::assertInstanceOf(SearchCriteriaInterface::class, $criteria);
        $this->assertNotSame(
            $hostileCriteria,
            $criteria,
            'The owner filter must be applied to a criteria object the caller cannot influence.'
        );

        $customerIdFilters = $this->filtersNaming(ProposalInterface::CUSTOMER_ID, $criteria);
        $this->assertCount(
            1,
            $customerIdFilters,
            'Exactly one customer_id filter may survive, and it must be the one we forced in.'
        );
        $this->assertSame((string)self::OWNER_ID, (string)$customerIdFilters[0]->getValue());
        $this->assertSame('eq', $customerIdFilters[0]->getConditionType());

        $this->assertSame(
            [ProposalInterface::CUSTOMER_ID],
            $this->fieldsOfTheGroupCarrying(ProposalInterface::CUSTOMER_ID, $criteria),
            'The owner filter must stand alone in its own group: Magento ORs within a group.'
        );
    }

    /**
     * The caller keeps everything they are entitled to. Only the ownership dimension is taken away —
     * their other filters, their sorting and their paging survive intact, so scoping is not an excuse
     * to quietly break the API.
     */
    public function testListMinePreservesEveryLegitimatePartOfTheCriteria(): void
    {
        $sortOrder = new SortOrder(['field' => ProposalInterface::CREATED_AT, 'direction' => SortOrder::SORT_DESC]);
        $callerCriteria = $this->searchCriteriaBuilder
            ->setFilterGroups([$this->group([$this->filter(ProposalInterface::STATUS, 'open')])])
            ->setSortOrders([$sortOrder])
            ->setPageSize(20)
            ->setCurrentPage(3)
            ->create();

        $this->givenTheRepositoryReturns([]);

        $this->query()->listMine(self::OWNER_ID, $callerCriteria);

        $criteria = $this->criteriaPassedToGetList;
        self::assertInstanceOf(SearchCriteriaInterface::class, $criteria);
        $this->assertSame(20, $criteria->getPageSize());
        $this->assertSame(3, $criteria->getCurrentPage());
        $this->assertSame([$sortOrder], $criteria->getSortOrders());
        $this->assertCount(1, $this->filtersNaming(ProposalInterface::STATUS, $criteria));
    }

    /**
     * The sales plane scopes the same way. The path parameter is authoritative: a representative asking
     * for customer 7's proposals gets customer 7's proposals, whatever the criteria tries to say.
     */
    public function testListForCustomerAlsoForcesTheCustomerFromThePath(): void
    {
        $criteria = $this->searchCriteriaBuilder
            ->setFilterGroups([$this->group([$this->filter(ProposalInterface::CUSTOMER_ID, self::FOREIGN_ID)])])
            ->create();

        $this->givenTheRepositoryReturns([]);

        $this->query()->listForCustomer(self::OWNER_ID, $criteria);

        $customerIdFilters = $this->filtersNaming(ProposalInterface::CUSTOMER_ID, $this->criteriaPassedToGetList);
        $this->assertCount(1, $customerIdFilters);
        $this->assertSame((string)self::OWNER_ID, (string)$customerIdFilters[0]->getValue());
    }

    /**
     * The derived expiry reaches a listing too: a customer must not see "Open" on an offer that is
     * already gone (FR-10). And, as everywhere, the stored status is left alone.
     */
    public function testListMineProjectsTheDerivedExpiryOntoEveryRow(): void
    {
        $overdue = $this->proposalMock(ProposalInterface::STATUS_OPEN, '2026-07-12 11:00:00');
        $this->givenTheRepositoryReturns([$overdue]);

        $results = $this->query()->listMine(self::OWNER_ID, $this->searchCriteriaBuilder->create());

        $this->assertTrue($results->getItems()[0]->getExtensionAttributes()->getIsExpired());
        $this->assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $results->getItems()[0]->getExtensionAttributes()->getEffectiveStatus()
        );
    }

    /**
     * getMine asks the one class that is allowed to answer "is this yours". It does not compare
     * customer ids itself — nothing in this module does, outside OwnershipValidator.
     */
    public function testGetMineDelegatesTheAccessDecisionToTheOwnershipValidator(): void
    {
        $proposal = $this->proposalMock(ProposalInterface::STATUS_OPEN, null);
        $this->proposalRepository->method('get')->with(self::PROPOSAL_ID)->willReturn($proposal);

        $ownershipValidator = $this->createMock(OwnershipValidator::class);
        $ownershipValidator->expects($this->once())
            ->method('assertOwnedBy')
            ->with($proposal, self::OWNER_ID);

        $this->query($ownershipValidator)->getMine(self::OWNER_ID, self::PROPOSAL_ID);
    }

    /**
     * And the delegation has teeth: with the real validator, a proposal belonging to somebody else
     * never becomes a return value. The customer id on the proposal is the foreign one; the caller is
     * the owner id; nothing comes back.
     */
    public function testGetMineNeverReturnsAForeignProposal(): void
    {
        $foreign = $this->proposalMock(ProposalInterface::STATUS_OPEN, null, self::FOREIGN_ID);
        $this->proposalRepository->method('get')->with(self::PROPOSAL_ID)->willReturn($foreign);

        $this->expectException(NoSuchEntityException::class);

        $this->query()->getMine(self::OWNER_ID, self::PROPOSAL_ID);
    }

    /**
     * The proposal the owner is entitled to comes back with its derived expiry projected.
     */
    public function testGetMineProjectsTheDerivedExpiryForTheOwner(): void
    {
        $overdue = $this->proposalMock(ProposalInterface::STATUS_OPEN, '2026-07-12 11:00:00');
        $this->proposalRepository->method('get')->with(self::PROPOSAL_ID)->willReturn($overdue);

        $proposal = $this->query()->getMine(self::OWNER_ID, self::PROPOSAL_ID);

        $this->assertTrue($proposal->getExtensionAttributes()->getIsExpired());
        $this->assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $proposal->getExtensionAttributes()->getEffectiveStatus()
        );
        $this->assertSame(ProposalInterface::STATUS_OPEN, $proposal->getStatus());
    }

    /**
     * The subject under test, with the real access decision unless a spy is supplied.
     */
    private function query(?OwnershipValidator $ownershipValidator = null): ProposalQuery
    {
        return new ProposalQuery(
            $this->proposalRepository,
            $ownershipValidator ?? new OwnershipValidator(),
            $this->projector,
            $this->searchCriteriaBuilder,
            $this->filterBuilder,
            $this->filterGroupBuilder
        );
    }

    /**
     * Stub getList(), capturing the criteria it was handed.
     *
     * @param ProposalInterface[] $proposals
     */
    private function givenTheRepositoryReturns(array $proposals): void
    {
        $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
        $items = $proposals;
        $searchResults->method('setItems')->willReturnCallback(
            function (array $newItems) use ($searchResults, &$items): ProposalSearchResultsInterface {
                $items = $newItems;

                return $searchResults;
            }
        );
        $searchResults->method('getItems')->willReturnCallback(
            static fn (): array => $items
        );

        $this->proposalRepository->method('getList')->willReturnCallback(
            function (SearchCriteriaInterface $criteria) use ($searchResults): ProposalSearchResultsInterface {
                $this->criteriaPassedToGetList = $criteria;

                return $searchResults;
            }
        );
    }

    /**
     * Every filter naming the given field, across every group of the criteria.
     *
     * @return Filter[]
     */
    private function filtersNaming(string $field, ?SearchCriteriaInterface $criteria): array
    {
        $found = [];
        foreach ($criteria?->getFilterGroups() ?? [] as $group) {
            foreach ($group->getFilters() ?? [] as $filter) {
                if ($filter->getField() === $field) {
                    $found[] = $filter;
                }
            }
        }

        return $found;
    }

    /**
     * The fields of the filter group that carries the given field — how we prove it stands alone.
     *
     * @return string[]
     */
    private function fieldsOfTheGroupCarrying(string $field, ?SearchCriteriaInterface $criteria): array
    {
        foreach ($criteria?->getFilterGroups() ?? [] as $group) {
            $fields = array_map(
                static fn (Filter $filter): string => $filter->getField(),
                $group->getFilters() ?? []
            );
            if (in_array($field, $fields, true)) {
                return $fields;
            }
        }

        return [];
    }

    /**
     * @param Filter[] $filters
     */
    private function group(array $filters): FilterGroup
    {
        return $this->filterGroupBuilder->setFilters($filters)->create();
    }

    /**
     * @param string|int $value
     */
    private function filter(string $field, string|int $value): Filter
    {
        return $this->filterBuilder->setField($field)->setValue($value)->setConditionType('eq')->create();
    }

    /**
     * @return ProposalInterface&MockObject
     */
    private function proposalMock(
        string $status,
        ?string $expiresAt,
        int $customerId = self::OWNER_ID
    ): ProposalInterface {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getCustomerId')->willReturn($customerId);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getExpiresAt')->willReturn($expiresAt);

        $extensionAttributes = new ProposalExtension();
        $proposal->method('getExtensionAttributes')->willReturn($extensionAttributes);
        $proposal->method('setExtensionAttributes')->willReturn($proposal);

        return $proposal;
    }
}
