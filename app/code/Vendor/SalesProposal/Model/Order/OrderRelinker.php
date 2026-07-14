<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Order;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Event\ProposalOrderedPayload;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Moves an ordered proposal's link to the order that actually succeeded (bolt 024, defect B-1).
 *
 * The payment-retry window: an order is placed (enabled -> ordered, order_id stamped), the payment
 * FAILS, core's Checkout\Session::restoreQuote() reactivates the materialized quote, and the retried
 * checkout produces a NEW order from the same cart. The state machine rightly refuses
 * ordered -> ordered (ADR-008: no self-transitions) — but the link must still follow the money, or
 * order_id keeps pointing at the dead first order and the audit trail lies.
 *
 * A re-link is deliberately NOT a transition: the status does not change, so the state machine — the
 * sole status writer — is not involved, and no rule of ADR-008 is bent. What it IS: a validated
 * write of the linkage the repository owns (the order must come from this proposal's own
 * materialized quote), one salesproposal_ordered dispatch whose payload names BOTH orders
 * (previous_order_id), and therefore exactly one audit line carrying who/what/when/old/new.
 *
 * Replay of the SAME order id — at-least-once event delivery — is a silent idempotent no-op:
 * nothing changed, so nothing is written, dispatched, audited, or (unlike before this bolt) logged
 * as an error.
 */
class OrderRelinker
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private ManagerInterface $eventManager,
        private DateTime $dateTime,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Re-point the ordered proposal at the given order, or establish there is nothing to do.
     *
     * The caller (the order-placed observer) guarantees the proposal is `ordered` and that the order
     * was placed from the proposal's materialized quote; the quote linkage is re-validated here
     * anyway, because a wrong re-link rewrites financial history and "the caller checked" is not an
     * argument the audit trail can make.
     */
    public function relink(ProposalInterface $proposal, OrderInterface $order): void
    {
        $newOrderId = (int)$order->getEntityId();
        $previousOrderId = $proposal->getOrderId();

        if ($previousOrderId !== null && (int)$previousOrderId === $newOrderId) {
            // The at-least-once replay: already linked to exactly this order. Silence is correct —
            // an error log here (the pre-bolt-024 behavior) cried wolf on every redelivery.
            return;
        }

        if ((int)$order->getQuoteId() !== (int)$proposal->getMaterializedQuoteId()) {
            $this->logger->error(
                'Sales proposal re-link refused: the order does not come from the proposal\'s cart',
                [
                    'proposal_id' => (int)$proposal->getEntityId(),
                    'proposal_quote_id' => $proposal->getMaterializedQuoteId(),
                    'order_id' => $newOrderId,
                    'order_quote_id' => (int)$order->getQuoteId(),
                ]
            );

            return;
        }

        $proposal->setOrderId($newOrderId);
        $this->proposalRepository->save($proposal);

        // One dispatch, after the save (ADR-007): the payload carries both order ids, so the audit
        // observer's single line records the whole re-link — who, what, when, from which dead order
        // to which real one.
        $now = (new \DateTimeImmutable((string)$this->dateTime->gmtDate(), new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
        $this->eventManager->dispatch(
            ProposalOrderedPayload::EVENT_NAME,
            [
                'payload' => new ProposalOrderedPayload(
                    (int)$proposal->getEntityId(),
                    TransitionContext::ACTOR_CUSTOMER,
                    $proposal->getCustomerId(),
                    $now,
                    $proposal->getMaterializedQuoteId(),
                    $newOrderId,
                    $previousOrderId !== null ? (int)$previousOrderId : null
                ),
            ]
        );
    }
}
