<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Audit\AuditRecordBuilder;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;

/**
 * Writes one audit line for every proposal action — and for every action the domain refused.
 *
 * Subscribed in events.xml to all seven salesproposal_* events. The domain emits; the audit listens.
 * Adding an eighth event means one line of XML, not another observer.
 *
 * Fail-soft (ADR-007): a logging failure is reported to the operational logger and swallowed. A
 * customer must not be blocked from activating a proposal they legitimately own because the log
 * partition is full. This is a deliberate trade-off, and it is the wrong one for a regulated
 * financial ledger — where "no record" must mean "did not happen". That inversion is the single
 * `throw` this catch block currently omits.
 */
class AuditTrailObserver implements ObserverInterface
{
    /**
     * @param AuditRecordBuilder $recordBuilder
     * @param LoggerInterface $auditLogger The dedicated audit channel (di.xml virtualType).
     * @param LoggerInterface $logger The operational channel, where audit failures are reported.
     */
    public function __construct(
        private AuditRecordBuilder $recordBuilder,
        private LoggerInterface $auditLogger,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Record the action the event describes.
     *
     * @param Observer $observer Carries the typed payload under the 'payload' key.
     */
    public function execute(Observer $observer): void
    {
        $payload = $observer->getEvent()->getData('payload');

        try {
            if (!$payload instanceof AbstractProposalEventPayload) {
                throw new \InvalidArgumentException(
                    'A sales proposal event was dispatched without a typed payload.'
                );
            }

            // Context array, never an interpolated string: the formatter serializes the context, and
            // an interpolated message would put user input in a place json_encode never escapes.
            $this->auditLogger->info('audit', $this->recordBuilder->build($payload, $this->resultOf($payload)));
        } catch (\Throwable $e) {
            $this->logger->error(
                'Sales proposal audit line could not be written.',
                ['event' => $observer->getEvent()->getName(), 'exception' => $e]
            );
        }
    }

    /**
     * A blocked modification is an audit record too — it is simply one whose result is 'blocked'.
     */
    private function resultOf(AbstractProposalEventPayload $payload): string
    {
        return $payload->getEventName() === ProposalModificationBlockedPayload::EVENT_NAME
            ? AuditRecordBuilder::RESULT_BLOCKED
            : AuditRecordBuilder::RESULT_SUCCESS;
    }
}
