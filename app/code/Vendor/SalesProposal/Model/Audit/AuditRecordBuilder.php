<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Audit;

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;

/**
 * Turns a domain event payload into the five-field audit record that becomes one JSON line.
 *
 * Separate from the observer so that the observer stays at complexity 1 and the record's shape — the
 * compliance artifact of FR-15 — can be asserted on its own.
 */
class AuditRecordBuilder
{
    /**
     * Result of an action that was carried out.
     */
    public const RESULT_SUCCESS = 'success';

    /**
     * Result of an action the domain refused.
     */
    public const RESULT_BLOCKED = 'blocked';

    /**
     * Marker for an action with no client IP — cron, CLI, a consumer. Deliberate, not a blank.
     */
    public const IP_CLI = 'cli';

    /**
     * Marker for an action whose actor could not be named. A record is degraded, never dropped.
     */
    public const ACTOR_UNKNOWN = 'unknown';

    /**
     * @param RemoteAddress $remoteAddress
     */
    public function __construct(
        private RemoteAddress $remoteAddress
    ) {
    }

    /**
     * Build the audit record for one action.
     *
     * @param AbstractProposalEventPayload $payload The event that happened.
     * @param string $result One of the RESULT_* constants.
     * @return array{who: string, what: array<string, int|string|null>, when: string, ip: string, result: string}
     */
    public function build(AbstractProposalEventPayload $payload, string $result): array
    {
        return [
            'who' => $this->who($payload),
            // Union, not array_merge: on a duplicate key the LEFT side wins, so a future payload that
            // happens to carry an "event" or "proposal_id" in its context cannot rename the action it
            // is reporting. The fixed identifiers also stay first, where a human reads them.
            'what' => [
                'event' => $payload->getEventName(),
                'proposal_id' => $payload->getProposalId(),
            ] + $payload->getEventContext(),
            // The payload's own moment, never a fresh clock read: the event and its audit line must
            // not be able to disagree about when something happened.
            'when' => $payload->getOccurredAt(),
            'ip' => $this->ip(),
            'result' => $result,
        ];
    }

    /**
     * Name the actor as "type:id", or say plainly that it could not be named.
     */
    private function who(AbstractProposalEventPayload $payload): string
    {
        $actorType = $payload->getActorType();
        $actorId = $payload->getActorId();

        if ($actorType === '' || $actorId === '' || $actorId === 0) {
            return self::ACTOR_UNKNOWN;
        }

        return $actorType . ':' . $actorId;
    }

    /**
     * Get the client IP behind the action, or the CLI marker when there is no client.
     */
    private function ip(): string
    {
        $ip = $this->remoteAddress->getRemoteAddress();

        return is_string($ip) && $ip !== '' ? $ip : self::IP_CLI;
    }
}
