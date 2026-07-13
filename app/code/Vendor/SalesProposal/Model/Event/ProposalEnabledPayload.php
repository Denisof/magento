<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The proposal's materialized cart has become the customer's active cart.
 *
 * Dispatched for both edges into `enabled`: the first enablement (open -> enabled, which is also the
 * moment of terms acceptance) and a re-enable (accepted -> enabled, a pure cart switch). Observers
 * that must distinguish them read sourceStatus rather than guessing from timestamps.
 */
final class ProposalEnabledPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_enabled';

    /**
     * The only statuses an enablement can come from. Constructor-asserted: a typo here would
     * silently mislabel every re-enable to every observer, so it is a programmer error, not data.
     */
    private const LEGAL_SOURCE_STATUSES = [
        ProposalInterface::STATUS_OPEN,
        ProposalInterface::STATUS_ACCEPTED,
    ];

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int|null $quoteId The native quote the proposal materialized into.
     * @param string $sourceStatus The status the proposal left: open (first enable) or accepted (re-enable).
     * @throws \InvalidArgumentException When the source status is not a status enablement can come from.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId,
        private string $sourceStatus
    ) {
        if (!in_array($sourceStatus, self::LEGAL_SOURCE_STATUSES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'A proposal cannot be enabled from status "%s"; legal sources are "%s".',
                $sourceStatus,
                implode('", "', self::LEGAL_SOURCE_STATUSES)
            ));
        }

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
     * Get the status the proposal left: open (first enable) or accepted (re-enable).
     */
    public function getSourceStatus(): string
    {
        return $this->sourceStatus;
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
        return [
            'quote_id' => $this->quoteId,
            'source_status' => $this->sourceStatus,
        ];
    }
}
