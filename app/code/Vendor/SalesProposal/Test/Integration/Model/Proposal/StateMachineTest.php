<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\Proposal;

use Vendor\SalesProposal\Model\Event\ProposalActivatedPayload;
use Vendor\SalesProposal\Model\Event\ProposalExpiredPayload;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Event\ProposalRevokedPayload;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Test\Integration\Support\DatabaseReloadSpyObserver;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposal\Test\Integration\Support\ProposalIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The state machine against a real database and Magento's real event manager.
 *
 * The unit suite already proves the 6x6 matrix against a mocked repository. What only a real stack can
 * prove, and what this file is for:
 *
 * - a legal transition reaches the *column*, not just the object (reloaded through a cold repository
 *   and read straight from the table);
 * - the event is dispatched exactly once, through Magento's real Manager/Invoker/ObserverFactory
 *   chain, with the typed payload intact;
 * - **ADR-007's ordering**: an observer that re-reads the proposal from the database during the event
 *   sees the new status. A mocked event manager cannot tell the difference between dispatch-before-save
 *   and dispatch-after-save; the database can, and that is the single most important assertion here;
 * - an illegal transition leaves the row exactly as it was, and announces nothing.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class StateMachineTest extends ProposalIntegrationTestCase
{
    /**
     * Every event the domain can emit for a lifecycle move, so a spy can prove that only one fired.
     */
    private const LIFECYCLE_EVENTS = [
        ProposalOpenedPayload::EVENT_NAME,
        ProposalActivatedPayload::EVENT_NAME,
        ProposalOrderedPayload::EVENT_NAME,
        ProposalRevokedPayload::EVENT_NAME,
        ProposalExpiredPayload::EVENT_NAME,
    ];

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
     * A legal transition reaches the database — not merely the object that claims to have been saved.
     */
    public function testLegalTransitionPersistsTheNewStatusToTheDatabase(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        $returned = $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::admin(7)
        );

        self::assertSame(ProposalInterface::STATUS_OPEN, $returned->getStatus());
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->rawStatus($proposalId),
            'The status column itself must hold the new status.'
        );
        self::assertSame(
            ProposalInterface::STATUS_OPEN,
            $this->reload($proposalId)->getStatus(),
            'A repository with a cold identity map must load the new status from the database.'
        );
    }

    /**
     * Two moves in one request both land: the matrix is evaluated against the current status, not the
     * status the instance had when it was loaded.
     */
    public function testSequentialTransitionsOnTheSameInstanceBothPersist(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        $opened = $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::admin(7)
        );
        $this->stateMachine->transition(
            $opened,
            ProposalInterface::STATUS_REVOKED,
            TransitionContext::admin(7)
        );

        self::assertSame(ProposalInterface::STATUS_REVOKED, $this->rawStatus($proposalId));
    }

    /**
     * The transition dispatches its event exactly once, to a real observer, with the typed payload.
     *
     * The spy is subscribed to all five lifecycle events, so "exactly once" is asserted against the
     * whole family: one dispatch in total, and it is the right one.
     */
    public function testTransitionDispatchesItsEventExactlyOnceWithTheTypedPayload(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::LIFECYCLE_EVENTS, $spy);

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_OPEN,
            TransitionContext::customer(42)
        );

        self::assertSame(
            [ProposalOpenedPayload::EVENT_NAME],
            $spy->getEventNames(),
            'One transition must announce itself once, and announce nothing else.'
        );

        $payload = $spy->getPayloadsFor(ProposalOpenedPayload::EVENT_NAME)[0];
        self::assertInstanceOf(
            ProposalOpenedPayload::class,
            $payload,
            'Observers must receive a typed payload object, not a data bag.'
        );
        self::assertSame($proposalId, $payload->getProposalId());
        self::assertSame(TransitionContext::ACTOR_CUSTOMER, $payload->getActorType());
        self::assertSame(42, $payload->getActorId());
        self::assertSame(ProposalOpenedPayload::EVENT_NAME, $payload->getEventName());
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            $payload->getOccurredAt(),
            'occurred_at must be ISO 8601 UTC.'
        );
    }

    /**
     * ADR-007, and the assertion this whole file exists for: the event is dispatched AFTER the commit.
     *
     * An observer that reloads the proposal from the database while handling salesproposal_activated
     * must find it activated. If the state machine dispatched before persisting — the ordering ADR-007
     * rejects — this observer would read 'open' from the column, and would have been told a lie about a
     * state change that had not happened yet (and might still fail to happen).
     *
     * Both readings are real database reads: one straight from the table, one through a repository whose
     * identity map is empty, so neither can be an echo of the in-memory object the machine is holding.
     */
    public function testObserverReloadingFromTheDatabaseSeesTheNewStatusProvingDispatchIsAfterCommit(): void
    {
        $reloadSpy = new DatabaseReloadSpyObserver(
            $this->resource,
            $this->objectManager->create(ProposalRepositoryInterface::class)
        );
        $this->registerObserver([ProposalActivatedPayload::EVENT_NAME], $reloadSpy);

        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
            ProposalInterface::MATERIALIZED_QUOTE_ID => 6100,
        ]);
        $proposalId = (int)$proposal->getEntityId();

        self::assertNull($this->rawColumn($proposalId, 'activated_at'), 'Precondition: not yet activated.');

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ACTIVATED,
            TransitionContext::customer(42)
        );

        $observed = $reloadSpy->getObserved();
        self::assertNotSame([], $observed, 'The observer must actually have been invoked.');
        self::assertSame(
            ProposalInterface::STATUS_ACTIVATED,
            $observed['column_status'],
            'ADR-007: an observer reading the status column during the event must see the committed '
            . 'status. Reading "open" here would mean the event fired before the save, announcing a '
            . 'state change that had not happened.'
        );
        self::assertSame(
            ProposalInterface::STATUS_ACTIVATED,
            $observed['repository_status'],
            'ADR-007: an observer loading the proposal through the repository during the event must '
            . 'find it activated.'
        );
        self::assertNotNull(
            $observed['column_activated_at'],
            'The stamp the transition writes must already be in the row when the event is announced.'
        );
    }

    /**
     * An illegal transition throws, the row is untouched, and nothing is announced.
     */
    public function testIllegalTransitionThrowsAndLeavesTheDatabaseRowUnchanged(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::LIFECYCLE_EVENTS, $spy);

        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();

        try {
            $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_ACTIVATED,
                TransitionContext::admin(7)
            );
            self::fail('draft -> activated is outside the matrix and must throw.');
        } catch (InvalidTransitionException $e) {
            self::assertStringContainsString(ProposalInterface::STATUS_DRAFT, $e->getMessage());
            self::assertStringContainsString(ProposalInterface::STATUS_ACTIVATED, $e->getMessage());
        }

        self::assertSame(
            ProposalInterface::STATUS_DRAFT,
            $this->rawStatus($proposalId),
            'A refused transition must not have touched the stored status.'
        );
        self::assertSame(
            ProposalInterface::STATUS_DRAFT,
            $this->reload($proposalId)->getStatus(),
            'A refused transition must not be visible to a fresh read either.'
        );
        self::assertSame([], $spy->getEventNames(), 'A refused transition announces nothing.');
    }

    /**
     * A self-transition is illegal like any other move outside the matrix (ADR-008), and the row stands.
     */
    public function testSelfTransitionIsRefusedAndTheRowStands(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN]);
        $proposalId = (int)$proposal->getEntityId();

        $this->expectException(InvalidTransitionException::class);

        try {
            $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_OPEN,
                TransitionContext::admin(7)
            );
        } finally {
            self::assertSame(ProposalInterface::STATUS_OPEN, $this->rawStatus($proposalId));
        }
    }

    /**
     * A corrupt stored status is reported, never silently repaired.
     *
     * Manufactured behind the domain's back, because the domain cannot produce it: the state machine is
     * the only writer of the column, and it only ever writes values from the matrix.
     */
    public function testCorruptStoredStatusIsRefusedAndNeverRepaired(): void
    {
        $proposal = $this->createProposal([ProposalInterface::STATUS => ProposalInterface::STATUS_DRAFT]);
        $proposalId = (int)$proposal->getEntityId();
        $this->forceColumn($proposalId, 'status', 'gibberish');

        $corrupt = $this->reload($proposalId);
        self::assertSame('gibberish', $corrupt->getStatus(), 'Precondition: the row is corrupt.');

        try {
            $this->stateMachine->transition(
                $corrupt,
                ProposalInterface::STATUS_OPEN,
                TransitionContext::admin(7)
            );
            self::fail('A transition out of an unknown status must throw.');
        } catch (InvalidTransitionException $e) {
            self::assertStringContainsString('gibberish', $e->getMessage());
        }

        self::assertSame(
            'gibberish',
            $this->rawStatus($proposalId),
            'The corrupt row must be left as it is, for a human to look at.'
        );
    }

    /**
     * activated_at is stamped in the database on open -> activated.
     */
    public function testActivationStampsActivatedAtInTheDatabase(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::LIFECYCLE_EVENTS, $spy);

        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_OPEN,
            ProposalInterface::MATERIALIZED_QUOTE_ID => 6200,
        ]);
        $proposalId = (int)$proposal->getEntityId();
        $before = $this->utc('-1 minute');

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ACTIVATED,
            TransitionContext::customer(42)
        );

        $activatedAt = $this->rawColumn($proposalId, 'activated_at');
        self::assertNotNull($activatedAt, 'open -> activated must stamp activated_at.');
        self::assertGreaterThanOrEqual(
            $before,
            $activatedAt,
            'activated_at must be the moment of activation, in UTC.'
        );
        self::assertLessThanOrEqual($this->utc('+1 minute'), $activatedAt);

        $payload = $spy->getPayloadsFor(ProposalActivatedPayload::EVENT_NAME)[0];
        self::assertInstanceOf(ProposalActivatedPayload::class, $payload);
        self::assertSame(6200, $payload->getQuoteId());
    }

    /**
     * order_id is stamped in the database on activated -> ordered, from the caller's context.
     */
    public function testOrderingStampsOrderIdInTheDatabaseFromTheContext(): void
    {
        $spy = new PayloadSpyObserver();
        $this->registerObserver(self::LIFECYCLE_EVENTS, $spy);

        $proposal = $this->createProposal([
            ProposalInterface::STATUS => ProposalInterface::STATUS_ACTIVATED,
            ProposalInterface::MATERIALIZED_QUOTE_ID => 6300,
            ProposalInterface::ACTIVATED_AT => '2026-07-01 09:00:00',
        ]);
        $proposalId = (int)$proposal->getEntityId();

        self::assertNull($this->rawColumn($proposalId, 'order_id'), 'Precondition: no order yet.');

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ORDERED,
            TransitionContext::customer(42, [TransitionContext::META_ORDER_ID => 8811])
        );

        self::assertSame(ProposalInterface::STATUS_ORDERED, $this->rawStatus($proposalId));
        self::assertSame(
            '8811',
            $this->rawColumn($proposalId, 'order_id'),
            'activated -> ordered must stamp the order_id the caller supplied.'
        );

        $payload = $spy->getPayloadsFor(ProposalOrderedPayload::EVENT_NAME)[0];
        self::assertInstanceOf(ProposalOrderedPayload::class, $payload);
        self::assertSame(8811, $payload->getOrderId());
        self::assertSame(6300, $payload->getQuoteId());
    }
}
