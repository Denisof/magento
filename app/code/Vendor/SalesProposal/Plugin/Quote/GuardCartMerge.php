<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Quote;

use Magento\Quote\Model\Quote;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The merge choke point: no quote merges INTO a locked cart, whoever asks (row 8, ddd-02 bolt 011).
 *
 * Quote::merge() rewrites the target's item list from the source — on a locked cart that is guest
 * items and coupons leaking into a negotiated composition. The guard protects the TARGET ($subject,
 * the quote merge is called on); the source is only read by core's merge semantics and needs no
 * guard. The login flow never reaches this plugin — Observer\SkipMergeIntoLockedQuote skips the merge
 * before core calls it, because at login the right refusal is a skipped merge, not an exception in
 * the customer's face. Here, for every other caller — imports, custom code, another area — the
 * exception form is correct: a programmatic merge into a locked quote must fail loudly.
 *
 * Stateless, delegate-only: the lock decision lives entirely in the guard.
 */
class GuardCartMerge
{
    /**
     * @param CartLockGuardInterface $guard
     */
    public function __construct(
        private CartLockGuardInterface $guard
    ) {
    }

    /**
     * Refuse merging any quote into a locked cart before core touches the target's items.
     *
     * @param Quote $subject The merge target — the quote whose composition would change.
     * @param Quote $quote The merge source, passed through unchanged.
     * @return array{0: Quote}
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeMerge(Quote $subject, Quote $quote): array
    {
        $this->guard->assertMutable((int)$subject->getId(), CartLockOperation::CART_MERGE);

        return [$quote];
    }
}
