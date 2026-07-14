<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Order\OrderRelinker;
use Vendor\SalesProposal\Model\Proposal\StateMachine;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Closes the proposal lifecycle the moment an order is placed from its materialized quote (story 005).
 *
 * Subscribed to checkout_submit_all_after, which core dispatches AFTER the order transaction has
 * committed and the quote has been deactivated (QuoteManagement::placeOrder, QuoteManagement.php:473)
 * — so an observer that hears it can trust the order row, and the ADR-007 ordering (announce only
 * committed facts) is inherited from core rather than re-implemented. Storefront and REST checkout
 * both funnel through placeOrder; Multishipping dispatches the same event with an `orders` ARRAY
 * (Multishipping.php:867), so the payload is read defensively in both shapes.
 *
 * The observer decides nothing about the lifecycle: it resolves the proposal by the quote's id — one
 * indexed, request-cached lookup, and the negative answer is cached too, so the vast majority of
 * orders (never negotiated) pay almost nothing — and hands the close to the StateMachine, the sole
 * status writer. The machine validates enabled -> ordered, stamps order_id from the context, saves,
 * dispatches salesproposal_ordered exactly once, and the audit observer writes the line. Nothing here
 * writes a status field or dispatches a lifecycle event.
 *
 * The actor is the proposal's own customer, not a resolved UserContextInterface (ADR-010's
 * named-entry-point pattern, like the cron's TransitionContext::system('cron')): checkout fires this
 * event in whatever context placed the order, and the one identity that is always present and always
 * right is the customer the offer was addressed to — the only person the cart lock guard admits to
 * this checkout in the first place.
 *
 * An ALREADY-ordered proposal is not a replay anomaly anymore (bolt 024): it is either the
 * at-least-once redelivery of the same order — the relinker's silent no-op — or the payment-retry
 * flow, where core restoreQuote()d the cart after a failed payment and the retried checkout produced
 * a NEW order; the relinker then moves order_id to the order that actually succeeded, with one
 * audited salesproposal_ordered carrying both ids. The state machine is not involved: a re-link is a
 * linkage write, not a transition, and ordered -> ordered stays illegal (ADR-008).
 *
 * WHY NOTHING IS EVER RETHROWN: by the time this event fires, payment is captured and the order is
 * committed. An exception here would put an error page over a SUCCESSFUL purchase. So every failure
 * is terminally handled at this outermost boundary: logged to the operational channel with the full
 * context (proposal, order, quote, exception), never re-wrapped, never swallowed silently. A
 * genuinely failed close or re-link is an anomaly an operator can find and finish by the ids in the
 * log line.
 */
class OrderPlacedObserver implements ObserverInterface
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param StateMachine $stateMachine
     * @param OrderRelinker $orderRelinker
     * @param LoggerInterface $logger
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private StateMachine $stateMachine,
        private OrderRelinker $orderRelinker,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Close the proposal behind every order this checkout submitted, if any order had one.
     */
    public function execute(Observer $observer): void
    {
        foreach ($this->ordersOf($observer) as $order) {
            $this->close($order);
        }
    }

    /**
     * The order(s) the event carries, whichever shape dispatched it.
     *
     * QuoteManagement::placeOrder sends a single `order`; Multishipping sends an `orders` array. An
     * unexpected payload yields an empty list rather than a fatal — this observer runs on EVERY
     * checkout in the store, and a malformed third-party dispatch must not break one.
     *
     * @return OrderInterface[]
     */
    private function ordersOf(Observer $observer): array
    {
        $event = $observer->getEvent();

        $orders = $event->getData('orders');
        if (is_array($orders)) {
            return array_values(array_filter(
                $orders,
                static fn (mixed $order): bool => $order instanceof OrderInterface
            ));
        }

        $order = $event->getData('order');

        return $order instanceof OrderInterface ? [$order] : [];
    }

    /**
     * Move the order's proposal to ordered — or establish, at the cost of one cached indexed query,
     * that the order never had one and leave normal checkout entirely alone.
     */
    private function close(OrderInterface $order): void
    {
        $quoteId = $order->getQuoteId();
        if ($quoteId === null) {
            return;
        }

        $proposal = $this->proposalRepository->getByQuoteId((int)$quoteId);
        if ($proposal === null) {
            return;
        }

        // The payment-retry window (bolt 024, defect B-1): an already-ordered proposal seeing a NEW
        // order means the first payment failed, core restoreQuote()d the cart, and the retry
        // succeeded — the link follows the money through the relinker (a validated linkage write,
        // not a transition; ordered -> ordered stays illegal, ADR-008). A replayed event with the
        // SAME order id is the relinker's silent no-op — no more error log crying wolf on
        // at-least-once delivery.
        if ($proposal->getStatus() === ProposalInterface::STATUS_ORDERED) {
            try {
                $this->orderRelinker->relink($proposal, $order);
            } catch (\Throwable $e) {
                $this->logger->error(
                    'Sales proposal could not be re-linked after a retried order placement',
                    [
                        'proposal_id' => (int)$proposal->getEntityId(),
                        'order_id' => (int)$order->getEntityId(),
                        'quote_id' => (int)$quoteId,
                        'exception' => $e,
                    ]
                );
            }

            return;
        }

        try {
            $this->stateMachine->transition(
                $proposal,
                ProposalInterface::STATUS_ORDERED,
                TransitionContext::customer(
                    $proposal->getCustomerId(),
                    [TransitionContext::META_ORDER_ID => (int)$order->getEntityId()]
                )
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Sales proposal could not be closed after order placement',
                [
                    'proposal_id' => (int)$proposal->getEntityId(),
                    'proposal_status' => $proposal->getStatus(),
                    'order_id' => (int)$order->getEntityId(),
                    'quote_id' => (int)$quoteId,
                    'exception' => $e,
                ]
            );
        }
    }
}
