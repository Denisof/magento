<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Cron;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Vendor\SalesProposal\Cron\ExpireProposals;
use Vendor\SalesProposal\Model\Event\ProposalExpiredPayload;
use Vendor\SalesProposal\Test\Integration\Support\FailingStateMachine;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposal\Test\Integration\Support\ProposalIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\RecordingLogger;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The expiry sweep end to end: fixture rows in, expired rows out, events and audit lines on the way.
 *
 * ADR-009 splits one fact across two mechanisms — a predicate that decides and a cron that persists —
 * and the risk it accepts is that the two disagree. These tests are what makes that risk manageable:
 * they run the real cron class against real rows and assert exactly which of them moved, including the
 * ones that must NOT (a draft with a past expiry is not expirable; expiry is reachable from 'open'
 * alone).
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ExpireProposalsTest extends ProposalIntegrationTestCase
{
    /**
     * The index the candidate query must be served by — status first, then the expiry range.
     */
    private const EXPECTED_INDEX = 'SALES_PROPOSAL_STATUS_EXPIRES_AT';

    /**
     * Exactly the overdue open proposals are expired. Everything else is left alone.
     *
     * The negative cases carry the design: a draft whose expiry has passed is NOT expired (the matrix
     * reaches 'expired' from 'open' only), an activated one is not either (its price is already locked
     * into a cart), and a proposal with no expiry date never expires at all.
     */
    public function testSweepExpiresExactlyTheOverdueOpenProposals(): void
    {
        $openOverdue = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-1 hour'));
        $openBoundary = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-1 second'));
        $openFuture = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('+10 days'));
        $openNever = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, null);
        $draftOverdue = $this->createExpiryFixture(ProposalInterface::STATUS_DRAFT, $this->utc('-1 hour'));
        $activatedOverdue = $this->createExpiryFixture(
            ProposalInterface::STATUS_ACTIVATED,
            $this->utc('-1 hour')
        );

        $this->cron()->execute();

        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $this->rawStatus($openOverdue),
            'An open proposal whose expiry has passed must be expired by the sweep.'
        );
        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $this->rawStatus($openBoundary),
            'The boundary is inclusive: a proposal that expired a second ago is expired.'
        );
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawStatus($openFuture),
            'An offer that is still valid must be left alone.'
        );
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawStatus($openNever),
            'A proposal with no expiry date never expires.'
        );
        self::assertSame(
            ProposalInterface::STATUS_DRAFT,
            $this->rawStatus($draftOverdue),
            'Expiry applies to open proposals only: a draft is not swept, however overdue it looks.'
        );
        self::assertSame(
            ProposalInterface::STATUS_ACTIVATED,
            $this->rawStatus($activatedOverdue),
            'An activated proposal has already materialized into a cart; the sweep must not touch it.'
        );
    }

    /**
     * Each expired proposal announces itself exactly once — no double dispatch, no silent UPDATE.
     */
    public function testEachExpiredProposalDispatchesItsEventExactlyOnce(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalExpiredPayload::EVENT_NAME], $spy);

        $first = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-2 hours'));
        $second = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-1 hour'));
        $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('+10 days'));

        $this->cron()->execute();

        $expiredIds = $spy->getProposalIdsFor(ProposalExpiredPayload::EVENT_NAME);
        sort($expiredIds);

        self::assertSame([$first, $second], $expiredIds, 'Exactly the swept proposals announce themselves.');
        self::assertSame(
            2,
            $spy->countFor(ProposalExpiredPayload::EVENT_NAME),
            'salesproposal_expired must be dispatched once per expired proposal, never twice.'
        );

        $payload = $spy->getPayloadsFor(ProposalExpiredPayload::EVENT_NAME)[0];
        self::assertInstanceOf(ProposalExpiredPayload::class, $payload);
        self::assertSame('system', $payload->getActorType(), 'The sweep must name itself as a system actor.');
        self::assertSame('cron', $payload->getActorId());
        self::assertNotNull($payload->getExpiresAt());
    }

    /**
     * More candidates than the page size: the sweep re-queries and no row is skipped.
     *
     * This is the assertion that offset-paging would fail. Each transition removes its row from the
     * candidate set, so "page 2" of the original result would start past rows that had shuffled down
     * into page 1 — silently leaving half the backlog live. The cron re-queries the first page instead,
     * and this test is what proves it.
     */
    public function testSweepPagesThroughMoreCandidatesThanThePageSize(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalExpiredPayload::EVENT_NAME], $spy);

        $overdue = [];
        for ($i = 0; $i < 7; $i++) {
            $overdue[] = $this->createExpiryFixture(
                ProposalInterface::STATUS_OPEN,
                $this->utc(sprintf('-%d minutes', $i + 1))
            );
        }
        $survivor = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('+10 days'));

        $this->cron(2)->execute();

        foreach ($overdue as $proposalId) {
            self::assertSame(
                ProposalInterface::STATUS_EXPIRED,
                $this->rawStatus($proposalId),
                sprintf('Proposal %d was skipped: paging is losing rows.', $proposalId)
            );
        }
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($survivor));
        self::assertSame(
            7,
            $spy->countFor(ProposalExpiredPayload::EVENT_NAME),
            'Every swept proposal, on every page, must still get its own event.'
        );
    }

    /**
     * One bad row never aborts the sweep — and the bad row is reported, not swallowed.
     *
     * The failing proposal is the lowest id, so it is at the head of every candidate page: if a failure
     * aborted the pass, or if the loop gave up on a page it could not clear, nothing behind it would
     * ever expire. It stays open (its transition really did fail), everything behind it expires, and the
     * operational channel gets the failure with its cause chained.
     */
    public function testOneFailingRowDoesNotAbortTheSweepAndIsLogged(): void
    {
        $failing = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-3 hours'));
        $second = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-2 hours'));
        $third = $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-1 hour'));

        $logger = new RecordingLogger();
        $cron = $this->objectManager->create(ExpireProposals::class, [
            'stateMachine' => $this->objectManager->create(
                FailingStateMachine::class,
                ['failingProposalId' => $failing]
            ),
            'logger' => $logger,
            'pageSize' => 2,
        ]);

        $cron->execute();

        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawStatus($failing),
            'The row whose transition failed must not have moved.'
        );
        self::assertSame(
            ProposalInterface::STATUS_EXPIRED,
            $this->rawStatus($second),
            'A failure at the head of the page must not stop the rows behind it.'
        );
        self::assertSame(ProposalInterface::STATUS_EXPIRED, $this->rawStatus($third));

        $errors = $logger->getRecordsAtLevel('error');
        self::assertCount(
            1,
            $errors,
            'The failure is reported to the operational channel once per sweep — a row that cannot be '
            . 'transitioned stays in the candidate set, and re-logging it on every re-query would '
            . 'drown the log.'
        );

        $error = $errors[0];
        self::assertStringContainsString('could not be expired', $error['message']);
        self::assertSame($failing, (int)$error['context']['proposal_id']);
        self::assertInstanceOf(\Throwable::class, $error['context']['exception']);
        self::assertInstanceOf(
            \RuntimeException::class,
            $error['context']['exception']->getPrevious(),
            'The original cause must be chained, not swallowed.'
        );
    }

    /**
     * The candidate query the cron actually issues is served by SALES_PROPOSAL_STATUS_EXPIRES_AT.
     *
     * The SQL is not hand-written here: it is lifted from the connection profiler while the real cron
     * runs, so the plan being explained is the plan the cron really produces. Enough rows are inserted
     * first that the optimizer has a table worth choosing an index for — on a five-row table every plan
     * is equally cheap and the choice would tell us nothing.
     */
    public function testCandidateQueryIsServedByTheStatusExpiresAtIndex(): void
    {
        $this->seedTableForOptimizer();
        $this->createExpiryFixture(ProposalInterface::STATUS_OPEN, $this->utc('-1 hour'));

        $queries = $this->captureQueries(function (): void {
            $this->cron()->execute();
        });

        $candidateQuery = $this->findCandidateQuery($queries);
        self::assertNotNull(
            $candidateQuery,
            "The cron's candidate SELECT was not found among the queries it issued:\n"
            . implode("\n", array_map(static fn (array $q): string => '  - ' . $q['sql'], $queries))
        );

        $plan = $this->connection->fetchRow('EXPLAIN ' . $candidateQuery['sql'], $candidateQuery['bind']);
        self::assertIsArray($plan, 'EXPLAIN must return a plan row.');

        $describePlan = sprintf(
            "The sweep must be index-backed, not a scan. Query:\n  %s\nEXPLAIN says: "
            . 'type=%s, possible_keys=%s, key=%s, rows=%s, extra=%s.',
            $candidateQuery['sql'],
            (string)($plan['type'] ?? ''),
            (string)($plan['possible_keys'] ?? 'NULL'),
            (string)($plan['key'] ?? 'NULL'),
            (string)($plan['rows'] ?? ''),
            (string)($plan['Extra'] ?? '')
        );

        self::assertSame(self::EXPECTED_INDEX, (string)($plan['key'] ?? ''), $describePlan);
        self::assertSame(
            'range',
            (string)($plan['type'] ?? ''),
            'The equality on status must lead and the expiry range follow it — a range scan of the '
            . 'index, not a full walk of it. ' . $describePlan
        );
    }

    /**
     * Build the cron with a page size of the test's choosing.
     */
    private function cron(int $pageSize = 100): ExpireProposals
    {
        return $this->objectManager->create(ExpireProposals::class, ['pageSize' => $pageSize]);
    }

    /**
     * A proposal in the given status, expiring at the given UTC moment.
     *
     * @return int The proposal id.
     */
    private function createExpiryFixture(string $status, ?string $expiresAt): int
    {
        return (int)$this->createProposal([
            ProposalInterface::NAME => sprintf('%s expiring %s', $status, $expiresAt ?? 'never'),
            ProposalInterface::STATUS => $status,
            ProposalInterface::EXPIRES_AT => $expiresAt,
        ])->getEntityId();
    }

    /**
     * Put enough rows in the table for the optimizer's choice of plan to be a real choice.
     *
     * This matters more than it looks. On a few hundred rows MySQL picks a PRIMARY-key scan for this
     * query — not because the index is wrong, but because with `ORDER BY entity_id ... LIMIT n` and a
     * table that small, walking the primary key in sort order costs about the same as a range scan plus
     * a filesort, and the tie goes to avoiding the sort. Measured on this schema: at 421 rows the plan
     * is `key=PRIMARY`; from ~1,000 rows on it is `key=SALES_PROPOSAL_STATUS_EXPIRES_AT, type=range`,
     * and it stays that way at 50,000. So an EXPLAIN assertion on a toy table would not be testing the
     * index — it would be testing the optimizer's indifference. Two thousand rows buys a comfortable
     * margin over the threshold.
     *
     * Written straight to the table rather than through the repository: these rows exist only to give
     * the index something to be better than, they are never read back through the domain, and 2,000
     * aggregate saves would cost seconds of test time to prove nothing.
     */
    private function seedTableForOptimizer(): void
    {
        $rows = [];
        for ($i = 0; $i < 2000; $i++) {
            $rows[] = [
                'name' => 'optimizer seed ' . $i,
                'customer_id' => self::CUSTOMER_ID,
                'store_id' => 1,
                // 95% of the table is terminal, as a real store's would be: 'open' is the small slice
                // the index's leading column is there to isolate.
                'status' => $i % 20 === 0 ? ProposalInterface::STATUS_REVOKED : ProposalInterface::STATUS_ORDERED,
                'currency_code' => 'USD',
                'expires_at' => $this->utc(sprintf('-%d days', $i + 1)),
                'grand_total' => 10.0,
                'created_by_id' => 1,
                'created_by_type' => 'admin',
            ];
        }

        $this->connection->insertMultiple($this->resource->getTableName('sales_proposal'), $rows);
    }

    /**
     * Find the sweep's candidate SELECT among the queries it issued.
     *
     * @param array<int, array{sql: string, bind: array<int|string, mixed>}> $queries
     * @return array{sql: string, bind: array<int|string, mixed>}|null
     */
    private function findCandidateQuery(array $queries): ?array
    {
        foreach ($queries as $query) {
            $sql = $query['sql'];
            $isCandidateSelect = stripos($sql, 'sales_proposal') !== false
                && stripos($sql, 'expires_at') !== false
                && stripos($sql, 'COUNT(') === false
                && stripos($sql, 'SELECT') === 0;

            if ($isCandidateSelect) {
                return $query;
            }
        }

        return null;
    }

    /**
     * Run an operation with the connection profiler on and return the SQL it issued, with its binds.
     *
     * @return array<int, array{sql: string, bind: array<int|string, mixed>}>
     */
    private function captureQueries(callable $operation): array
    {
        $connection = $this->connection;
        self::assertInstanceOf(Mysql::class, $connection, 'Query capture requires the PDO MySQL adapter.');

        $profiler = $connection->getProfiler();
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
            $queries[] = ['sql' => $profile->getQuery(), 'bind' => $profile->getQueryParams() ?: []];
        }
        $profiler->clear();

        return $queries;
    }
}
