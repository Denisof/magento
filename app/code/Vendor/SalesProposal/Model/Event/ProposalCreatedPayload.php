<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The aggregate has been persisted for the first time, in the draft status.
 */
final class ProposalCreatedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_created';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int $customerId The customer the proposal was drawn up for.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private int $customerId
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the customer the proposal was drawn up for.
     */
    public function getCustomerId(): int
    {
        return $this->customerId;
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
        return ['customer_id' => $this->customerId];
    }
}
