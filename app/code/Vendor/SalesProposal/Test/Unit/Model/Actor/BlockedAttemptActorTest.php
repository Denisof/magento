<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Actor;

use Magento\Authorization\Model\UserContextInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Actor\BlockedAttemptActor;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;

/**
 * The non-throwing sibling of ActorResolver (ADR-010). Where ActorResolver refuses an unresolvable
 * identity, this one RECORDS it: a real actor when one resolves, an explicit {guest, 0} otherwise —
 * never a throw, never a fabricated id. That is the difference between refusing a state change and
 * recording a blocked attempt.
 */
class BlockedAttemptActorTest extends TestCase
{
    /**
     * @var UserContextInterface&MockObject
     */
    private UserContextInterface $userContext;

    private BlockedAttemptActor $actor;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->userContext = $this->createMock(UserContextInterface::class);
        $this->actor = new BlockedAttemptActor($this->userContext);
    }

    /**
     * Each authenticated user type resolves to the matching actor pair, integration id kept as a string.
     *
     * @param int|string $expectedId
     * @dataProvider resolvableProvider
     */
    public function testAResolvableIdentityBecomesItsActor(
        int $userType,
        int $userId,
        string $expectedType,
        int|string $expectedId
    ): void {
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->userContext->method('getUserType')->willReturn($userType);

        self::assertSame(['type' => $expectedType, 'id' => $expectedId], $this->actor->resolve());
    }

    /**
     * @return array<string, array{int, int, string, int|string}>
     */
    public static function resolvableProvider(): array
    {
        return [
            'admin' => [UserContextInterface::USER_TYPE_ADMIN, 7, TransitionContext::ACTOR_ADMIN, 7],
            'integration' => [
                UserContextInterface::USER_TYPE_INTEGRATION,
                3,
                TransitionContext::ACTOR_INTEGRATION,
                '3',
            ],
            'customer' => [UserContextInterface::USER_TYPE_CUSTOMER, 42, TransitionContext::ACTOR_CUSTOMER, 42],
        ];
    }

    /**
     * An unresolvable identity is recorded as {guest, 0}, never thrown and never invented. The zero id
     * is what AuditRecordBuilder::who() renders as "unknown" — a degraded record, not a dropped one.
     *
     * @dataProvider unresolvableProvider
     */
    public function testAnUnresolvableIdentityBecomesTheGuestPair(?int $userId, ?int $userType): void
    {
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->userContext->method('getUserType')->willReturn($userType);

        self::assertSame(['type' => BlockedAttemptActor::ACTOR_GUEST, 'id' => 0], $this->actor->resolve());
    }

    /**
     * @return array<string, array{int|null, int|null}>
     */
    public static function unresolvableProvider(): array
    {
        return [
            'guest' => [null, UserContextInterface::USER_TYPE_GUEST],
            'guest carrying an id' => [5, UserContextInterface::USER_TYPE_GUEST],
            'no identity at all' => [null, null],
            'zero user id' => [0, UserContextInterface::USER_TYPE_ADMIN],
            'unknown user type' => [9, 99],
        ];
    }
}
