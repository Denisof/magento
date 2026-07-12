<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * An order has been placed from the materialized quote: activated -> ordered.
 */
final class ProposalOrderedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_ordered';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int|null $quoteId The native quote the order was placed from.
     * @param int|null $orderId The resulting order.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId,
        private ?int $orderId
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the native quote the order was placed from.
     */
    public function getQuoteId(): ?int
    {
        return $this->quoteId;
    }

    /**
     * Get the order placed from the materialized quote.
     */
    public function getOrderId(): ?int
    {
        return $this->orderId;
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
        return ['quote_id' => $this->quoteId, 'order_id' => $this->orderId];
    }
}
