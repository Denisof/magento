<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Backpressure;

use Magento\Framework\App\Backpressure\ContextInterface;
use Magento\Framework\App\Backpressure\IdentityProviderInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;
use Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager;
use Vendor\SalesProposal\Model\Backpressure\ThrottleAuditor;

/**
 * The 429 audit line the event bus cannot produce — recorded once per (identity, typeId, slot), never
 * once per attack, and never at the cost of the request itself (fail-soft, ADR-007).
 */
class ThrottleAuditorTest extends TestCase
{
    private const NOW = 1_000_000_025; // % 60 == 25, slot 1_000_000_000
    private const PERIOD = 60;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $auditLogger;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    /**
     * @var IdentityProviderInterface&MockObject
     */
    private IdentityProviderInterface $identityProvider;

    /**
     * @var RemoteAddress&MockObject
     */
    private RemoteAddress $remoteAddress;

    /**
     * @var DateTime&MockObject
     */
    private DateTime $dateTime;

    /**
     * @var ProposalLimitConfigManager&MockObject
     */
    private ProposalLimitConfigManager $config;

    /**
     * In-memory cache so suppression across calls is exercised for real, not asserted on a single mock.
     *
     * @var array<string, string>
     */
    private array $cacheStore = [];

    private ThrottleAuditor $auditor;

    protected function setUp(): void
    {
        $this->auditLogger = $this->createMock(LoggerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->identityProvider = $this->createMock(IdentityProviderInterface::class);
        $this->remoteAddress = $this->createMock(RemoteAddress::class);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->config = $this->createMock(ProposalLimitConfigManager::class);

        $this->dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $this->dateTime->method('gmtDate')->willReturn('2026-07-13T00:00:25+00:00');
        $this->config->method('getPeriod')->willReturn(self::PERIOD);

        $this->auditor = new ThrottleAuditor(
            $this->auditLogger,
            $this->logger,
            $this->identityProvider,
            $this->remoteAddress,
            $this->dateTime,
            $this->inMemoryCache(),
            $this->config
        );
    }

    /**
     * The first refusal for an identity/slot is written, with the five audit fields FR-15 requires.
     */
    public function testFirstRefusalWritesTheFiveFieldRecord(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_CUSTOMER, '42');
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');

        $this->auditLogger->expects(self::once())->method('info')->with(
            'audit',
            [
                'who' => 'customer:42',
                'what' => [
                    'event' => 'salesproposal_rate_limited',
                    'type_id' => 'proposal-create',
                    'endpoint' => '/V1/sales-proposals',
                ],
                'when' => '2026-07-13T00:00:25+00:00',
                'ip' => '203.0.113.9',
                'result' => AuditRecordBuilder::RESULT_BLOCKED,
            ]
        );

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
    }

    /**
     * A flood of identical refusals in one slot produces exactly one line — the audit log must not be
     * the amplifier the attacker wants.
     */
    public function testRepeatedRefusalsInTheSameSlotAreSuppressedToOneLine(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_CUSTOMER, '42');
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');

        $this->auditLogger->expects(self::once())->method('info');

        for ($i = 0; $i < 30; $i++) {
            $this->auditor->record('proposal-create', '/V1/sales-proposals');
        }
    }

    /**
     * A's flood must not silence B: distinct identities key distinct suppression slots, so both log.
     */
    public function testDistinctIdentitiesAreNotCrossSuppressed(): void
    {
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');
        $this->identityProvider->method('fetchIdentityType')->willReturn(ContextInterface::IDENTITY_TYPE_CUSTOMER);
        $this->identityProvider->method('fetchIdentity')->willReturnOnConsecutiveCalls('42', '77');

        $this->auditLogger->expects(self::exactly(2))->method('info');

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
        $this->auditor->record('proposal-create', '/V1/sales-proposals');
    }

    /**
     * Different operations for one identity are different buckets, so each is recorded once.
     */
    public function testDistinctTypeIdsAreNotCrossSuppressed(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_CUSTOMER, '42');
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');

        $this->auditLogger->expects(self::exactly(2))->method('info');

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
        $this->auditor->record('proposal-read', '/V1/sales-proposals/mine');
    }

    /**
     * An admin is named on the admin tier.
     */
    public function testAdminTierIsNamedAdmin(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_ADMIN, '7');
        $this->remoteAddress->method('getRemoteAddress')->willReturn('10.0.0.1');

        $this->auditLogger->expects(self::once())->method('info')->with(
            'audit',
            self::callback(static fn (array $ctx): bool => $ctx['who'] === 'admin:7')
        );

        $this->auditor->record('proposal-revoke', '/V1/sales-proposals/:id');
    }

    /**
     * A token-less integration on the IP tier is named "ip:<addr>", the same string core keys on.
     */
    public function testIpTierIsNamedIp(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_IP, '198.51.100.7');
        $this->remoteAddress->method('getRemoteAddress')->willReturn('198.51.100.7');

        $this->auditLogger->expects(self::once())->method('info')->with(
            'audit',
            self::callback(static fn (array $ctx): bool => $ctx['who'] === 'ip:198.51.100.7')
        );

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
    }

    /**
     * No client IP (a CLI-like context) records the deliberate marker, never a blank.
     */
    public function testMissingIpRecordsTheCliMarker(): void
    {
        $this->identity(ContextInterface::IDENTITY_TYPE_CUSTOMER, '42');
        $this->remoteAddress->method('getRemoteAddress')->willReturn(false);

        $this->auditLogger->expects(self::once())->method('info')->with(
            'audit',
            self::callback(static fn (array $ctx): bool => $ctx['ip'] === AuditRecordBuilder::IP_CLI)
        );

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
    }

    /**
     * The audit trail fails soft: an identity-resolution failure is reported operationally and swallowed,
     * never rethrown — a logging problem must not turn a 429 into a 500.
     */
    public function testAWriteFailureIsSwallowedAndReportedOperationally(): void
    {
        $this->identityProvider->method('fetchIdentity')->willThrowException(new \RuntimeException('no identity'));
        $this->auditLogger->expects(self::never())->method('info');
        $this->logger->expects(self::once())->method('error');

        $this->auditor->record('proposal-create', '/V1/sales-proposals');
    }

    private function identity(int $type, string $id): void
    {
        $this->identityProvider->method('fetchIdentityType')->willReturn($type);
        $this->identityProvider->method('fetchIdentity')->willReturn($id);
    }

    /**
     * @return CacheInterface&MockObject
     */
    private function inMemoryCache(): CacheInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(
            fn (string $key): string|false => $this->cacheStore[$key] ?? false
        );
        $cache->method('save')->willReturnCallback(
            function ($data, string $key): bool {
                $this->cacheStore[$key] = (string)$data;

                return true;
            }
        );

        return $cache;
    }
}
