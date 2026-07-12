<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Event;

/**
 * The proposal has been published to the customer: draft -> open.
 */
final class ProposalOpenedPayload extends AbstractProposalEventPayload
{
    /**
     * Name this payload is dispatched under.
     */
    public const EVENT_NAME = 'salesproposal_opened';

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
