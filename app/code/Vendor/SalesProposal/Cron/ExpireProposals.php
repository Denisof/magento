<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Cron;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Persists the consequence of expiry: sweeps open proposals whose validity has run out.
 *
 * The predicate decides, the sweep persists (ADR-009). This class expresses the same rule in SQL that
 * ExpiryChecker expresses in PHP — status = open AND expires_at <= now(UTC), both inclusive, both UTC
 * — and it transitions each candidate through the StateMachine rather than mass-UPDATE-ing the status
 * column, so an expiry is a first-class transition with an event and an audit line, not a quiet data
 * change no observer ever hears about.
 */
class ExpireProposals
{
    /**
     * Name the sweep signs its audit lines with: "system:cron".
     */
    private const PROCESS_NAME = 'cron';

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param StateMachine $stateMachine
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param FilterBuilder $filterBuilder
     * @param SortOrderBuilder $sortOrderBuilder
     * @param DateTime $dateTime
     * @param LoggerInterface $logger Operational channel; the audit channel is the observer's job.
     * @param int $pageSize How many candidates one pass transitions before re-querying.
     * @param int $maxIterations Safety bound: a row that refuses to leave the candidate set cannot
     *                           spin this loop forever.
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private StateMachine $stateMachine,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private FilterBuilder $filterBuilder,
        private SortOrderBuilder $sortOrderBuilder,
        private DateTime $dateTime,
        private LoggerInterface $logger,
        private int $pageSize = 100,
        private int $maxIterations = 1000
    ) {
    }

    /**
     * Expire every proposal whose validity has run out, one bounded page at a time.
     *
     * The loop re-queries rather than offset-pages: each successful transition removes the row from
     * the candidate set, so page 2 of the original result would skip as many rows as page 1 fixed.
     * Re-querying always asks for the first page of what is still expired.
     */
    public function execute(): void
    {
        // Rows already tried in this run. Re-querying is what makes paging correct, but a row that
        // cannot be transitioned stays in the candidate set forever, and without this it would be
        // re-fetched and re-logged on every iteration: a hundred corrupt rows would write a hundred
        // thousand error lines in one tick and drown the operational log. Each row gets one attempt
        // per sweep, and the next sweep tries again.
        $attempted = [];

        for ($iteration = 0; $iteration < $this->maxIterations; $iteration++) {
            $candidates = $this->fetchCandidates();
            if ($candidates === []) {
                return;
            }

            $fresh = 0;
            foreach ($candidates as $proposal) {
                $proposalId = (int)$proposal->getEntityId();
                if (isset($attempted[$proposalId])) {
                    continue;
                }

                $attempted[$proposalId] = true;
                $fresh++;
                $this->expire($proposal);
            }

            // Nothing new in a whole page: every remaining candidate is one this run already failed
            // on, so re-querying can only produce the same rows again. Each has already been logged
            // with its own cause; this line tells the operator the sweep is leaving them behind.
            if ($fresh === 0) {
                $this->logger->warning(
                    'Sales proposal expiry sweep stopped: every remaining candidate failed in this run.',
                    ['attempted' => count($attempted), 'page_size' => $this->pageSize]
                );

                return;
            }

            // A short page means the candidate set is exhausted; nothing left to re-query for.
            if (count($candidates) < $this->pageSize) {
                return;
            }
        }

        // Reachable only if a full page of rows keeps failing to transition — the bad rows below have
        // already been logged individually, but the sweep giving up is itself worth an operator's eye.
        $this->logger->warning(
            'Sales proposal expiry sweep stopped at its iteration bound with candidates remaining.',
            ['max_iterations' => $this->maxIterations, 'page_size' => $this->pageSize]
        );
    }

    /**
     * Expire one proposal, and never let it take the sweep down with it.
     *
     * A row that cannot be transitioned — a corrupt status, a failing save, or the race-loser case
     * where a concurrent run already expired it (ADR-008: that raises InvalidTransitionException and
     * is not a reason to relax the matrix) — is logged with its cause and skipped. One bad row must
     * never abort the sweep, or a single unfixable proposal would keep every later one live forever.
     */
    private function expire(ProposalInterface $proposal): void
    {
        try {
            $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_EXPIRED,
                TransitionContext::system(self::PROCESS_NAME)
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'A sales proposal could not be expired by the sweep; continuing.',
                [
                    'proposal_id' => $proposal->getEntityId(),
                    'status' => $proposal->getStatus(),
                    'exception' => $e,
                ]
            );
        }
    }

    /**
     * Load the next page of proposals that are expired in fact but still stored as open.
     *
     * Each addFilters() call is its own filter group, so the two conditions AND together rather than
     * OR-ing inside one group. Backed by SALES_PROPOSAL_STATUS_EXPIRES_AT — the index bolt 002 ordered
     * status-first for exactly this predicate, and the sort below is chosen so that the same index also
     * serves the ORDER BY.
     *
     * @return ProposalInterface[]
     */
    private function fetchCandidates(): array
    {
        $statusFilter = $this->filterBuilder
            ->setField(ProposalInterface::STATUS)
            ->setConditionType('eq')
            ->setValue(ProposalInterface::STATUS_OPEN)
            ->create();

        $expiryFilter = $this->filterBuilder
            ->setField(ProposalInterface::EXPIRES_AT)
            ->setConditionType('lteq')
            ->setValue((string)$this->dateTime->gmtDate())
            ->create();

        // Sorted by expires_at, not entity_id, and that is a query-plan decision rather than a taste.
        // SALES_PROPOSAL_STATUS_EXPIRES_AT is (status, expires_at): ordering by expires_at lets the one
        // index serve the WHERE *and* the ORDER BY, so the sweep is a short range scan. Ordering by
        // entity_id instead leaves the sort unserved, and MySQL answers by walking the primary key
        // through every proposal ever written to find the handful that expired — which is what it was
        // observed doing. Oldest expiry first is also the more meaningful order for a sweep: the offers
        // that have been dead longest are dealt with first.
        $sortOrder = $this->sortOrderBuilder
            ->setField(ProposalInterface::EXPIRES_AT)
            ->setDirection(SortOrder::SORT_ASC)
            ->create();

        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilters([$statusFilter])
            ->addFilters([$expiryFilter])
            ->setSortOrders([$sortOrder])
            ->setPageSize($this->pageSize)
            ->setCurrentPage(1)
            ->create();

        return $this->proposalRepository->getList($searchCriteria)->getItems();
    }
}
