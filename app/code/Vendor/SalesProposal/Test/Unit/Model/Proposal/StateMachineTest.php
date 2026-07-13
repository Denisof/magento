<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Proposal;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;
use Vendor\SalesProposal\Model\Event\ProposalDisabledPayload;
use Vendor\SalesProposal\Model\Event\ProposalEnabledPayload;
use Vendor\SalesProposal\Model\Event\ProposalExpiredPayload;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Event\ProposalRevokedPayload;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The state machine is the one class whose bugs are invisible until they are expensive, so it is
 * tested exhaustively rather than representatively: every one of the 49 source x target pairs is
 * asserted, including all seven self-transitions (ADR-008 — they must throw like any other illegal move).
 *
 * The other load-bearing assertion is negative: when persistence fails, the event manager is expected
 * never() to be called. An event that announces a transition the database refused is the worst failure
 * this module can have, because the audit trail would then record something that did not happen.
 */
class StateMachineTest extends TestCase
{
    private const NOW = '2026-07-12 01:25:00';
    private const NOW_ISO = '2026-07-12T01:25:00+00:00';
    private const PROPOSAL_ID = 7;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $eventManager;

    private StateMachine $stateMachine;

    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        // The default machine faces proposals that have not expired; the expiry guard has its own tests.
        $expiryChecker = $this->createMock(ExpiryChecker::class);
        $expiryChecker->method('isExpired')->willReturn(false);

        $this->stateMachine = new StateMachine(
            $this->proposalRepository,
            $this->eventManager,
            $dateTime,
            $expiryChecker
        );
    }

    /**
     * Every source x target pair in the lifecycle: the eight legal moves commit and announce
     * themselves, the other forty-one are refused and change nothing.
     *
     * @dataProvider transitionMatrixProvider
     */
    public function testTransitionMatrix(string $source, string $target, bool $isLegal): void
    {
        $proposal = $this->proposal($source);

        if (!$isLegal) {
            $this->proposalRepository->expects($this->never())->method('save');
            $this->eventManager->expects($this->never())->method('dispatch');
            $this->expectException(InvalidTransitionException::class);

            $this->stateMachine->transition($proposal, $target, TransitionContext::admin(1));

            return;
        }

        $proposal->expects($this->once())->method('setStatus')->with($target);
        $this->proposalRepository->expects($this->once())->method('save')->with($proposal)->willReturn($proposal);
        $this->eventManager->expects($this->once())->method('dispatch');

        $this->assertSame(
            $proposal,
            $this->stateMachine->transition($proposal, $target, TransitionContext::admin(1))
        );
    }

    /**
     * The complete matrix: 7 statuses x 7 targets = 49 pairs, none of them untested.
     *
     * The bidirectional pair enabled <-> accepted is the revision-2 addition; accepted deliberately
     * reaches NOTHING but enabled — not ordered (checkout needs the cart active), not revoked (the
     * customer signed; the offer is binding), not expired (an accepted offer does not lapse).
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function transitionMatrixProvider(): array
    {
        $legal = [
            ProposalInterface::STATUS_DRAFT => [
                ProposalInterface::STATUS_OPEN,
                ProposalInterface::STATUS_REVOKED,
            ],
            ProposalInterface::STATUS_OPEN => [
                ProposalInterface::STATUS_ENABLED,
                ProposalInterface::STATUS_REVOKED,
                ProposalInterface::STATUS_EXPIRED,
            ],
            ProposalInterface::STATUS_ENABLED => [
                ProposalInterface::STATUS_ACCEPTED,
                ProposalInterface::STATUS_ORDERED,
            ],
            ProposalInterface::STATUS_ACCEPTED => [ProposalInterface::STATUS_ENABLED],
            ProposalInterface::STATUS_ORDERED => [],
            ProposalInterface::STATUS_REVOKED => [],
            ProposalInterface::STATUS_EXPIRED => [],
        ];

        $statuses = array_keys($legal);
        $cases = [];
        foreach ($statuses as $source) {
            foreach ($statuses as $target) {
                $isLegal = in_array($target, $legal[$source], true);
                $cases[sprintf('%s -> %s (%s)', $source, $target, $isLegal ? 'legal' : 'illegal')] = [
                    $source,
                    $target,
                    $isLegal,
                ];
            }
        }

        return $cases;
    }

    /**
     * A corrupt stored status is reported, never silently repaired — and both states are named.
     */
    public function testUnknownSourceStatusIsRejected(): void
    {
        $proposal = $this->proposal('gibberish');
        $this->proposalRepository->expects($this->never())->method('save');
        $this->eventManager->expects($this->never())->method('dispatch');

        $this->expectException(InvalidTransitionException::class);
        $this->expectExceptionMessage('Sales proposal has an unknown status "gibberish"; it cannot move to "open".');

        $this->stateMachine->transition($proposal, ProposalInterface::STATUS_OPEN, TransitionContext::admin(1));
    }

    /**
     * An illegal move names both states, so the log says what was attempted and from where.
     */
    public function testIllegalTransitionNamesBothStates(): void
    {
        $this->expectException(InvalidTransitionException::class);
        $this->expectExceptionMessage('A sales proposal cannot move from "ordered" to "revoked".');

        $this->stateMachine->transition(
            $this->proposal(ProposalInterface::STATUS_ORDERED),
            ProposalInterface::STATUS_REVOKED,
            TransitionContext::admin(1)
        );
    }

    /**
     * ADR-007: if the save fails, the world is not told a lie. The exception propagates untouched and
     * nothing is dispatched.
     */
    public function testPersistenceFailurePropagatesAndDispatchesNothing(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_DRAFT);
        $this->proposalRepository->method('save')
            ->willThrowException(new CouldNotSaveException(__('The sales proposal could not be saved.')));
        $this->eventManager->expects($this->never())->method('dispatch');

        $this->expectException(CouldNotSaveException::class);

        $this->stateMachine->transition($proposal, ProposalInterface::STATUS_OPEN, TransitionContext::admin(1));
    }

    /**
     * Each legal transition dispatches exactly once, under the right name, with a typed payload — not
     * a bag of strings an observer would have to guess the shape of.
     *
     * @dataProvider legalTransitionEventProvider
     */
    public function testLegalTransitionDispatchesTypedPayloadExactlyOnce(
        string $source,
        string $target,
        string $expectedEvent,
        string $expectedPayloadClass
    ): void {
        $proposal = $this->proposal($source);
        $this->proposalRepository->method('save')->willReturn($proposal);

        $dispatched = [];
        $this->eventManager->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (string $eventName, array $data) use (&$dispatched): void {
                $dispatched = [$eventName, $data];
            });

        $this->stateMachine->transition($proposal, $target, TransitionContext::customer(42));

        [$eventName, $data] = $dispatched;
        $this->assertSame($expectedEvent, $eventName);
        $this->assertArrayHasKey('payload', $data);
        $this->assertInstanceOf($expectedPayloadClass, $data['payload']);

        /** @var AbstractProposalEventPayload $payload */
        $payload = $data['payload'];
        $this->assertSame($expectedEvent, $payload->getEventName());
        $this->assertSame(self::PROPOSAL_ID, $payload->getProposalId());
        $this->assertSame(TransitionContext::ACTOR_CUSTOMER, $payload->getActorType());
        $this->assertSame(42, $payload->getActorId());
        $this->assertSame(self::NOW_ISO, $payload->getOccurredAt());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: class-string}>
     */
    public static function legalTransitionEventProvider(): array
    {
        return [
            'opened' => [
                ProposalInterface::STATUS_DRAFT,
                ProposalInterface::STATUS_OPEN,
                'salesproposal_opened',
                ProposalOpenedPayload::class,
            ],
            'enabled first time' => [
                ProposalInterface::STATUS_OPEN,
                ProposalInterface::STATUS_ENABLED,
                'salesproposal_enabled',
                ProposalEnabledPayload::class,
            ],
            're-enabled' => [
                ProposalInterface::STATUS_ACCEPTED,
                ProposalInterface::STATUS_ENABLED,
                'salesproposal_enabled',
                ProposalEnabledPayload::class,
            ],
            'disabled' => [
                ProposalInterface::STATUS_ENABLED,
                ProposalInterface::STATUS_ACCEPTED,
                'salesproposal_disabled',
                ProposalDisabledPayload::class,
            ],
            'ordered' => [
                ProposalInterface::STATUS_ENABLED,
                ProposalInterface::STATUS_ORDERED,
                'salesproposal_ordered',
                ProposalOrderedPayload::class,
            ],
            'revoked from draft' => [
                ProposalInterface::STATUS_DRAFT,
                ProposalInterface::STATUS_REVOKED,
                'salesproposal_revoked',
                ProposalRevokedPayload::class,
            ],
            'revoked from open' => [
                ProposalInterface::STATUS_OPEN,
                ProposalInterface::STATUS_REVOKED,
                'salesproposal_revoked',
                ProposalRevokedPayload::class,
            ],
            'expired' => [
                ProposalInterface::STATUS_OPEN,
                ProposalInterface::STATUS_EXPIRED,
                'salesproposal_expired',
                ProposalExpiredPayload::class,
            ],
        ];
    }

    /**
     * The aggregate records when it was materialized, from the injected clock — never date().
     */
    public function testFirstEnablementStampsEnabledAt(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->expects($this->once())->method('setEnabledAt')->with(self::NOW);
        $this->proposalRepository->method('save')->willReturn($proposal);

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ENABLED,
            TransitionContext::customer(42)
        );
    }

    /**
     * The machine never invents linkage: the order id comes from the caller's context.
     */
    public function testOrderingStampsOrderIdFromContext(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_ENABLED);
        $proposal->expects($this->once())->method('setOrderId')->with(1234);
        $proposal->method('getOrderId')->willReturn(1234);
        $this->proposalRepository->method('save')->willReturn($proposal);

        $payload = null;
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $eventName, array $data) use (&$payload): void {
                $payload = $data['payload'];
            });

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ORDERED,
            TransitionContext::customer(42, [TransitionContext::META_ORDER_ID => 1234])
        );

        $this->assertInstanceOf(ProposalOrderedPayload::class, $payload);
        $this->assertSame(1234, $payload->getOrderId());
    }

    /**
     * Activation carries the quote the proposal materialized into — the materializer has already
     * linked it by the time the machine is called.
     */
    public function testEnablementPayloadCarriesTheMaterializedQuote(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->method('getMaterializedQuoteId')->willReturn(31);
        $this->proposalRepository->method('save')->willReturn($proposal);

        $payload = null;
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $eventName, array $data) use (&$payload): void {
                $payload = $data['payload'];
            });

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_ENABLED,
            TransitionContext::customer(42)
        );

        $this->assertInstanceOf(ProposalEnabledPayload::class, $payload);
        $this->assertSame(31, $payload->getQuoteId());
    }

    /**
     * Expiry is signed by the sweep, not by a person, and the payload carries the date that caused it.
     */
    public function testExpiryPayloadCarriesTheExpiryDateAndTheSystemActor(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->method('getExpiresAt')->willReturn('2026-07-01 00:00:00');
        $this->proposalRepository->method('save')->willReturn($proposal);

        $payload = null;
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $eventName, array $data) use (&$payload): void {
                $payload = $data['payload'];
            });

        $this->stateMachine->transition(
            $proposal,
            ProposalInterface::STATUS_EXPIRED,
            TransitionContext::system('cron')
        );

        $this->assertInstanceOf(ProposalExpiredPayload::class, $payload);
        $this->assertSame('2026-07-01 00:00:00', $payload->getExpiresAt());
        $this->assertSame(TransitionContext::ACTOR_SYSTEM, $payload->getActorType());
        $this->assertSame('cron', $payload->getActorId());
    }

    /**
     * A proposal sitting in the given status, with nothing else stamped on it yet.
     *
     * @return ProposalInterface&MockObject
     */
    private function proposal(string $status): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);

        return $proposal;
    }

    /**
     * Build a machine whose expiry checker answers the given verdict, and whose clock can advance.
     *
     * @param string[] $clockReads Successive values gmtDate() returns; the last one repeats.
     */
    private function machineWith(bool $isExpired, array $clockReads = [self::NOW]): StateMachine
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturnOnConsecutiveCalls(
            ...array_merge($clockReads, array_fill(0, 8, end($clockReads)))
        );

        $expiryChecker = $this->createMock(ExpiryChecker::class);
        $expiryChecker->method('isExpired')->willReturn($isExpired);

        return new StateMachine($this->proposalRepository, $this->eventManager, $dateTime, $expiryChecker);
    }

    /**
     * The hole ADR-009 exists to close, closed in the one class that writes status.
     *
     * A proposal whose expiry has passed still reads `open` until the sweep runs, so the matrix alone
     * says `open -> enabled` is fine. Enabling it would materialize a withdrawn price into a locked
     * cart and from there into a real order. The machine refuses, so no caller can reach that outcome
     * by forgetting a pre-check.
     */
    public function testAnExpiredProposalCannotBeEnabledEvenWhileItsRowStillSaysOpen(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->method('getExpiresAt')->willReturn('2026-07-01 00:00:00');

        $this->proposalRepository->expects($this->never())->method('save');
        $this->eventManager->expects($this->never())->method('dispatch');

        $this->expectException(InvalidTransitionException::class);

        $this->machineWith(true)->transition(
            $proposal,
            ProposalInterface::STATUS_ENABLED,
            TransitionContext::customer(42)
        );
    }

    /**
     * The expiry gate is pinned to the open -> enabled edge by BOTH ends (revision 2): an accepted
     * offer does not lapse out of its own cart, so a re-enable must succeed even when the expiry
     * predicate answers "expired". Gating on the target alone would wrongly block every past-dated
     * re-enable — the design-stage catch this test pins down.
     */
    public function testAPastDatedAcceptedProposalCanStillBeReEnabled(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_ACCEPTED);
        $proposal->method('getExpiresAt')->willReturn('2026-07-01 00:00:00');
        $this->proposalRepository->method('save')->willReturn($proposal);

        $this->eventManager->expects($this->once())->method('dispatch');

        $this->machineWith(true)->transition(
            $proposal,
            ProposalInterface::STATUS_ENABLED,
            TransitionContext::customer(42)
        );
    }

    /**
     * Cart focus is not a new fact about the offer: the disable/re-enable pair stamps neither
     * enabled_at (first enablement only) nor anything else. A re-stamped enabled_at would silently
     * rewrite history every time the customer switched carts.
     */
    public function testDisableAndReEnableStampNothing(): void
    {
        foreach (
            [
                [ProposalInterface::STATUS_ENABLED, ProposalInterface::STATUS_ACCEPTED],
                [ProposalInterface::STATUS_ACCEPTED, ProposalInterface::STATUS_ENABLED],
            ] as [$source, $target]
        ) {
            $proposal = $this->proposal($source);
            $proposal->expects($this->never())->method('setEnabledAt');
            $proposal->expects($this->never())->method('setOrderId');
            $this->proposalRepository->method('save')->willReturn($proposal);

            $this->stateMachine->transition($proposal, $target, TransitionContext::customer(42));
        }
    }

    /**
     * Observers that must distinguish a first enablement from a cart switch read sourceStatus; the
     * demotion facts ride the disabled payload from the context. Both are typed, not guessed.
     */
    public function testEnabledAndDisabledPayloadsCarryTheirTransitionFacts(): void
    {
        $captured = [];
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $name, array $data) use (&$captured): void {
                $captured[] = $data['payload'];
            });

        $this->proposalRepository->method('save')->willReturnArgument(0);

        $reEnabled = $this->proposal(ProposalInterface::STATUS_ACCEPTED);
        $this->stateMachine->transition($reEnabled, ProposalInterface::STATUS_ENABLED, TransitionContext::customer(42));

        $demoted = $this->proposal(ProposalInterface::STATUS_ENABLED);
        $this->stateMachine->transition(
            $demoted,
            ProposalInterface::STATUS_ACCEPTED,
            TransitionContext::customer(42, [
                TransitionContext::META_AUTO_DEMOTED => true,
                TransitionContext::META_SUPERSEDED_BY_PROPOSAL_ID => 99,
            ])
        );

        /** @var ProposalEnabledPayload $enabledPayload */
        $enabledPayload = $captured[0];
        self::assertInstanceOf(ProposalEnabledPayload::class, $enabledPayload);
        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $enabledPayload->getSourceStatus());

        /** @var ProposalDisabledPayload $disabledPayload */
        $disabledPayload = $captured[1];
        self::assertInstanceOf(ProposalDisabledPayload::class, $disabledPayload);
        self::assertTrue($disabledPayload->isAutoDemoted());
        self::assertSame(99, $disabledPayload->getSupersededByProposalId());
    }

    /**
     * Expiry blocks first enablement and nothing else: the sweep must still be able to record the fact, and a
     * sales rep must still be able to withdraw an offer the cron has not caught up with.
     *
     * @dataProvider stillAllowedOnAnExpiredProposalProvider
     */
    public function testExpiryDoesNotBlockRecordingOrWithdrawingTheProposal(string $target): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->method('getExpiresAt')->willReturn('2026-07-01 00:00:00');
        $this->proposalRepository->method('save')->willReturn($proposal);

        $this->eventManager->expects($this->once())->method('dispatch');

        $this->machineWith(true)->transition($proposal, $target, TransitionContext::system('cron'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stillAllowedOnAnExpiredProposalProvider(): array
    {
        return [
            'the sweep records it' => [ProposalInterface::STATUS_EXPIRED],
            'a rep withdraws it' => [ProposalInterface::STATUS_REVOKED],
        ];
    }

    /**
     * One transition is one moment.
     *
     * The clock is read before the save and the event is built after it, so two reads could land on
     * either side of a second boundary and put one time in the row and a different one in the audit
     * line that describes it. The clock advances here between reads; both timestamps must still come
     * from the first.
     */
    public function testTheRowAndTheEventCarryTheSameInstantEvenIfTheSaveStraddlesASecond(): void
    {
        $proposal = $this->proposal(ProposalInterface::STATUS_OPEN);
        $proposal->expects($this->once())->method('setEnabledAt')->with('2026-07-12 10:00:00');
        $this->proposalRepository->method('save')->willReturn($proposal);

        $dispatched = null;
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $name, array $data) use (&$dispatched): void {
                $dispatched = $data['payload'];
            });

        $machine = $this->machineWith(false, ['2026-07-12 10:00:00', '2026-07-12 10:00:01']);
        $machine->transition($proposal, ProposalInterface::STATUS_ENABLED, TransitionContext::customer(42));

        self::assertSame(
            '2026-07-12T10:00:00+00:00',
            $dispatched->getOccurredAt(),
            'The event must carry the instant the row was stamped with, not a later clock read.'
        );
    }
}
