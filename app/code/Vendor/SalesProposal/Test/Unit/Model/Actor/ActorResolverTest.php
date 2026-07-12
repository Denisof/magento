<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Actor;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The audit trail's "who" is exactly as trustworthy as this class (ADR-010), so its refusals matter as
 * much as its mappings: an unattributable state change must be refused, never recorded as "unknown".
 */
class ActorResolverTest extends TestCase
{
    /**
     * @var UserContextInterface&MockObject
     */
    private UserContextInterface $userContext;

    private ActorResolver $actorResolver;

    protected function setUp(): void
    {
        $this->userContext = $this->createMock(UserContextInterface::class);
        $this->actorResolver = new ActorResolver($this->userContext);
    }

    /**
     * Each authenticated user type becomes the corresponding actor, and nothing else.
     *
     * @dataProvider userTypeProvider
     */
    public function testEachUserTypeMapsToItsActor(
        int $userType,
        int $userId,
        string $expectedActorType,
        int|string $expectedActorId
    ): void {
        $this->authenticate($userType, $userId);

        $context = $this->actorResolver->resolve();

        self::assertSame($expectedActorType, $context->getActorType());
        self::assertSame($expectedActorId, $context->getActorId());
    }

    /**
     * @return array<string, array{int, int, string, int|string}>
     */
    public static function userTypeProvider(): array
    {
        return [
            'admin' => [
                UserContextInterface::USER_TYPE_ADMIN,
                7,
                TransitionContext::ACTOR_ADMIN,
                7,
            ],
            'integration' => [
                UserContextInterface::USER_TYPE_INTEGRATION,
                3,
                TransitionContext::ACTOR_INTEGRATION,
                '3',
            ],
            'customer' => [
                UserContextInterface::USER_TYPE_CUSTOMER,
                42,
                TransitionContext::ACTOR_CUSTOMER,
                42,
            ],
        ];
    }

    /**
     * The created_by pair stamped on a new aggregate comes from the same resolution as the actor, so
     * the row and the audit line can never disagree about who created a proposal.
     *
     * @dataProvider createdByProvider
     */
    public function testCreatedByMapsToTheAggregatesActorTypes(
        int $userType,
        int $userId,
        string $expectedType
    ): void {
        $this->authenticate($userType, $userId);

        self::assertSame(['id' => $userId, 'type' => $expectedType], $this->actorResolver->createdBy());
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function createdByProvider(): array
    {
        return [
            'admin' => [
                UserContextInterface::USER_TYPE_ADMIN,
                7,
                ProposalInterface::CREATED_BY_TYPE_ADMIN,
            ],
            'integration' => [
                UserContextInterface::USER_TYPE_INTEGRATION,
                3,
                ProposalInterface::CREATED_BY_TYPE_INTEGRATION,
            ],
            'customer' => [
                UserContextInterface::USER_TYPE_CUSTOMER,
                42,
                ProposalInterface::CREATED_BY_TYPE_CUSTOMER,
            ],
        ];
    }

    /**
     * An identity that cannot be established is REFUSED — it never becomes a system actor, a default
     * admin, or an "unknown" audit line. This is the assertion the whole ADR rests on.
     *
     * @dataProvider unresolvableIdentityProvider
     */
    public function testUnresolvableIdentityIsRefused(?int $userId, ?int $userType): void
    {
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->userContext->method('getUserType')->willReturn($userType);

        $this->expectException(AuthorizationException::class);

        $this->actorResolver->resolve();
    }

    /**
     * The same refusal guards the created_by stamp: an unattributable creation does not happen.
     *
     * @dataProvider unresolvableIdentityProvider
     */
    public function testUnresolvableIdentityIsRefusedForCreatedBy(?int $userId, ?int $userType): void
    {
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->userContext->method('getUserType')->willReturn($userType);

        $this->expectException(AuthorizationException::class);

        $this->actorResolver->createdBy();
    }

    /**
     * @return array<string, array{int|null, int|null}>
     */
    public static function unresolvableIdentityProvider(): array
    {
        return [
            'guest' => [null, UserContextInterface::USER_TYPE_GUEST],
            'guest with an id' => [5, UserContextInterface::USER_TYPE_GUEST],
            'no identity at all' => [null, null],
            'zero user id' => [0, UserContextInterface::USER_TYPE_ADMIN],
            'unknown user type' => [9, 99],
        ];
    }

    /**
     * Populate the user context the way the webapi framework does from an authenticated token.
     */
    private function authenticate(int $userType, int $userId): void
    {
        $this->userContext->method('getUserId')->willReturn($userId);
        $this->userContext->method('getUserType')->willReturn($userType);
    }
}
