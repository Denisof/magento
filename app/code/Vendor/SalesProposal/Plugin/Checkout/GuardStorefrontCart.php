<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Checkout;

use Magento\Checkout\Model\Cart;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The storefront choke point: the door FR-7's seam list forgot (rows 5-7).
 *
 * The Luma/Hyva cart page and minicart do not use the API cart-item contract. Their controllers —
 * Cart\{Add, Addgroup, UpdatePost, Delete} and Sidebar\{RemoveItem, UpdateItemQty} — all funnel
 * through Checkout\Model\Cart::{addProduct, addProductsByIds, updateItems, updateItem, removeItem},
 * which mutate the quote directly. updateItem/updateItems reach Quote\Item\Updater and the same
 * custom_price wipe as the API seam, so covering only the repository would leave the storefront qty
 * box as a one-click price reset. A before-plugin on Checkout\Model\Cart is the storefront's choke
 * point; it is the same cart-item concern, one plane over.
 *
 * The methods take only $subject: the guard needs the quote id, read off the cart, and nothing from
 * the varied, untyped mutation arguments — the interceptor passes those to core unchanged. Stateless,
 * delegate-only.
 */
class GuardStorefrontCart
{
    /**
     * @param CartLockGuardInterface $guard
     */
    public function __construct(
        private CartLockGuardInterface $guard
    ) {
    }

    /**
     * Refuse adding a product to a locked cart.
     *
     * @param Cart $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeAddProduct(Cart $subject): void
    {
        $this->guard->assertMutable($this->quoteIdOf($subject), CartLockOperation::STOREFRONT_ADD);
    }

    /**
     * Refuse adding products by id to a locked cart.
     *
     * @param Cart $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeAddProductsByIds(Cart $subject): void
    {
        $this->guard->assertMutable($this->quoteIdOf($subject), CartLockOperation::STOREFRONT_ADD);
    }

    /**
     * Refuse a bulk item update on a locked cart (the cart page's Update Cart button, the minicart).
     *
     * @param Cart $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeUpdateItems(Cart $subject): void
    {
        $this->guard->assertMutable($this->quoteIdOf($subject), CartLockOperation::STOREFRONT_UPDATE);
    }

    /**
     * Refuse a single item update on a locked cart — the custom_price-wipe door, storefront side.
     *
     * @param Cart $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeUpdateItem(Cart $subject): void
    {
        $this->guard->assertMutable($this->quoteIdOf($subject), CartLockOperation::STOREFRONT_UPDATE);
    }

    /**
     * Refuse removing an item from a locked cart (cart page Delete, Sidebar\RemoveItem).
     *
     * @param Cart $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeRemoveItem(Cart $subject): void
    {
        $this->guard->assertMutable($this->quoteIdOf($subject), CartLockOperation::STOREFRONT_REMOVE);
    }

    /**
     * Read the id of the quote the cart operates on; 0 when the cart has never been saved.
     */
    private function quoteIdOf(Cart $subject): int
    {
        return (int)$subject->getQuote()->getId();
    }
}
