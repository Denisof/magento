<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Observer;

use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Test\Integration\Support\ProposalIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The audit trail through its real wiring: di.xml virtualType, Monolog channel, handler, formatter, file.
 *
 * Everything a unit test can prove about the record's shape is already proven in Test/Unit. What it
 * cannot prove — and what FR-15 actually asks for — is that the wiring emits the record as one
 * standalone JSON line, in a file of its own, that nothing else writes to, and that no proposal a
 * customer can name can forge a line in it. That needs the real Monolog stack and a real file, which is
 * what these tests use.
 *
 * The file is snapshotted in setUp and restored in tearDown (see the parent), so these tests are
 * repeatable and never leave lines behind in a developer's audit log.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class AuditTrailObserverTest extends ProposalIntegrationTestCase
{
    /**
     * FR-15's compliance artifact, exactly: no more fields, and no fewer.
     */
    private const REQUIRED_FIELDS = ['who', 'what', 'when', 'ip', 'result'];

    private ?StateMachine $stateMachine = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->stateMachine = $this->objectManager->get(StateMachine::class);
    }

    /**
     * A transition appends exactly one line to the audit file, and that line is a standalone JSON
     * object with exactly the five required fields.
     */
    public function testTransitionAppendsOneParseableJsonLineWithTheFiveRequiredFields(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::customer(42)
        );

        $lines = $this->auditLinesAppendedByThisTest();
        self::assertCount(1, $lines, 'One action, one audit line — no batching, no duplicates.');

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record, 'The line must be standalone-parseable JSON.');
        self::assertSame(
            self::REQUIRED_FIELDS,
            array_keys($record),
            'The audit record carries exactly who/what/when/ip/result.'
        );

        self::assertSame('customer:42', $record['who']);
        self::assertSame(ProposalOpenedPayload::EVENT_NAME, $record['what']['event']);
        self::assertSame($proposalId, $record['what']['proposal_id']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            $record['when'],
            'when must be ISO 8601 UTC.'
        );
        self::assertSame(
            AuditRecordBuilder::IP_CLI,
            $record['ip'],
            'There is no client behind a CLI action, and the record says so in as many words.'
        );
        self::assertSame(AuditRecordBuilder::RESULT_SUCCESS, $record['result']);
    }

    /**
     * An unattended sweep still produces a record that names its actor: who = system:cron, ip = cli.
     */
    public function testSystemActorIsNamedInTheAuditLine(): void
    {
        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
            ProposalInterface::EXPIRES_AT => $this->utc('-1 hour'),
        ]);

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_EXPIRED,
            TransitionContext::system('cron')
        );

        $lines = $this->auditLinesAppendedByThisTest();
        self::assertCount(1, $lines);

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('system:cron', $record['who'], 'There is no anonymous transition.');
        self::assertSame(AuditRecordBuilder::IP_CLI, $record['ip']);
        self::assertArrayHasKey('expires_at', $record['what']);
    }

    /**
     * LOG SEPARATION: the operational channel and the audit channel are different files.
     *
     * An acceptance criterion of story 008, and separate by construction rather than by convention: the
     * audit logger is its own Monolog channel with its own handler. Something written to the ordinary
     * LoggerInterface in the same request must not turn up in the compliance history — a reader of the
     * audit file must never have to grep operational noise out of it.
     */
    public function testOperationalLogEntriesNeverReachTheAuditFile(): void
    {
        $marker = 'operational-noise-' . uniqid('', false);

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);

        /** @var LoggerInterface $operationalLogger */
        $operationalLogger = $this->objectManager->get(LoggerInterface::class);
        $operationalLogger->error($marker, ['channel' => 'operational']);

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::admin(7)
        );

        $operationalLogger->info($marker . '-after', ['channel' => 'operational']);

        $lines = $this->auditLinesAppendedByThisTest();

        self::assertCount(1, $lines, 'The audit file gained the audit line, and nothing else.');
        self::assertStringNotContainsString(
            $marker,
            implode("\n", $lines),
            'An operational log entry must never appear in the audit file.'
        );

        // And every line in the file is an audit record: the channel carries one kind of line only.
        foreach ($lines as $line) {
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(self::REQUIRED_FIELDS, array_keys($record));
        }
    }

    /**
     * LOG INJECTION: user-supplied text cannot forge a second audit record.
     *
     * Two vectors, both real:
     *
     * - the proposal's name, which a customer or an admin can set to anything, including a newline and
     *   a plausible-looking JSON object. It never reaches the audit record at all — 'what' carries the
     *   event, the proposal id and the event's own context, and nothing a user typed — so the forged
     *   fragment has nowhere to appear;
     * - the actor identifier, which for an integration actor IS a caller-supplied string and DOES reach
     *   the line, inside 'who'. That is the vector that matters, and json_encode's escaping is what
     *   closes it: the newline becomes \n, the record stays on one physical line, and the forged object
     *   is a substring of a string value rather than a record of its own.
     */
    public function testANewlineInUserInputCannotForgeASecondAuditLine(): void
    {
        $forgery = "Evil\n{\"who\":\"forged\",\"what\":{\"event\":\"salesproposal_ordered\",\"proposal_id\":1},"
            . "\"when\":\"2026-07-12T00:00:00+00:00\",\"ip\":\"cli\",\"result\":\"success\"}";

        $proposal = $this->createProposal([
            ProposalInterface::NAME => $forgery,
            ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT,
        ]);

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::integration($forgery)
        );

        $lines = $this->auditLinesAppendedByThisTest();

        self::assertCount(
            1,
            $lines,
            'A newline in user input must not become a second physical line in the audit file.'
        );

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(self::REQUIRED_FIELDS, array_keys($record));
        self::assertSame(
            'integration:' . $forgery,
            $record['who'],
            'The hostile string survives as data inside the record — escaped, not executed.'
        );
        self::assertNotSame('forged', $record['who'], 'The forged record must not exist.');
        self::assertSame(
            ProposalOpenedPayload::EVENT_NAME,
            $record['what']['event'],
            'The real event, not the one the forgery claimed.'
        );
        self::assertStringNotContainsString(
            "\n",
            $lines[0],
            'json_encode must have escaped the newline; the one-line-per-record invariant holds.'
        );
    }

    /**
     * FAIL-SOFT (ADR-007): an unwritable audit file does not roll back a business transition.
     *
     * The deliberate trade-off. A customer must not be blocked from activating a proposal they
     * legitimately own because the log partition is full — the log failure is an infrastructure problem
     * operations can see and fix, and it is reported to the operational channel. (For a regulated
     * financial ledger the answer inverts, and ADR-007 says so; that inversion is one `throw`.)
     */
    public function testAnUnwritableAuditFileDoesNotBreakTheTransition(): void
    {
        $this->makeAuditLogUnwritable();

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        $activated = $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ACTIVATED,
            TransitionContext::customer(42)
        );

        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $activated->getStatus());
        self::assertSame(
            ProposalInterface::STATUS_ACTIVATED,
            $this->rawStatus($proposalId),
            'The transition must have committed even though its audit line could not be written.'
        );
        self::assertSame(
            [],
            $this->auditLinesAppendedByThisTest(),
            'Precondition of the test itself: the audit line really could not be written.'
        );
        self::assertStringContainsString(
            'Sales proposal audit line could not be written.',
            $this->exceptionLogAppendedByThisTest(),
            'A swallowed audit failure must still be reported to the operational channel — a silent '
            . 'audit outage is the one thing worse than a noisy one.'
        );
    }

    /**
     * Make the audit file impossible to write to, the way a full or misconfigured log partition would.
     *
     * The handler's stream is closed first: Monolog keeps its file handle open between writes, and an
     * already-open descriptor would happily keep writing to a file whose permissions had just changed.
     */
    private function makeAuditLogUnwritable(): void
    {
        if (!file_exists(self::AUDIT_LOG_PATH)) {
            touch(self::AUDIT_LOG_PATH);
        }

        $this->closeAuditLogStream();
        chmod(self::AUDIT_LOG_PATH, 0444);
        clearstatcache(true, self::AUDIT_LOG_PATH);

        if (is_writable(self::AUDIT_LOG_PATH)) {
            self::markTestSkipped(
                'The audit log is still writable after chmod 0444 — the test process is running as a '
                . 'user that permissions do not constrain (root). Fail-soft is covered by the unit test '
                . 'for the observer in that environment.'
            );
        }
    }
}
