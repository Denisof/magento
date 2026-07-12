<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * A mutation was refused, and the refusal is worth writing down.
 *
 * Two kinds of refusal share this payload, because they answer the same support question — "why can't
 * this be changed?" — and a compliance reader wants both in one place:
 *
 *   - the cart lock guard refusing to touch a materialized quote (a later unit): quote_id is set;
 *   - the management service refusing to change a proposal that is no longer a draft: there is no
 *     quote yet, so quote_id is null. "Who tried to add a line after the customer had already been
 *     sent the offer?" is exactly the question an audit trail exists to answer.
 *
 * Not a state change — nothing moved — but an audit record all the same, with result "blocked".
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
     * @param int|null $quoteId The locked quote whose mutation was refused; null when no quote exists
     *                           yet and the proposal itself was the thing refused.
     * @param string $operation The operation that was refused, e.g. 'add_items', 'update_qty'.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId,
        private string $operation
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the locked quote whose mutation was refused, or null when the proposal itself was refused.
     */
    public function getQuoteId(): ?int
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
