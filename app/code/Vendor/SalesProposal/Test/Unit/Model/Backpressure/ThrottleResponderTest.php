<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Backpressure;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Webapi\Rest\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager;
use Vendor\SalesProposal\Model\Backpressure\RetryAfterCalculator;
use Vendor\SalesProposal\Model\Backpressure\ThrottleAuditor;
use Vendor\SalesProposal\Model\Backpressure\ThrottleResponder;

/**
 * The two reactions to one refusal: the Retry-After header and the (sampled) audit line. The header is
 * best-effort — an unreadable window is skipped, never crashed on — but the audit always runs.
 */
class ThrottleResponderTest extends TestCase
{
    /**
     * @var Response&MockObject
     */
    private Response $response;

    /**
     * @var ProposalLimitConfigManager&MockObject
     */
    private ProposalLimitConfigManager $config;

    /**
     * @var DateTime&MockObject
     */
    private DateTime $dateTime;

    /**
     * @var ThrottleAuditor&MockObject
     */
    private ThrottleAuditor $auditor;

    private ThrottleResponder $responder;

    protected function setUp(): void
    {
        $this->response = $this->createMock(Response::class);
        $this->config = $this->createMock(ProposalLimitConfigManager::class);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->auditor = $this->createMock(ThrottleAuditor::class);

        $this->responder = new ThrottleResponder(
            $this->response,
            new RetryAfterCalculator(),
            $this->config,
            $this->dateTime,
            $this->auditor
        );
    }

    /**
     * The header is the seconds to the slot end, and the refusal is audited.
     */
    public function testHeaderIsSetToSecondsUntilSlotEndAndTheRefusalIsAudited(): void
    {
        $this->config->method('getPeriod')->willReturn(60);
        $this->dateTime->method('gmtTimestamp')->willReturn(25); // 25 % 60 == 25 -> 35 remain

        $this->response->expects(self::once())
            ->method('setHeader')
            ->with('Retry-After', '35', true);
        $this->auditor->expects(self::once())
            ->method('record')
            ->with('proposal-create', '/V1/sales-proposals');

        $this->responder->onThrottled('proposal-create', '/V1/sales-proposals');
    }

    /**
     * An unreadable (non-positive) window sets no header — the 429 must never be masked by the attempt
     * to annotate it — but the refusal is still audited.
     */
    public function testUnreadablePeriodSkipsTheHeaderButStillAudits(): void
    {
        $this->config->method('getPeriod')->willReturn(0);

        $this->response->expects(self::never())->method('setHeader');
        $this->auditor->expects(self::once())
            ->method('record')
            ->with('proposal-open', '/V1/sales-proposals/:id/open');

        $this->responder->onThrottled('proposal-open', '/V1/sales-proposals/:id/open');
    }
}
