<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;
use Vendor\SalesProposal\Model\Actor\BlockedAttemptActor;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The one place that decides whether a materialized quote may still be mutated (FR-16).
 *
 * Stateless by design: lock state is DERIVED on every call from the proposal's status, never stored
 * on the quote and never cached here. `enabled` or `accepted` locks (ADR-015 as amended); anything
 * else — no proposal, an `ordered` proposal whose transaction has completed, an unsaved cart — is
 * mutable. The single query the guard
 * issues, getByQuoteId(), is served from the repository's request-scope identity map (ADR-005), so an
 * ordinary cart pays one cached negative answer for the whole request and the guard needs no cache of
 * its own — nothing to invalidate, nothing to reset between requests.
 *
 * Every plugged seam delegates here in three lines or fewer; the decision, the block event and the
 * exception all live in this class, so a seam added by a later unit inherits them without repeating
 * them. The block is announced exactly once — here, immediately before the throw — which makes
 * "exactly once per block" structural rather than something every plugin must remember.
 */
class CartLockGuard implements CartLockGuardInterface
{
    /**
     * The statuses whose materialized cart refuses mutation — THE lock decision, in one place.
     *
     * `enabled` and `accepted` since the revision-2 split (ADR-015 as amended). `ordered` joined in
     * bolt 024 (defect B-1): core's Checkout\Session::restoreQuote() reactivates the materialized
     * quote after a FAILED payment so the customer can retry — and during that retry window the
     * negotiated composition must stay fixed exactly as before the first attempt. For the common
     * case — a consumed quote that is never restored — the entry is dead code by construction: the
     * guard only runs when an operation targets the quote, and operations only reach active carts.
     * That, not an activeness check, is the safety argument.
     *
     * Public so the storefront's read-side projection (SalesProposalUi CartLockStatus) derives its
     * answer from THIS list rather than duplicating it — the cross-cutting decision stays in one
     * service (project standard).
     */
    public const LOCKED_STATUSES = [
        ProposalInterface::STATUS_ENABLED,
        ProposalInterface::STATUS_ACCEPTED,
        ProposalInterface::STATUS_ORDERED,
    ];

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param BlockedAttemptActor $blockedAttemptActor
     * @param ManagerInterface $eventManager
     * @param DateTime $dateTime
     * @param LoggerInterface $logger Operational channel, for the fail-soft path only (ADR-007).
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private BlockedAttemptActor $blockedAttemptActor,
        private ManagerInterface $eventManager,
        private DateTime $dateTime,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function assertMutable(int $quoteId, string $operation): void
    {
        if ($quoteId === 0) {
            return;
        }

        // ADR-005: request-cached, negatives cached too. A NoSuchEntityException from the lookup is a
        // "no proposal" answer and already surfaces as null here; an infrastructure error is not a
        // "mutable" answer and must propagate, so it is deliberately not caught.
        //
        // Set membership, not equality (ADR-015 as amended, twice): an `accepted` proposal's kept,
        // inactive cart still holds the negotiated custom prices and will become the active cart
        // again on re-enable; an `ordered` proposal's cart can come BACK as the active cart when a
        // failed payment makes core restoreQuote() it for a retry — either way, a single storefront
        // qty change would wipe custom_price out of negotiated money. See LOCKED_STATUSES.
        $proposal = $this->proposalRepository->getByQuoteId($quoteId);
        if ($proposal === null || !in_array($proposal->getStatus(), self::LOCKED_STATUSES, true)) {
            return;
        }

        $this->recordBlock($proposal, $quoteId, $operation);

        throw new ProposalLockedException($this->message($operation, $proposal));
    }

    /**
     * Announce and audit the refusal, exactly once, without letting the audit fail the lock.
     *
     * The dispatch is wrapped: an observer or logging failure is reported on the operational channel
     * with its cause, then swallowed — the ProposalLockedException is thrown regardless (ADR-007,
     * inverted priority: the lock is the thing that must not fail). occurredAt is read once so the
     * event and its audit line cannot disagree about when.
     */
    private function recordBlock(ProposalInterface $proposal, int $quoteId, string $operation): void
    {
        try {
            $actor = $this->blockedAttemptActor->resolve();
            $this->eventManager->dispatch(
                ProposalModificationBlockedPayload::EVENT_NAME,
                [
                    'payload' => new ProposalModificationBlockedPayload(
                        (int)$proposal->getEntityId(),
                        $actor['type'],
                        $actor['id'],
                        $this->nowIso8601(),
                        $quoteId,
                        $operation
                    ),
                ]
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Failed to record a blocked sales proposal modification attempt.',
                [
                    'exception' => $e,
                    'proposal_id' => (int)$proposal->getEntityId(),
                    'quote_id' => $quoteId,
                    'operation' => $operation,
                ]
            );
        }
    }

    /**
     * Map the refused operation to an actionable customer message naming the proposal.
     *
     * The message tells the customer both what is fixed and what they can still do — place the order
     * as it stands, or ask the sales side for a revised proposal — so a locked cart is never a dead
     * end without an explanation.
     */
    private function message(string $operation, ProposalInterface $proposal): Phrase
    {
        $proposalId = (int)$proposal->getEntityId();

        return match ($operation) {
            CartLockOperation::CART_ITEM_SAVE,
            CartLockOperation::STOREFRONT_ADD,
            CartLockOperation::STOREFRONT_UPDATE => __(
                'The contents of this cart are fixed by sales proposal "%1" and cannot be added to or '
                . 'changed. Place the order as it stands, or ask your sales representative for a '
                . 'revised proposal.',
                $proposalId
            ),
            CartLockOperation::CART_ITEM_DELETE,
            CartLockOperation::STOREFRONT_REMOVE => __(
                'Items on this cart are fixed by sales proposal "%1" and cannot be removed. Place the '
                . 'order as it stands, or ask your sales representative for a revised proposal.',
                $proposalId
            ),
            CartLockOperation::COUPON_SET => __(
                'A coupon cannot be applied to this cart: its prices are fixed by sales proposal "%1". '
                . 'Ask your sales representative to adjust the proposal instead.',
                $proposalId
            ),
            CartLockOperation::COUPON_REMOVE => __(
                'The coupon on this cart cannot be changed: its prices are fixed by sales proposal '
                . '"%1". Ask your sales representative to adjust the proposal instead.',
                $proposalId
            ),
            CartLockOperation::CART_MERGE => __(
                'Another cart cannot be combined into this one: its contents are fixed by sales '
                . 'proposal "%1". Place the order as it stands, or ask your sales representative for '
                . 'a revised proposal.',
                $proposalId
            ),
            CartLockOperation::ADMIN_CART_ADD,
            CartLockOperation::ADMIN_CART_REMOVE,
            CartLockOperation::ADMIN_CART_EMPTY => __(
                'This customer\'s cart is fixed by sales proposal "%1" and cannot be edited. Revise '
                . 'the proposal to change what it offers.',
                $proposalId
            ),
            default => __(
                'This cart is fixed by sales proposal "%1" and cannot be changed. Place the order as '
                . 'it stands, or ask your sales representative for a revised proposal.',
                $proposalId
            ),
        };
    }

    /**
     * Get the current moment as ISO 8601 UTC, from Magento's injected clock.
     */
    private function nowIso8601(): string
    {
        return (new \DateTimeImmutable((string)$this->dateTime->gmtDate(), new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
    }
}
