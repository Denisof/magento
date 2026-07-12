<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Proposal;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;
use Vendor\SalesProposal\Model\Event\ProposalActivatedPayload;
use Vendor\SalesProposal\Model\Event\ProposalExpiredPayload;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Event\ProposalRevokedPayload;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The sole writer of a proposal's status.
 *
 * Nothing else in the system may call setStatus() to drive a lifecycle change: every status change
 * goes through transition(), which is what makes the transition matrix a specification rather than
 * decoration, and what guarantees that every status change has an event and an audit line.
 *
 * Order of operations is part of the contract (ADR-007): validate -> stamp -> persist -> dispatch.
 * The event is dispatched only after the repository's save has returned, so an observer that hears
 * salesproposal_activated can load the proposal and find it activated — and if persistence fails,
 * the world is never told a lie.
 *
 * Self-transitions are illegal by construction (ADR-008): a status is never a member of its own
 * allow-list, so open -> open throws like any other move outside the matrix. Idempotency of
 * re-enable belongs one layer up, in the service that owns the use case; it is not this class's job
 * to pretend a transition happened when it did not.
 */
class StateMachine
{
    /**
     * The complete lifecycle. Anything not named here is illegal, including every self-transition.
     */
    private const TRANSITIONS = [
        ProposalInterface::STATUS_DRAFT => [ProposalInterface::STATUS_OPEN, ProposalInterface::STATUS_REVOKED],
        ProposalInterface::STATUS_OPEN => [
            ProposalInterface::STATUS_ACTIVATED,
            ProposalInterface::STATUS_REVOKED,
            ProposalInterface::STATUS_EXPIRED,
        ],
        ProposalInterface::STATUS_ACTIVATED => [ProposalInterface::STATUS_ORDERED],
        ProposalInterface::STATUS_ORDERED => [],
        ProposalInterface::STATUS_REVOKED => [],
        ProposalInterface::STATUS_EXPIRED => [],
    ];

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private ManagerInterface $eventManager,
        private DateTime $dateTime
    ) {
    }

    /**
     * Move a proposal to the target status, persist it, and announce what happened.
     *
     * @param ProposalInterface $proposal The aggregate to move; its stored status is the source.
     * @param string $target One of the ProposalInterface STATUS_* constants.
     * @param TransitionContext $context Who is moving it, and the facts the event needs.
     * @throws InvalidTransitionException When the move is outside the matrix, or the source is corrupt.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails; nothing is dispatched.
     */
    public function transition(
        ProposalInterface $proposal,
        string $target,
        TransitionContext $context
    ): ProposalInterface {
        $source = $proposal->getStatus();

        // 1. Validate: the stored status is unchanged if this throws.
        $this->assertTransitionAllowed($source, $target);

        // 2. Stamp the facts this transition carries onto the aggregate.
        $this->stamp($proposal, $source, $target, $context);
        $proposal->setStatus($target);

        // 3. Persist. A CouldNotSaveException propagates with its cause chained, and step 4 never runs.
        $saved = $this->proposalRepository->save($proposal);

        // 4. Dispatch, exactly once, only now that the change is committed.
        $payload = $this->createPayload($saved, $target, $context);
        $this->eventManager->dispatch($payload->getEventName(), ['payload' => $payload]);

        return $saved;
    }

    /**
     * Refuse anything the matrix does not name, and say which two states were involved.
     *
     * An unknown source is a corrupt stored status: the proposal is reported, never silently repaired.
     *
     * @throws InvalidTransitionException
     */
    private function assertTransitionAllowed(string $source, string $target): void
    {
        if (!isset(self::TRANSITIONS[$source])) {
            throw new InvalidTransitionException(
                __('Sales proposal has an unknown status "%1"; it cannot move to "%2".', $source, $target)
            );
        }

        if (!in_array($target, self::TRANSITIONS[$source], true)) {
            throw new InvalidTransitionException(
                __('A sales proposal cannot move from "%1" to "%2".', $source, $target)
            );
        }
    }

    /**
     * Write the timestamps and linkage this particular transition is responsible for.
     *
     * activated_at is the aggregate's own record of when it was materialized (bolt 001, invariant 6).
     * order_id comes from the caller's context: the machine never invents linkage, and the
     * materialized quote id is set by the materializer before it calls in here.
     */
    private function stamp(
        ProposalInterface $proposal,
        string $source,
        string $target,
        TransitionContext $context
    ): void {
        if ($source === ProposalInterface::STATUS_OPEN && $target === ProposalInterface::STATUS_ACTIVATED) {
            $proposal->setActivatedAt($this->nowUtc());
        }

        if ($source === ProposalInterface::STATUS_ACTIVATED && $target === ProposalInterface::STATUS_ORDERED) {
            $proposal->setOrderId($context->getOrderId());
        }
    }

    /**
     * Build the typed payload for the transition that just committed.
     *
     * The match is exhaustive over the targets the matrix allows, so validation has already ruled out
     * every other value by the time this runs.
     */
    private function createPayload(
        ProposalInterface $proposal,
        string $target,
        TransitionContext $context
    ): AbstractProposalEventPayload {
        $proposalId = (int)$proposal->getEntityId();
        $actorType = $context->getActorType();
        $actorId = $context->getActorId();
        $occurredAt = $this->occurredAt();
        $quoteId = $proposal->getMaterializedQuoteId() ?? $context->getQuoteId();

        return match ($target) {
            ProposalInterface::STATUS_OPEN => new ProposalOpenedPayload(
                $proposalId,
                $actorType,
                $actorId,
                $occurredAt
            ),
            ProposalInterface::STATUS_ACTIVATED => new ProposalActivatedPayload(
                $proposalId,
                $actorType,
                $actorId,
                $occurredAt,
                $quoteId
            ),
            ProposalInterface::STATUS_ORDERED => new ProposalOrderedPayload(
                $proposalId,
                $actorType,
                $actorId,
                $occurredAt,
                $quoteId,
                $proposal->getOrderId()
            ),
            ProposalInterface::STATUS_REVOKED => new ProposalRevokedPayload(
                $proposalId,
                $actorType,
                $actorId,
                $occurredAt
            ),
            ProposalInterface::STATUS_EXPIRED => new ProposalExpiredPayload(
                $proposalId,
                $actorType,
                $actorId,
                $occurredAt,
                $proposal->getExpiresAt()
            ),
        };
    }

    /**
     * Get the current moment as a UTC 'Y-m-d H:i:s' string, from Magento's clock.
     */
    private function nowUtc(): string
    {
        return (string)$this->dateTime->gmtDate();
    }

    /**
     * Get the current moment as ISO 8601 UTC, for the event payload and the audit line it becomes.
     *
     * Derived from the same clock read as every other timestamp this class writes, and pinned to UTC
     * explicitly rather than trusting the process default timezone.
     */
    private function occurredAt(): string
    {
        return (new \DateTimeImmutable($this->nowUtc(), new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
    }
}
