<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The single read-side projection of the cart lock for the storefront.
 *
 * CartLockGuardInterface is the enforcement decision point, but it only offers the throwing
 * assertMutable(); the presentation needs the same answer as a question. This class derives it
 * exactly the way the guard does — the session quote's id keyed into
 * ProposalRepositoryInterface::getByQuoteId(), locked iff the linked proposal is `enabled` or
 * `accepted` (ADR-015 as amended) — in
 * ONE place, so the lock banner ViewModel and the customer-data section are thin delegates and no
 * template or second class ever re-states the rule. Enforcement stays server-side in the guard;
 * everything read from here is UX courtesy.
 *
 * The quote is resolved via CheckoutSession::getQuote() — the same call core's own
 * Magento\Checkout\CustomerData\Cart section makes — not getQuoteId(), which only reads whatever the
 * session already happens to hold and returns 0 until something else in the request has resolved a
 * quote first; that made this class's answer depend on which customer-data section ran first in the
 * same batched request. getQuote() lazily resolves (and, for a guest/customer with no cart yet,
 * creates) the active quote deterministically, exactly once per request thanks to the cache below, so
 * the header badge, the banner and the section source share one lookup and always agree.
 */
class CartLockStatus
{
    /**
     * Request-scope cache of the derived answer; false = not yet resolved.
     */
    private ProposalInterface|null|false $lockingProposal = false;

    /**
     * @param CheckoutSession $checkoutSession
     * @param ProposalRepositoryInterface $proposalRepository
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly ProposalRepositoryInterface $proposalRepository
    ) {
    }

    /**
     * The proposal locking the session's current cart, or null when the cart is not locked.
     *
     * @return ProposalInterface|null
     */
    public function getLockingProposal(): ?ProposalInterface
    {
        if ($this->lockingProposal === false) {
            $this->lockingProposal = $this->resolve();
        }

        return $this->lockingProposal;
    }

    /**
     * Whether the session's current cart is a materialized, still-locked proposal cart.
     *
     * @return bool
     */
    public function isLocked(): bool
    {
        return $this->getLockingProposal() !== null;
    }

    /**
     * Derive the answer: session quote id -> proposal linkage -> post-acceptance status locks.
     *
     * @return ProposalInterface|null
     */
    private function resolve(): ?ProposalInterface
    {
        $quoteId = (int) $this->checkoutSession->getQuote()->getId();
        if ($quoteId === 0) {
            return null;
        }

        $proposal = $this->proposalRepository->getByQuoteId($quoteId);
        // Set membership mirrors CartLockGuard (ADR-015 as amended): the session quote here is by
        // definition the ACTIVE one, so in practice it belongs to an `enabled` proposal — but the
        // lock signal must never disagree with the guard about what is locked.
        $lockedStatuses = [ProposalInterface::STATUS_ENABLED, ProposalInterface::STATUS_ACCEPTED];
        if ($proposal === null || !in_array($proposal->getStatus(), $lockedStatuses, true)) {
            return null;
        }

        return $proposal;
    }
}
