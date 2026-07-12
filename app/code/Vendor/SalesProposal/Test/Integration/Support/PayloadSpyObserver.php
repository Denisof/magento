<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;

/**
 * A real observer that records every sales proposal event it is handed.
 *
 * Registered through the framework's own event configuration and invoked by the real event manager, so
 * what it records is what any production observer would have received: the event name Magento resolved,
 * and the object under the 'payload' key.
 */
class PayloadSpyObserver implements ObserverInterface
{
    /**
     * Every dispatch this spy saw, in order: ['event' => string, 'payload' => mixed].
     *
     * @var array<int, array{event: string, payload: mixed}>
     */
    private array $dispatches = [];

    /**
     * Record the dispatch.
     */
    public function execute(Observer $observer): void
    {
        $this->dispatches[] = [
            'event' => (string)$observer->getEvent()->getName(),
            'payload' => $observer->getEvent()->getData('payload'),
        ];
    }

    /**
     * Get every dispatch this spy saw.
     *
     * @return array<int, array{event: string, payload: mixed}>
     */
    public function getDispatches(): array
    {
        return $this->dispatches;
    }

    /**
     * Get the payloads dispatched under the given event name.
     *
     * @return AbstractProposalEventPayload[]
     */
    public function getPayloadsFor(string $eventName): array
    {
        $payloads = [];
        foreach ($this->dispatches as $dispatch) {
            if ($dispatch['event'] === $eventName && $dispatch['payload'] instanceof AbstractProposalEventPayload) {
                $payloads[] = $dispatch['payload'];
            }
        }

        return $payloads;
    }

    /**
     * How many times the given event was dispatched.
     */
    public function countFor(string $eventName): int
    {
        return count(array_filter(
            $this->dispatches,
            static fn (array $dispatch): bool => $dispatch['event'] === $eventName
        ));
    }

    /**
     * The event names this spy saw, in dispatch order.
     *
     * @return string[]
     */
    public function getEventNames(): array
    {
        return array_map(static fn (array $dispatch): string => $dispatch['event'], $this->dispatches);
    }

    /**
     * The proposal ids the given event was dispatched for, in dispatch order.
     *
     * @return int[]
     */
    public function getProposalIdsFor(string $eventName): array
    {
        return array_map(
            static fn (AbstractProposalEventPayload $payload): int => $payload->getProposalId(),
            $this->getPayloadsFor($eventName)
        );
    }
}
