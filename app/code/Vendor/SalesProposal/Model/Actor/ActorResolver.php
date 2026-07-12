<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Actor;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The trust boundary of the whole module: the one place that decides *who* is acting (ADR-010).
 *
 * `TransitionContext::admin(7)` is a public static factory that authenticates nothing and cannot: it
 * lives in the domain, which has no session and no token. Whatever it is handed, it believes. So the
 * defense cannot be in the domain — it has to be that there is nothing to forge. The management
 * services therefore take no actor argument, and this class is the only source of one: identity comes
 * from UserContextInterface, which the webapi framework derives from the authenticated token (and the
 * frontend from the customer session). The audit trail's "who" is exactly as trustworthy as this
 * class, and no more.
 *
 * An identity that cannot be resolved — no user id, a guest, an unexpected user type — is **refused**,
 * not recorded as "unknown". FR-15 requires "who" on every record; a transition by nobody is not a
 * transition with a missing field, it is a transition that must not happen. Writing "who":"unknown"
 * would be the audit trail admitting it does not know, in the one place where not knowing is the whole
 * failure.
 *
 * A CLI or cron caller has no token and so cannot use this class. That is deliberate: the expiry sweep
 * calls the state machine directly with TransitionContext::system('cron'). A future unattended caller
 * gets its own named entry point — never an optional $actor parameter on the customer-facing methods.
 */
class ActorResolver
{
    /**
     * @param UserContextInterface $userContext
     */
    public function __construct(
        private UserContextInterface $userContext
    ) {
    }

    /**
     * Resolve the authenticated caller into the actor a state transition is attributed to.
     *
     * @throws AuthorizationException When no identity can be established.
     */
    public function resolve(): TransitionContext
    {
        $userId = $this->requireUserId();

        return match ($this->userContext->getUserType()) {
            UserContextInterface::USER_TYPE_ADMIN => TransitionContext::admin($userId),
            UserContextInterface::USER_TYPE_INTEGRATION => TransitionContext::integration((string)$userId),
            UserContextInterface::USER_TYPE_CUSTOMER => TransitionContext::customer($userId),
            default => throw $this->unattributable(),
        };
    }

    /**
     * Resolve the authenticated caller into the created_by pair stamped on a new aggregate.
     *
     * Derived from the same resolution as resolve(), so the creator recorded on the row and the actor
     * recorded in the audit line can never disagree.
     *
     * @return array{id: int, type: string} Actor id, and one of the CREATED_BY_TYPE_* constants.
     * @throws AuthorizationException When no identity can be established.
     */
    public function createdBy(): array
    {
        $context = $this->resolve();

        $type = match ($context->getActorType()) {
            TransitionContext::ACTOR_ADMIN => ProposalInterface::CREATED_BY_TYPE_ADMIN,
            TransitionContext::ACTOR_INTEGRATION => ProposalInterface::CREATED_BY_TYPE_INTEGRATION,
            TransitionContext::ACTOR_CUSTOMER => ProposalInterface::CREATED_BY_TYPE_CUSTOMER,
            default => throw $this->unattributable(),
        };

        return ['id' => (int)$context->getActorId(), 'type' => $type];
    }

    /**
     * Get the authenticated user id, refusing the anonymous and the zero cases alike.
     *
     * A null id is an unauthenticated call; a 0 id is a user context that was never populated. Neither
     * names anybody, and both would produce an audit record that proves nothing.
     *
     * @throws AuthorizationException
     */
    private function requireUserId(): int
    {
        $userId = $this->userContext->getUserId();
        if ($userId === null || (int)$userId === 0) {
            throw $this->unattributable();
        }

        return (int)$userId;
    }

    /**
     * The single refusal: a state change nobody can be held responsible for does not happen.
     */
    private function unattributable(): AuthorizationException
    {
        return new AuthorizationException(
            __('This action requires an authenticated user and cannot be attributed to one.')
        );
    }
}
