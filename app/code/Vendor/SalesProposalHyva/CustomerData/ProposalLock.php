<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\CustomerData;

use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Framework\UrlInterface;
use Vendor\SalesProposalHyva\Model\CartLockStatus;

/**
 * Customer-section source feeding the minicart lock badge (section `salesproposal-lock`).
 *
 * The header is served from full page cache, so the badge cannot be server-rendered per customer;
 * it reads this private-content payload instead, which sections.xml invalidates on the enable route
 * (and which refreshes with the cart section when the lock is released by order placement). A thin
 * delegate over CartLockStatus, the single read-side projection of the lock.
 */
class ProposalLock implements SectionSourceInterface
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
     * The lock payload for the badge: locked flag plus the proposal's id and detail URL.
     *
     * @return array{is_locked: bool, proposal_id: int|null, proposal_url: string|null}
     */
    public function getSectionData(): array
    {
        $proposal = $this->cartLockStatus->getLockingProposal();
        if ($proposal === null) {
            return ['is_locked' => false, 'proposal_id' => null, 'proposal_url' => null];
        }

        $proposalId = (int) $proposal->getEntityId();

        return [
            'is_locked' => true,
            'proposal_id' => $proposalId,
            'proposal_url' => $this->url->getUrl(
                'salesproposal/proposal/view',
                ['proposal_id' => $proposalId]
            ),
        ];
    }
}
