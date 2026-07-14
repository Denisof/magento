<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * An order has been placed from the materialized quote: enabled -> ordered.
 *
 * Dispatched a second time when a payment retry re-links the proposal to the order that actually
 * succeeded (bolt 024, defect B-1): previousOrderId then names the dead order the link moved away
 * from, so the ONE audit line this event produces carries both ids. Null on the first, ordinary
 * placement — observers distinguish the two without a second event name.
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
     * @param int|null $previousOrderId On a payment-retry re-link: the failed order the link left.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId,
        private ?int $orderId,
        private ?int $previousOrderId = null
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the order the link moved away from on a payment-retry re-link, or null on first placement.
     */
    public function getPreviousOrderId(): ?int
    {
        return $this->previousOrderId;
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
        $context = ['quote_id' => $this->quoteId, 'order_id' => $this->orderId];
        if ($this->previousOrderId !== null) {
            $context['previous_order_id'] = $this->previousOrderId;
        }

        return $context;
    }
}
