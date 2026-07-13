<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;
use Vendor\SalesProposal\Model\Event\ProposalEnabledPayload;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposal\Observer\AuditTrailObserver;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * The observer's contract is a context array on the audit channel, and — the part that matters when the
 * disk fills up — never taking the business down with it (ADR-007).
 */
class AuditTrailObserverTest extends TestCase
{
    private const OCCURRED_AT = '2026-07-12T01:25:00+00:00';

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $auditLogger;

    /**
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $logger;

    private AuditTrailObserver $observer;

    protected function setUp(): void
    {
        $this->auditLogger = $this->createMock(LoggerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $remoteAddress = $this->createMock(RemoteAddress::class);
        $remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.9');

        $this->observer = new AuditTrailObserver(
            new AuditRecordBuilder($remoteAddress),
            $this->auditLogger,
            $this->logger
        );
    }

    /**
     * The record goes to the audit channel as a context array — never an interpolated string, which is
     * the one place json_encode could not escape a hostile proposal name.
     */
    public function testATransitionIsRecordedOnTheAuditChannelAsAContextArray(): void
    {
        $payload = new ProposalEnabledPayload(
            7,
            TransitionContext::ACTOR_CUSTOMER,
            42,
            self::OCCURRED_AT,
            31,
            ProposalInterface::STATUS_OPEN
        );

        $this->auditLogger->expects($this->once())
            ->method('info')
            ->with(
                'audit',
                [
                    'who' => 'customer:42',
                    'what' => [
                        'event' => 'salesproposal_enabled',
                        'proposal_id' => 7,
                        'quote_id' => 31,
                        'source_status' => 'open',
                    ],
                    'when' => self::OCCURRED_AT,
                    'ip' => '203.0.113.9',
                    'result' => 'success',
                ]
            );
        $this->logger->expects($this->never())->method('error');

        $this->observer->execute($this->observerFor($payload, 'salesproposal_enabled'));
    }

    /**
     * A refused mutation is an audit record too — the same five fields, with result 'blocked'.
     */
    public function testABlockedModificationIsRecordedWithResultBlocked(): void
    {
        $payload = new ProposalModificationBlockedPayload(
            7,
            TransitionContext::ACTOR_CUSTOMER,
            42,
            self::OCCURRED_AT,
            31,
            'update_qty'
        );

        $recorded = null;
        $this->auditLogger->expects($this->once())
            ->method('info')
            ->willReturnCallback(function (string $message, array $record) use (&$recorded): void {
                $recorded = $record;
            });

        $this->observer->execute($this->observerFor($payload, 'salesproposal_modification_blocked'));

        $this->assertSame('blocked', $recorded['result']);
        $this->assertSame('update_qty', $recorded['what']['operation']);
    }

    /**
     * ADR-007, the load-bearing one: an unwritable audit log degrades observability, not the business.
     * The observer swallows the failure, reports it to the *operational* channel, and lets the
     * transition that already committed stand.
     */
    public function testAFailingAuditWriteIsReportedButNeverRethrown(): void
    {
        $this->auditLogger->method('info')->willThrowException(new \RuntimeException('disk full'));

        $reported = [];
        $this->logger->expects($this->once())
            ->method('error')
            ->willReturnCallback(function (string $message, array $context) use (&$reported): void {
                $reported = [$message, $context];
            });

        $payload = new ProposalEnabledPayload(
            7,
            TransitionContext::ACTOR_CUSTOMER,
            42,
            self::OCCURRED_AT,
            31,
            ProposalInterface::STATUS_OPEN
        );

        // No expectException: not throwing is the whole assertion.
        $this->observer->execute($this->observerFor($payload, 'salesproposal_enabled'));

        $this->assertSame('Sales proposal audit line could not be written.', $reported[0]);
        $this->assertSame('salesproposal_enabled', $reported[1]['event']);
        $this->assertInstanceOf(\RuntimeException::class, $reported[1]['exception']);
    }

    /**
     * An event dispatched without a typed payload is a programming error, and it is reported as one —
     * but it still must not take the transition down.
     */
    public function testAnEventWithoutATypedPayloadIsReportedAndSwallowed(): void
    {
        $this->auditLogger->expects($this->never())->method('info');
        $this->logger->expects($this->once())->method('error');

        $this->observer->execute($this->observerFor(null, 'salesproposal_enabled'));
    }

    /**
     * An observer carrying the given payload under the 'payload' key, as the state machine dispatches it.
     */
    private function observerFor(?AbstractProposalEventPayload $payload, string $eventName): Observer
    {
        $event = $this->createMock(Event::class);
        $event->method('getData')->with('payload')->willReturn($payload);
        $event->method('getName')->willReturn($eventName);

        $observer = $this->createMock(Observer::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}
