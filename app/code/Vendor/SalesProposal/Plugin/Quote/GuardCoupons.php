<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Quote;

use Magento\Quote\Api\CouponManagementInterface;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The API coupon choke point: set and remove on the shared coupon contract (rows 3-4).
 *
 * A coupon changes the offer just as an item does, so it is refused on a locked cart. Every coupon
 * route — customer, admin, integration, and guest via GuestCouponManagement's delegation — binds to
 * CouponManagementInterface, so one before-plugin covers them all. remove() is guarded too: the lock
 * precedes core's own "is there a coupon to remove?" check, so a remove on a locked cart is refused
 * whether or not it carries a coupon.
 *
 * Stateless, delegate-only.
 */
class GuardCoupons
{
    /**
     * @param CartLockGuardInterface $guard
     */
    public function __construct(
        private CartLockGuardInterface $guard
    ) {
    }

    /**
     * Refuse applying a coupon to a locked cart before core sets it.
     *
     * @param CouponManagementInterface $subject
     * @param int $cartId
     * @param string $couponCode
     * @return array{0: int, 1: string}
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeSet(CouponManagementInterface $subject, int $cartId, string $couponCode): array
    {
        $this->guard->assertMutable($cartId, CartLockOperation::COUPON_SET);

        return [$cartId, $couponCode];
    }

    /**
     * Refuse removing a coupon from a locked cart before core clears it.
     *
     * @param CouponManagementInterface $subject
     * @param int $cartId
     * @return array{0: int}
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeRemove(CouponManagementInterface $subject, int $cartId): array
    {
        $this->guard->assertMutable($cartId, CartLockOperation::COUPON_REMOVE);

        return [$cartId];
    }
}
