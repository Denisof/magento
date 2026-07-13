<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Webapi\Rest\Response;

/**
 * The two reactions to one refusal, behind a single call so the edge plugin stays a three-line delegate.
 *
 * Core sets no Retry-After header on the 429 and writes no audit record for it; this adds both. It is
 * the cross-cutting "what to do when a module route is throttled" decision, kept in one place per the
 * project's plugin rule.
 */
class ThrottleResponder
{
    /**
     * @param Response $response The shared request-scoped response core renders the 429 onto.
     * @param RetryAfterCalculator $calculator
     * @param ProposalLimitConfigManager $config
     * @param DateTime $dateTime
     * @param ThrottleAuditor $auditor
     */
    public function __construct(
        private readonly Response $response,
        private readonly RetryAfterCalculator $calculator,
        private readonly ProposalLimitConfigManager $config,
        private readonly DateTime $dateTime,
        private readonly ThrottleAuditor $auditor
    ) {
    }

    /**
     * React to a throttled module request: set Retry-After, then record the (sampled) audit line.
     *
     * @param string $typeId
     * @param string $endpoint The matched route path, carried through to the audit line's `what.endpoint`.
     * @return void
     */
    public function onThrottled(string $typeId, string $endpoint): void
    {
        $this->addRetryAfterHeader();
        $this->auditor->record($typeId, $endpoint);
    }

    /**
     * Set Retry-After to the seconds until the current window slot ends.
     *
     * Best-effort: an unreadable (non-positive) period yields no header rather than a wrong or crashing
     * one — the 429 must never be masked by the attempt to annotate it.
     */
    private function addRetryAfterHeader(): void
    {
        $period = $this->config->getPeriod();
        if ($period <= 0) {
            return;
        }

        $seconds = $this->calculator->secondsUntilSlotEnd($period, $this->dateTime->gmtTimestamp());
        $this->response->setHeader('Retry-After', (string)$seconds, true);
    }
}
