<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Actor;

use Magento\Authorization\Model\UserContextInterface;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;

/**
 * The non-throwing sibling of ActorResolver, for a BLOCKED-ATTEMPT record (ADR-010).
 *
 * ActorResolver refuses an unresolvable identity — correct for a state transition, because a change
 * nobody can be held to must not happen. A block is the opposite case: FR-15 wants the attempt
 * RECORDED even when it comes from a guest or an unattended process, never refused. So this resolver
 * reads the same UserContextInterface — the one trust boundary (ADR-010) — and returns a best-effort
 * actor without ever throwing: a real {type, id} when one resolves, and an explicit guest/unknown pair
 * with id 0 otherwise. AuditRecordBuilder::who() renders a zero id as "unknown", so a guest block
 * becomes who:"unknown" rather than a dropped record or a fabricated id.
 *
 * It is deliberately a second, bounded door in the ADR-010 boundary, for observability only: it never
 * produces the actor of a state change. The array shape mirrors ActorResolver::createdBy(), the
 * established pattern for handing an actor pair to the payload constructors.
 */
class BlockedAttemptActor
{
    /**
     * Actor type stamped when no admin, integration or customer identity can be established.
     *
     * The type is informational only: AuditRecordBuilder::who() keys "unknown" off the zero id, so a
     * guest and an unpopulated context both read as "unknown" in the trail regardless of this string.
     */
    public const ACTOR_GUEST = 'guest';

    /**
     * @param UserContextInterface $userContext
     */
    public function __construct(
        private UserContextInterface $userContext
    ) {
    }

    /**
     * Resolve the caller into a best-effort actor pair, never throwing.
     *
     * @return array{type: string, id: int|string} Actor type and its identifier; {guest, 0} when
     *         no identity resolves.
     */
    public function resolve(): array
    {
        $userId = $this->userContext->getUserId();
        if ($userId === null || (int)$userId === 0) {
            return ['type' => self::ACTOR_GUEST, 'id' => 0];
        }

        return match ($this->userContext->getUserType()) {
            UserContextInterface::USER_TYPE_ADMIN =>
                ['type' => TransitionContext::ACTOR_ADMIN, 'id' => (int)$userId],
            UserContextInterface::USER_TYPE_INTEGRATION =>
                ['type' => TransitionContext::ACTOR_INTEGRATION, 'id' => (string)$userId],
            UserContextInterface::USER_TYPE_CUSTOMER =>
                ['type' => TransitionContext::ACTOR_CUSTOMER, 'id' => (int)$userId],
            default => ['type' => self::ACTOR_GUEST, 'id' => 0],
        };
    }
}
