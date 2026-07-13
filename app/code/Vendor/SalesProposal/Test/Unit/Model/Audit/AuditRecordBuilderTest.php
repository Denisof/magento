<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Audit;

use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;
use Vendor\SalesProposal\Model\Event\ProposalEnabledPayload;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Event\ProposalOpenedPayload;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The audit record is the compliance artifact (FR-15), so its shape is asserted field by field: five
 * keys, always present, never fewer.
 */
class AuditRecordBuilderTest extends TestCase
{
    private const OCCURRED_AT = '2026-07-12T01:25:00+00:00';

    /**
     * @var RemoteAddress&MockObject
     */
    private RemoteAddress $remoteAddress;

    private AuditRecordBuilder $builder;

    protected function setUp(): void
    {
        $this->remoteAddress = $this->createMock(RemoteAddress::class);
        $this->builder = new AuditRecordBuilder($this->remoteAddress);
    }

    /**
     * All five fields, in one record, for a real transition.
     */
    public function testBuildProducesTheFiveAuditFields(): void
    {
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');

        $record = $this->builder->build(
            new ProposalEnabledPayload(
                7,
                TransitionContext::ACTOR_CUSTOMER,
                42,
                self::OCCURRED_AT,
                31,
                ProposalInterface::STATUS_OPEN
            ),
            AuditRecordBuilder::RESULT_SUCCESS
        );

        $this->assertSame(['who', 'what', 'when', 'ip', 'result'], array_keys($record));
        $this->assertSame('customer:42', $record['who']);
        $this->assertSame(
            ['event' => 'salesproposal_enabled', 'proposal_id' => 7, 'quote_id' => 31, 'source_status' => 'open'],
            $record['what']
        );
        $this->assertSame(self::OCCURRED_AT, $record['when']);
        $this->assertSame('203.0.113.9', $record['ip']);
        $this->assertSame('success', $record['result']);
    }

    /**
     * "when" is the payload's own moment, not a fresh clock read: the event and its audit line must not
     * be able to disagree about when something happened. A builder that read a clock would drift.
     */
    public function testWhenComesFromThePayloadNotAFreshClockRead(): void
    {
        $payload = new ProposalOpenedPayload(7, TransitionContext::ACTOR_ADMIN, 3, '2020-01-01T00:00:00+00:00');

        $record = $this->builder->build($payload, AuditRecordBuilder::RESULT_SUCCESS);

        $this->assertSame('2020-01-01T00:00:00+00:00', $record['when']);
        $this->assertSame($payload->getOccurredAt(), $record['when']);
    }

    /**
     * Cron and CLI have no client IP. The marker is deliberate, not a blank — a compliance reader must
     * be able to tell "no browser was involved" from "we forgot to record it".
     */
    public function testIpIsTheCliMarkerWhenThereIsNoClientAddress(): void
    {
        $this->remoteAddress->method('getRemoteAddress')->willReturn(false);

        $record = $this->builder->build(
            new ProposalOpenedPayload(7, TransitionContext::ACTOR_SYSTEM, 'cron', self::OCCURRED_AT),
            AuditRecordBuilder::RESULT_SUCCESS
        );

        $this->assertSame('cli', $record['ip']);
        $this->assertSame('system:cron', $record['who']);
    }

    /**
     * An unnamed actor degrades the record; it never drops it. A missing "who" is itself evidence.
     *
     * @dataProvider missingActorProvider
     */
    public function testWhoIsUnknownWhenTheActorCannotBeNamed(string $actorType, int|string $actorId): void
    {
        $record = $this->builder->build(
            new ProposalOpenedPayload(7, $actorType, $actorId, self::OCCURRED_AT),
            AuditRecordBuilder::RESULT_SUCCESS
        );

        $this->assertSame('unknown', $record['who']);
        $this->assertArrayHasKey('what', $record);
    }

    /**
     * @return array<string, array{0: string, 1: int|string}>
     */
    public static function missingActorProvider(): array
    {
        return [
            'no actor at all' => ['', ''],
            'no actor type' => ['', 42],
            'no actor id' => [TransitionContext::ACTOR_CUSTOMER, ''],
            'zero actor id' => [TransitionContext::ACTOR_CUSTOMER, 0],
        ];
    }

    /**
     * The blocked-attempt record is the one that earns its keep in support: it names the quote, the
     * proposal, the operation and the time behind "why can't I edit my cart?".
     */
    public function testBlockedModificationIsRecordedWithItsOperation(): void
    {
        $this->remoteAddress->method('getRemoteAddress')->willReturn('198.51.100.4');

        $record = $this->builder->build(
            new ProposalModificationBlockedPayload(
                7,
                TransitionContext::ACTOR_CUSTOMER,
                42,
                self::OCCURRED_AT,
                31,
                'update_qty'
            ),
            AuditRecordBuilder::RESULT_BLOCKED
        );

        $this->assertSame('blocked', $record['result']);
        $this->assertSame(
            [
                'event' => 'salesproposal_modification_blocked',
                'proposal_id' => 7,
                'quote_id' => 31,
                'operation' => 'update_qty',
            ],
            $record['what']
        );
    }
}
