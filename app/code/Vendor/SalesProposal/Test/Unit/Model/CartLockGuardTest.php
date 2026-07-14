<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Actor\BlockedAttemptActor;
use Vendor\SalesProposal\Model\CartLockGuard;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The single lock-decision point (FR-16). The tests assert the whole decision table: a zero id and an
 * ordinary cart short-circuit; an `ordered` proposal releases; only `enabled` or `accepted` locks — and a lock is
 * one dispatch, one throw, with an actionable message, and it holds even when the audit cannot be
 * written.
 */
class CartLockGuardTest extends TestCase
{
    private const QUOTE_ID = 77;
    private const PROPOSAL_ID = 12;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var BlockedAttemptActor&MockObject
     */
    private BlockedAttemptActor $blockedAttemptActor;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $eventManager;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    private CartLockGuard $guard;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->blockedAttemptActor = $this->createMock(BlockedAttemptActor::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-07-12 10:00:00');

        $this->guard = new CartLockGuard(
            $this->proposalRepository,
            $this->blockedAttemptActor,
            $this->eventManager,
            $dateTime,
            $this->logger
        );
    }

    /**
     * An unsaved cart has no id to key on, so the guard asks the repository nothing and lets it pass.
     */
    public function testAZeroIdShortCircuitsWithoutAQuery(): void
    {
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');
        $this->eventManager->expects(self::never())->method('dispatch');

        $this->guard->assertMutable(0, CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * The ordinary cart — nearly every cart in the shop — returns after one cached negative answer and
     * nothing else: no dispatch, no throw.
     */
    public function testAnOrdinaryCartPasses(): void
    {
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn(null);
        $this->eventManager->expects(self::never())->method('dispatch');

        $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * The pre-acceptance and terminal-without-money statuses never lock: a draft or open proposal
     * has no materialized cart to protect, and a revoked or expired one's link is dead history.
     *
     * @dataProvider nonLockingStatusProvider
     */
    public function testPreAcceptanceStatusesNeverLock(string $status): void
    {
        $this->proposalRepository->method('getByQuoteId')->willReturn($this->proposal($status));
        $this->eventManager->expects(self::never())->method('dispatch');

        $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonLockingStatusProvider(): array
    {
        return [
            'draft' => [ProposalInterface::STATUS_DRAFT],
            'open' => [ProposalInterface::STATUS_OPEN],
            'revoked' => [ProposalInterface::STATUS_REVOKED],
            'expired' => [ProposalInterface::STATUS_EXPIRED],
        ];
    }

    /**
     * The whole locked set (ADR-015 as amended, twice): `accepted` — the kept cart returns on
     * re-enable; `ordered` — the kept cart returns when a FAILED payment makes core restoreQuote()
     * it for a retry (bolt 024, defect B-1). Either way the cart holds negotiated custom prices a
     * single qty change would wipe, so each locks exactly like `enabled`.
     *
     * @dataProvider lockingStatusProvider
     */
    public function testEveryLockedStatusRefusesMutation(string $status): void
    {
        $this->proposalRepository->method('getByQuoteId')->willReturn($this->proposal($status));

        $this->expectException(ProposalLockedException::class);

        $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lockingStatusProvider(): array
    {
        return [
            'enabled' => [ProposalInterface::STATUS_ENABLED],
            'accepted' => [ProposalInterface::STATUS_ACCEPTED],
            'ordered (payment-retry window)' => [ProposalInterface::STATUS_ORDERED],
        ];
    }

    /**
     * Every guarded operation throws on a locked cart. The message is actionable and names the
     * proposal, so a locked cart is never a dead end without an explanation.
     *
     * @dataProvider operationProvider
     */
    public function testALockedCartIsBlockedForEveryOperation(string $operation, string $expectInMessage): void
    {
        $this->proposalRepository->method('getByQuoteId')
            ->willReturn($this->proposal(ProposalInterface::STATUS_ENABLED));
        $this->blockedAttemptActor->method('resolve')
            ->willReturn(['type' => TransitionContext::ACTOR_CUSTOMER, 'id' => 42]);
        $this->eventManager->expects(self::once())->method('dispatch');

        try {
            $this->guard->assertMutable(self::QUOTE_ID, $operation);
            self::fail('A locked cart must refuse ' . $operation);
        } catch (ProposalLockedException $e) {
            self::assertStringContainsString('"' . self::PROPOSAL_ID . '"', $e->getMessage());
            self::assertStringContainsString($expectInMessage, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function operationProvider(): array
    {
        return [
            'cart item save' => [CartLockOperation::CART_ITEM_SAVE, 'cannot be added to or changed'],
            'cart item delete' => [CartLockOperation::CART_ITEM_DELETE, 'cannot be removed'],
            'coupon set' => [CartLockOperation::COUPON_SET, 'coupon cannot be applied'],
            'coupon remove' => [CartLockOperation::COUPON_REMOVE, 'coupon on this cart cannot be changed'],
            'storefront add' => [CartLockOperation::STOREFRONT_ADD, 'cannot be added to or changed'],
            'storefront update' => [CartLockOperation::STOREFRONT_UPDATE, 'cannot be added to or changed'],
            'storefront remove' => [CartLockOperation::STOREFRONT_REMOVE, 'cannot be removed'],
            'cart merge' => [CartLockOperation::CART_MERGE, 'cannot be combined into this one'],
            'admin cart add' => [CartLockOperation::ADMIN_CART_ADD, 'cannot be edited'],
            'admin cart remove' => [CartLockOperation::ADMIN_CART_REMOVE, 'cannot be edited'],
            'admin cart empty' => [CartLockOperation::ADMIN_CART_EMPTY, 'cannot be edited'],
        ];
    }

    /**
     * The block dispatches salesproposal_modification_blocked exactly once, carrying the five FR-15
     * facts: proposal, actor (who), quote, operation (what) and the moment (when).
     */
    public function testABlockDispatchesTheEventExactlyOnceWithItsFacts(): void
    {
        $this->proposalRepository->method('getByQuoteId')
            ->willReturn($this->proposal(ProposalInterface::STATUS_ENABLED));
        $this->blockedAttemptActor->method('resolve')
            ->willReturn(['type' => TransitionContext::ACTOR_ADMIN, 'id' => 7]);

        $captured = null;
        $this->eventManager->expects(self::once())
            ->method('dispatch')
            ->with(
                ProposalModificationBlockedPayload::EVENT_NAME,
                self::callback(function (array $data) use (&$captured): bool {
                    $captured = $data['payload'] ?? null;
                    return $captured instanceof ProposalModificationBlockedPayload;
                })
            );

        try {
            $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::COUPON_SET);
        } catch (ProposalLockedException) {
            // The exception is the point of a separate assertion; here only the event matters.
        }

        self::assertInstanceOf(ProposalModificationBlockedPayload::class, $captured);
        self::assertSame(self::PROPOSAL_ID, $captured->getProposalId());
        self::assertSame(TransitionContext::ACTOR_ADMIN, $captured->getActorType());
        self::assertSame(7, $captured->getActorId());
        self::assertSame(self::QUOTE_ID, $captured->getQuoteId());
        self::assertSame(CartLockOperation::COUPON_SET, $captured->getOperation());
        self::assertSame('2026-07-12T10:00:00+00:00', $captured->getOccurredAt());
    }

    /**
     * A guest/unknown block is RECORDED, never refused: the guard dispatches the actor the non-throwing
     * resolver hands it, id and all, and still throws the lock.
     */
    public function testAGuestBlockIsRecordedNotRefused(): void
    {
        $this->proposalRepository->method('getByQuoteId')
            ->willReturn($this->proposal(ProposalInterface::STATUS_ENABLED));
        $this->blockedAttemptActor->method('resolve')
            ->willReturn(['type' => BlockedAttemptActor::ACTOR_GUEST, 'id' => 0]);

        $captured = null;
        $this->eventManager->method('dispatch')
            ->willReturnCallback(function (string $name, array $data) use (&$captured): void {
                $captured = $data['payload'];
            });

        $this->expectException(ProposalLockedException::class);

        try {
            $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::STOREFRONT_REMOVE);
        } finally {
            self::assertInstanceOf(ProposalModificationBlockedPayload::class, $captured);
            self::assertSame(BlockedAttemptActor::ACTOR_GUEST, $captured->getActorType());
            self::assertSame(0, $captured->getActorId());
        }
    }

    /**
     * Fail-soft on the log, fail-loud on the lock (ADR-007, inverted): a dispatch failure is reported
     * operationally with its cause, then swallowed — and the ProposalLockedException is thrown anyway.
     * A lock that a broken audit channel could turn into a silent success would defeat the whole unit.
     */
    public function testADispatchFailureIsSwallowedButTheLockStillThrows(): void
    {
        $this->proposalRepository->method('getByQuoteId')
            ->willReturn($this->proposal(ProposalInterface::STATUS_ENABLED));
        $this->blockedAttemptActor->method('resolve')
            ->willReturn(['type' => TransitionContext::ACTOR_CUSTOMER, 'id' => 42]);

        $cause = new \RuntimeException('audit channel down');
        $this->eventManager->method('dispatch')->willThrowException($cause);

        $this->logger->expects(self::once())
            ->method('error')
            ->with(
                self::isType('string'),
                self::callback(static fn (array $context): bool => ($context['exception'] ?? null) === $cause)
            );

        $this->expectException(ProposalLockedException::class);

        $this->guard->assertMutable(self::QUOTE_ID, CartLockOperation::CART_ITEM_SAVE);
    }

    /**
     * @return ProposalInterface&MockObject
     */
    private function proposal(string $status): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);

        return $proposal;
    }
}
