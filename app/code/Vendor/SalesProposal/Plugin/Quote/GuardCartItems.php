<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Quote;

use Magento\Quote\Api\CartItemRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The API cart-item choke point: save and delete on the shared cart-item contract (rows 1-2).
 *
 * Every REST cart-item route — customer, admin, integration, and guest via
 * GuestCartItemRepository's delegation — binds to CartItemRepositoryInterface, so one before-plugin on
 * the interface covers them all rather than one per route. It is load-bearing beyond immutability:
 * an ordinary qty update through save() carries no custom_price, and core's Quote\Item\Updater drops
 * the negotiated price the instant it sees a qty move without one — refusing the call before core runs
 * is what keeps the negotiated price intact.
 *
 * Stateless, delegate-only: the lock decision lives entirely in the guard.
 */
class GuardCartItems
{
    /**
     * @param CartLockGuardInterface $guard
     */
    public function __construct(
        private CartLockGuardInterface $guard
    ) {
    }

    /**
     * Refuse an add or update on a locked cart before core persists the item.
     *
     * @param CartItemRepositoryInterface $subject
     * @param CartItemInterface $cartItem
     * @return array{0: CartItemInterface}
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeSave(CartItemRepositoryInterface $subject, CartItemInterface $cartItem): array
    {
        $this->guard->assertMutable((int)$cartItem->getQuoteId(), CartLockOperation::CART_ITEM_SAVE);

        return [$cartItem];
    }

    /**
     * Refuse a delete on a locked cart before core removes the item.
     *
     * @param CartItemRepositoryInterface $subject
     * @param int $cartId
     * @param int $itemId
     * @return array{0: int, 1: int}
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeDeleteById(CartItemRepositoryInterface $subject, int $cartId, int $itemId): array
    {
        $this->guard->assertMutable($cartId, CartLockOperation::CART_ITEM_DELETE);

        return [$cartId, $itemId];
    }
}
