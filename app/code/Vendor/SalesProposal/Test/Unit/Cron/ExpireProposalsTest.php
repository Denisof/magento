<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Cron;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Cron\ExpireProposals;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Two properties make the sweep trustworthy, and both are here.
 *
 * One bad row must never abort it: a single corrupt proposal that keeps throwing would otherwise keep
 * every later proposal live — an expired negotiated price still purchasable because of someone else's
 * bad data.
 *
 * And it re-queries rather than offset-pages: every successful transition removes a row from the
 * candidate set, so asking for "page 2" of the original result would skip exactly as many rows as page
 * 1 just fixed. The sweep always asks for page 1 of what is *still* expired.
 */
class ExpireProposalsTest extends TestCase
{
    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var StateMachine&MockObject
     */
    private StateMachine $stateMachine;

    /**
     * @var SearchCriteriaBuilder&MockObject
     */
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->stateMachine = $this->createMock(StateMachine::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * The whole point: three candidates, the middle one throws, and the other two are still expired.
     * The failure is reported to the operational logger with its cause chained, and the sweep carries on.
     */
    public function testOneFailingRowDoesNotAbortTheSweep(): void
    {
        $first = $this->proposal(1);
        $bad = $this->proposal(2);
        $third = $this->proposal(3);

        $this->givenCandidatePages([[$first, $bad, $third]]);

        $transitioned = [];
        $this->stateMachine->expects($this->exactly(3))
            ->method('transition')
            ->willReturnCallback(
                function (
                    ProposalInterface $proposal,
                    string $target,
                    TransitionContext $context
                ) use (
                    $bad,
                    &$transitioned
                ): ProposalInterface {
                    $this->assertSame(ProposalInterface::STATUS_EXPIRED, $target);
                    $this->assertSame(TransitionContext::ACTOR_SYSTEM, $context->getActorType());
                    $this->assertSame('cron', $context->getActorId());

                    if ($proposal === $bad) {
                        throw new InvalidTransitionException(
                            __('A sales proposal cannot move from "expired" to "expired".')
                        );
                    }

                    $transitioned[] = $proposal->getEntityId();

                    return $proposal;
                }
            );

        $reported = [];
        $this->logger->expects($this->once())
            ->method('error')
            ->willReturnCallback(function (string $message, array $context) use (&$reported): void {
                $reported = $context;
            });

        $this->cron()->execute();

        $this->assertSame([1, 3], $transitioned, 'The rows either side of the bad one must still expire.');
        $this->assertSame(2, $reported['proposal_id']);
        $this->assertInstanceOf(InvalidTransitionException::class, $reported['exception']);
    }

    /**
     * A full page means there may be more: the sweep re-queries — always page 1, never an offset —
     * because the rows it just expired have left the candidate set.
     */
    public function testAFullPageIsFollowedByAReQueryOfPageOne(): void
    {
        $this->givenCandidatePages([
            [$this->proposal(1), $this->proposal(2)],
            [$this->proposal(3)],
        ]);

        // Page 1 both times: an offset-paging sweep would ask for page 2 here and skip live rows.
        $this->searchCriteriaBuilder->expects($this->exactly(2))
            ->method('setCurrentPage')
            ->with(1)
            ->willReturnSelf();

        $this->stateMachine->expects($this->exactly(3))->method('transition');

        $this->cron(2)->execute();
    }

    /**
     * A short page means the candidate set is exhausted; there is nothing to re-query for.
     */
    public function testAShortPageEndsTheSweepWithoutAnotherQuery(): void
    {
        $this->givenCandidatePages([[$this->proposal(1)]]);

        $this->proposalRepository->expects($this->once())->method('getList');
        $this->stateMachine->expects($this->once())->method('transition');

        $this->cron(2)->execute();
    }

    /**
     * Nothing expired, nothing swept, nothing logged.
     */
    public function testAnEmptyCandidateSetIsANoOp(): void
    {
        $this->givenCandidatePages([[]]);

        $this->stateMachine->expects($this->never())->method('transition');
        $this->logger->expects($this->never())->method('error');
        $this->logger->expects($this->never())->method('warning');

        $this->cron()->execute();
    }

    /**
     * A row that refuses to leave the candidate set gets exactly one attempt per sweep — not one per
     * iteration.
     *
     * Re-querying is what makes the paging correct, but a corrupt row stays in the candidate set
     * forever, so it comes back on every re-query. Without the attempted-set, a full page of unfixable
     * rows would be retried until the iteration bound and log an error every single time: a hundred bad
     * rows would write a hundred thousand error lines in one tick and drown the operational log for
     * everything else. So each row is tried once, and when a whole page turns out to be rows this run
     * has already failed on, the sweep stops re-querying and leaves them for the next tick.
     */
    public function testAStuckRowIsTriedOncePerSweepRatherThanOncePerIteration(): void
    {
        $stuck = [$this->proposal(1), $this->proposal(2)];
        $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn($stuck);
        $this->proposalRepository->method('getList')->willReturn($searchResults);
        $this->searchCriteriaBuilder->method('setCurrentPage')->willReturnSelf();

        $this->stateMachine->method('transition')
            ->willThrowException(new InvalidTransitionException(__('Corrupt row.')));

        // Two rows, two failures — one error each, not one per iteration. The second query returns the
        // same two rows, finds nothing new, and the sweep stops with a single warning saying it is
        // leaving them behind, rather than grinding through its iteration bound re-logging them.
        $this->proposalRepository->expects($this->exactly(2))->method('getList');
        $this->logger->expects($this->exactly(2))->method('error');
        $this->logger->expects($this->once())->method('warning');

        $this->cron(2, 3)->execute();
    }

    /**
     * Stub getList() to answer with the given pages in order, one page per call.
     *
     * @param array<int, ProposalInterface[]> $pages
     */
    private function givenCandidatePages(array $pages): void
    {
        $results = [];
        foreach ($pages as $page) {
            $searchResults = $this->createMock(ProposalSearchResultsInterface::class);
            $searchResults->method('getItems')->willReturn($page);
            $results[] = $searchResults;
        }

        $this->proposalRepository->method('getList')
            ->willReturnOnConsecutiveCalls(...$results);
    }

    /**
     * @return ProposalInterface&MockObject
     */
    private function proposal(int $entityId): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn($entityId);
        $proposal->method('getStatus')->willReturn(ProposalInterface::STATUS_OPEN);

        return $proposal;
    }

    /**
     * The sweep, wired to fluent builder mocks: the criteria they build is the repository's business,
     * asserted in the repository's own tests. What matters here is which page is asked for, and how many
     * times.
     */
    private function cron(int $pageSize = 100, int $maxIterations = 1000): ExpireProposals
    {
        $filterBuilder = $this->createMock(FilterBuilder::class);
        $filterBuilder->method('setField')->willReturnSelf();
        $filterBuilder->method('setConditionType')->willReturnSelf();
        $filterBuilder->method('setValue')->willReturnSelf();
        $filterBuilder->method('create')->willReturn($this->createMock(Filter::class));

        $sortOrderBuilder = $this->createMock(SortOrderBuilder::class);
        $sortOrderBuilder->method('setField')->willReturnSelf();
        $sortOrderBuilder->method('setDirection')->willReturnSelf();
        $sortOrderBuilder->method('create')->willReturn($this->createMock(SortOrder::class));

        $this->searchCriteriaBuilder->method('addFilters')->willReturnSelf();
        $this->searchCriteriaBuilder->method('setSortOrders')->willReturnSelf();
        $this->searchCriteriaBuilder->method('setPageSize')->willReturnSelf();
        $this->searchCriteriaBuilder->method('setCurrentPage')->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')
            ->willReturn($this->createMock(SearchCriteriaInterface::class));

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-07-12 12:00:00');

        return new ExpireProposals(
            $this->proposalRepository,
            $this->stateMachine,
            $this->searchCriteriaBuilder,
            $filterBuilder,
            $sortOrderBuilder,
            $dateTime,
            $this->logger,
            $pageSize,
            $maxIterations
        );
    }
}
