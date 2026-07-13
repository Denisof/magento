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
 * ProposalRepositoryInterface::getByQuoteId(), locked iff the linked proposal is `activated` — in
 * ONE place, so the lock banner ViewModel and the customer-data section are thin delegates and no
 * template or second class ever re-states the rule. Enforcement stays server-side in the guard;
 * everything read from here is UX courtesy.
 *
 * The quote id is read from the session without loading (or worse, creating) a quote; the derived
 * answer is cached for the request on top of the repository's identity map, so the header badge,
 * the banner and the section source share one lookup.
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
     * Derive the answer: session quote id -> proposal linkage -> activated status locks.
     *
     * @return ProposalInterface|null
     */
    private function resolve(): ?ProposalInterface
    {
        $quoteId = (int) $this->checkoutSession->getQuoteId();
        if ($quoteId === 0) {
            return null;
        }

        $proposal = $this->proposalRepository->getByQuoteId($quoteId);
        if ($proposal === null || $proposal->getStatus() !== ProposalInterface::STATUS_ACTIVATED) {
            return null;
        }

        return $proposal;
    }
}
