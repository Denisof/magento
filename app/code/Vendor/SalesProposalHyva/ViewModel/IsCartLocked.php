<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\ViewModel;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Vendor\SalesProposalHyva\Model\CartLockStatus;

/**
 * Backs the locked-cart banner on the cart page.
 *
 * A thin delegate over CartLockStatus — the single read-side projection of the lock — plus URL
 * building for the banner's link back to the proposal detail view. No lock decision is made here
 * and none in the template: when the cart is not locked every getter answers a safe empty value and
 * the banner renders nothing.
 */
class IsCartLocked implements ArgumentInterface
{
    /**
     * @param CartLockStatus $cartLockStatus
     * @param UrlInterface $url
     */
    public function __construct(
        private readonly CartLockStatus $cartLockStatus,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * Whether the current cart is a locked, materialized proposal cart.
     *
     * @return bool
     */
    public function isLocked(): bool
    {
        return $this->cartLockStatus->isLocked();
    }

    /**
     * Identifier of the locking proposal, or null when the cart is not locked.
     *
     * @return int|null
     */
    public function getProposalId(): ?int
    {
        $proposal = $this->cartLockStatus->getLockingProposal();

        return $proposal !== null ? (int) $proposal->getEntityId() : null;
    }

    /**
     * Name of the locking proposal, or an empty string when the cart is not locked.
     *
     * @return string
     */
    public function getProposalName(): string
    {
        $proposal = $this->cartLockStatus->getLockingProposal();

        return $proposal !== null ? (string) $proposal->getName() : '';
    }

    /**
     * Detail-view URL of the locking proposal, or an empty string when the cart is not locked.
     *
     * @return string
     */
    public function getProposalUrl(): string
    {
        $proposalId = $this->getProposalId();

        return $proposalId !== null
            ? $this->url->getUrl('salesproposal/proposal/view', ['proposal_id' => $proposalId])
            : '';
    }
}
