<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The business has withdrawn the offer: draft or open -> revoked.
 */
final class ProposalRevokedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_revoked';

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
        return [];
    }
}
