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
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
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
        private DateTime $dateTime,
        private ExpiryChecker $expiryChecker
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

        // The clock is read once, here. A transition is one moment: the activated_at written to the
        // row and the occurred_at carried by the event must be that same moment. Reading the clock
        // again after step 3 would let a save that straddles a second boundary put two different
        // times on one event, and the audit line would then disagree with the row it describes.
        $now = $this->nowUtc();

        // 1. Validate: the stored status is unchanged if this throws.
        $this->assertTransitionAllowed($source, $target);
        $this->assertNotActivatingAnExpiredProposal($proposal, $target);

        // 2. Stamp the facts this transition carries onto the aggregate.
        $this->stamp($proposal, $source, $target, $context, $now);
        $proposal->setStatus($target);

        // 3. Persist. A CouldNotSaveException propagates with its cause chained, and step 4 never runs.
        $saved = $this->proposalRepository->save($proposal);

        // 4. Dispatch, exactly once, only now that the change is committed.
        $payload = $this->createPayload($saved, $target, $context, $this->toIso8601($now));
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
     * Refuse to activate a proposal whose expiry has passed, even though the row still says "open".
     *
     * The matrix alone cannot express this. Between the moment a proposal expires and the moment the
     * sweep next runs, its stored status is still `open`, so `open -> activated` looks perfectly legal
     * — and activating it would materialize a price the business already withdrew into a locked cart,
     * and from there into a real order. ADR-009 says the predicate decides expiry and the cron merely
     * records it; this is where that decision is enforced, in the one class that writes status, rather
     * than left to every caller to remember a pre-check.
     *
     * Only activation is refused. `open -> expired` is how the sweep records the fact, and
     * `open -> revoked` must stay open to a sales rep withdrawing an offer the cron has not swept yet.
     *
     * @throws InvalidTransitionException
     */
    private function assertNotActivatingAnExpiredProposal(ProposalInterface $proposal, string $target): void
    {
        if ($target !== ProposalInterface::STATUS_ACTIVATED) {
            return;
        }

        if (!$this->expiryChecker->isExpired($proposal)) {
            return;
        }

        throw new InvalidTransitionException(
            __(
                'This sales proposal expired on %1 and can no longer be activated.',
                (string)$proposal->getExpiresAt()
            )
        );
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
        TransitionContext $context,
        string $now
    ): void {
        if ($source === ProposalInterface::STATUS_OPEN && $target === ProposalInterface::STATUS_ACTIVATED) {
            $proposal->setActivatedAt($now);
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
        TransitionContext $context,
        string $occurredAt
    ): AbstractProposalEventPayload {
        $proposalId = (int)$proposal->getEntityId();
        $actorType = $context->getActorType();
        $actorId = $context->getActorId();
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
     * Render this transition's moment as ISO 8601 UTC, for the event payload and the audit line.
     *
     * Takes the clock read the transition already made rather than reading it again: the same instant
     * that is written to activated_at is the one the event carries. UTC is pinned explicitly rather
     * than trusting the process default timezone.
     */
    private function toIso8601(string $nowUtc): string
    {
        return (new \DateTimeImmutable($nowUtc, new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
    }
}
