<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The cart lock guard refused a mutation of a materialized quote.
 *
 * Not a state change, but an audit record all the same: this is the line that answers "why can't I
 * edit my cart?" in support, naming the quote, the proposal, the operation and the moment. Dispatched
 * by the cart lock guard (a later unit); the payload is owned here because the audit trail — which
 * lives in this bolt — is its only consumer.
 */
final class ProposalModificationBlockedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_modification_blocked';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int $quoteId The locked quote whose mutation was refused.
     * @param string $operation The operation the guard refused, e.g. 'add_item', 'update_qty'.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private int $quoteId,
        private string $operation
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the locked quote whose mutation was refused.
     */
    public function getQuoteId(): int
    {
        return $this->quoteId;
    }

    /**
     * Get the operation the guard refused.
     */
    public function getOperation(): string
    {
        return $this->operation;
    }

    /**
     * @inheritDoc
     */
    public function getEventName(): string
    {
        return self::EVENT_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getEventContext(): array
    {
        return ['quote_id' => $this->quoteId, 'operation' => $this->operation];
    }
}
