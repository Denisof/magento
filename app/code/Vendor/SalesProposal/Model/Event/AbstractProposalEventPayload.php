<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * What every sales proposal event carries: the proposal, the actor, and the moment it happened.
 *
 * The payload is a typed object rather than the string bag Magento's event manager would otherwise
 * hand an observer. It is dispatched under a single 'payload' key, so a listener receives this class
 * and not an array whose shape it has to guess.
 *
 * occurred_at is set once, at construction, and is what the audit trail records — the event and its
 * audit line can therefore never disagree about when something happened. It is supplied by the
 * caller (from Magento's injected clock) rather than read here, because a domain payload must not
 * reach for a global clock.
 */
abstract class AbstractProposalEventPayload
{
    /**
     * @param int $proposalId The proposal the event is about.
     * @param string $actorType One of the TransitionContext ACTOR_* constants.
     * @param int|string $actorId Actor identifier, scoped by the actor type.
     * @param string $occurredAt ISO 8601 UTC moment the action happened.
     */
    public function __construct(
        private int $proposalId,
        private string $actorType,
        private int|string $actorId,
        private string $occurredAt
    ) {
    }

    /**
     * Get the name this payload is dispatched under.
     */
    abstract public function getEventName(): string;

    /**
     * Get the event-specific facts that belong in the audit record's "what".
     *
     * Each payload knows its own context, so the audit record builder never has to type-switch over
     * seven classes to find out what a given event carries.
     *
     * @return array<string, int|string|null>
     */
    abstract public function getEventContext(): array;

    /**
     * Get the proposal the event is about.
     */
    public function getProposalId(): int
    {
        return $this->proposalId;
    }

    /**
     * Get the type of actor behind the action.
     */
    public function getActorType(): string
    {
        return $this->actorType;
    }

    /**
     * Get the identifier of the actor behind the action.
     */
    public function getActorId(): int|string
    {
        return $this->actorId;
    }

    /**
     * Get the moment the action happened, ISO 8601 UTC.
     */
    public function getOccurredAt(): string
    {
        return $this->occurredAt;
    }
}
