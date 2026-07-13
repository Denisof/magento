<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure;

use Magento\Framework\App\Backpressure\ContextInterface;
use Magento\Framework\App\Backpressure\IdentityProviderInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;

/**
 * The 429 audit line the domain-event bus structurally cannot produce.
 *
 * A rate-limit rejection is thrown before the controller dispatches, so no service runs, no
 * salesproposal_* event fires, and the audit observer never hears it — yet FR-15 requires a throttled
 * request be recorded. This writes that record from the one lifecycle point that sees the 429: the
 * Retry-After plugin's catch path. It reuses the audit *log* (the salesProposalAudit channel), not the
 * event *bus*, and the same five-field shape and RESULT_BLOCKED vocabulary as {@see AuditRecordBuilder}.
 *
 * Two properties it must have, both stated as invariants:
 *  - fail-soft (ADR-007): an audit-write failure is reported operationally and swallowed; it must never
 *    turn a 429 into a 500;
 *  - sampled: exactly one line per (identity, typeId, window slot). A flood of identical refusals is
 *    the very amplification an attacker wants; the suppression key collapses it, its TTL being its own
 *    invalidation. Distinct identities and distinct slots are never cross-suppressed, because both are
 *    part of the key.
 *
 * "Who" is resolved from the same core IdentityProviderInterface that keys the Redis counter, so the
 * audit line and the bucket that produced it cannot disagree about who was refused.
 */
class ThrottleAuditor
{
    /**
     * The audit event name a compliance reader greps for.
     */
    public const EVENT_RATE_LIMITED = 'salesproposal_rate_limited';

    private const CACHE_TAG = 'sales_proposal_throttle_audit';

    private const KEY_PREFIX = 'sp_throttle_';

    /**
     * @param LoggerInterface $auditLogger The compliance channel (salesProposalAudit virtualType).
     * @param LoggerInterface $logger The operational channel, where a swallowed audit failure is reported.
     * @param IdentityProviderInterface $identityProvider
     * @param RemoteAddress $remoteAddress
     * @param DateTime $dateTime
     * @param CacheInterface $cache
     * @param ProposalLimitConfigManager $config
     */
    public function __construct(
        private readonly LoggerInterface $auditLogger,
        private readonly LoggerInterface $logger,
        private readonly IdentityProviderInterface $identityProvider,
        private readonly RemoteAddress $remoteAddress,
        private readonly DateTime $dateTime,
        private readonly CacheInterface $cache,
        private readonly ProposalLimitConfigManager $config
    ) {
    }

    /**
     * Record one throttled request, sampled per (identity, typeId, slot); never rethrows.
     *
     * @param string $typeId
     * @param string $endpoint The matched route path, recorded as `what.endpoint`.
     * @return void
     */
    public function record(string $typeId, string $endpoint): void
    {
        try {
            $this->write($typeId, $endpoint);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to record rate-limit audit line.', ['exception' => $e]);
        }
    }

    /**
     * Suppress-or-write the audit line for this refusal.
     */
    private function write(string $typeId, string $endpoint): void
    {
        $identity = $this->identityProvider->fetchIdentity();
        $identityType = $this->identityProvider->fetchIdentityType();
        $period = $this->config->getPeriod();

        if ($this->isSuppressed($typeId, $identityType, $identity, $period)) {
            return;
        }

        $this->auditLogger->info('audit', [
            'who' => $this->tierName($identityType) . ':' . $identity,
            'what' => [
                'event' => self::EVENT_RATE_LIMITED,
                'type_id' => $typeId,
                'endpoint' => $endpoint,
            ],
            'when' => (string)$this->dateTime->gmtDate(\DateTimeInterface::ATOM),
            'ip' => $this->ip(),
            'result' => AuditRecordBuilder::RESULT_BLOCKED,
        ]);
    }

    /**
     * Whether this (identity, typeId, slot) has already been recorded in the current window.
     *
     * Marks it recorded as a side effect when it has not. With no readable period there is no slot to
     * key on, so nothing is suppressed — the auditor simply logs a little more (fail-soft), never less.
     */
    private function isSuppressed(string $typeId, int $identityType, string $identity, int $period): bool
    {
        if ($period <= 0) {
            return false;
        }

        $now = $this->dateTime->gmtTimestamp();
        $slot = $now - ($now % $period);
        $key = self::KEY_PREFIX . $typeId . '_' . $identityType . '_' . $identity . '_' . $slot;

        if ($this->cache->load($key)) {
            return true;
        }

        $this->cache->save('1', $key, [self::CACHE_TAG], $period);

        return false;
    }

    /**
     * Name the identity tier the way the audit "who" prefix expects.
     */
    private function tierName(int $identityType): string
    {
        return match ($identityType) {
            ContextInterface::IDENTITY_TYPE_CUSTOMER => 'customer',
            ContextInterface::IDENTITY_TYPE_ADMIN => 'admin',
            default => 'ip',
        };
    }

    /**
     * Client IP behind the refusal, or the CLI marker when there is none.
     */
    private function ip(): string
    {
        $ip = $this->remoteAddress->getRemoteAddress();

        return is_string($ip) && $ip !== '' ? $ip : AuditRecordBuilder::IP_CLI;
    }
}
