<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The proposal left the customer's cart without being ordered: enabled -> accepted.
 *
 * Two flavors, distinguished by autoDemoted: an explicit disable ("Resume normal shopping") and the
 * automatic demotion a customer's other enabled proposal undergoes when a new one is enabled — in
 * which case supersededByProposalId names the proposal that took its place. The offer itself stays
 * binding either way; only cart focus changed.
 */
final class ProposalDisabledPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_disabled';

    /**
     * @param int $proposalId
     * @param string $actorType
     * @param int|string $actorId
     * @param string $occurredAt
     * @param int|null $quoteId The kept materialized quote that just went inactive.
     * @param bool $autoDemoted True when another proposal's enablement caused this, false on explicit disable.
     * @param int|null $supersededByProposalId The proposal that took the cart; non-null iff auto-demoted.
     * @throws \InvalidArgumentException When the superseding id contradicts the auto-demotion flag.
     */
    public function __construct(
        int $proposalId,
        string $actorType,
        int|string $actorId,
        string $occurredAt,
        private ?int $quoteId,
        private bool $autoDemoted,
        private ?int $supersededByProposalId
    ) {
        if ($autoDemoted === ($supersededByProposalId === null)) {
            throw new \InvalidArgumentException(
                'An auto-demotion must name the superseding proposal, and an explicit disable must not.'
            );
        }

        parent::__construct($proposalId, $actorType, $actorId, $occurredAt);
    }

    /**
     * Get the kept materialized quote that just went inactive.
     */
    public function getQuoteId(): ?int
    {
        return $this->quoteId;
    }

    /**
     * Whether another proposal's enablement caused this demotion (vs an explicit disable).
     */
    public function isAutoDemoted(): bool
    {
        return $this->autoDemoted;
    }

    /**
     * Get the proposal that took the cart; null on an explicit disable.
     */
    public function getSupersededByProposalId(): ?int
    {
        return $this->supersededByProposalId;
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
            'auto_demoted' => $this->autoDemoted ? 1 : 0,
            'superseded_by_proposal_id' => $this->supersededByProposalId,
        ];
    }
}
