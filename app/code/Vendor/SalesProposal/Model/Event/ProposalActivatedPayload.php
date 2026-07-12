<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The customer has enabled the proposal and it has been materialized into a quote: open -> activated.
 */
final class ProposalActivatedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_activated';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int|null $quoteId The native quote the proposal materialized into.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the native quote the proposal materialized into.
     */
    public function getQuoteId(): ?int
    {
        return $this->quoteId;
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
        return ['quote_id' => $this->quoteId];
    }
}
