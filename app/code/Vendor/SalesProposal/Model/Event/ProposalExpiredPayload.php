<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The offer's validity has run out and the sweep has persisted the consequence: open -> expired.
 */
final class ProposalExpiredPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_expired';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param string|null $expiresAt The moment the offer stopped being valid, UTC 'Y-m-d H:i:s'.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?string $expiresAt
    ) {
        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the moment the offer stopped being valid.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'.
     */
    public function getExpiresAt(): ?string
    {
        return $this->expiresAt;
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
        return ['expires_at' => $this->expiresAt];
    }
}
