<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\AdminOrder;

use Magento\Quote\Model\Quote\Item;
use Magento\Sales\Model\AdminOrder\Create;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The admin plane: the customer's locked active cart cannot be edited from order create (rows 10-12).
 *
 * AdminOrder\Create composes the admin's order on a FRESH working quote, so ordering for the customer
 * is never this plugin's business. What it guards are the three sidebar verbs that write into the
 * customer's REAL active cart: move-into-cart, remove-from-cart, and empty-cart. Each before-method
 * routes on core's own trigger condition — is the customer cart addressed at all? — and delegates the
 * lock decision to the guard; reading the cart (rendering the sidebar) is deliberately not plugged,
 * because a page that cannot render is an over-block.
 *
 * Two flows are covered transitively: applySidebarData's 'remove' key dispatches to removeItem() on
 * the interceptor, and removeTransferredItems() at order submit removes pulled-in items through
 * removeItem(..., 'cart') inside core's own catch-and-log — so an order built from a locked cart's
 * items still places, and the locked cart keeps its items: the pull degrades to a copy.
 *
 * Stateless, delegate-only, never mutates $subject.
 */
class GuardCustomerCart
{
    /**
     * @param CartLockGuardInterface $guard
     */
    public function __construct(
        private CartLockGuardInterface $guard
    ) {
    }

    /**
     * Refuse moving an item into a locked customer cart; other destinations pass untouched.
     *
     * The argument types mirror what core's untyped signature actually receives: posted ids and
     * quantities arrive as strings, programmatic callers pass ints, floats and loaded items.
     *
     * @param Create $subject
     * @param int|string|Item $item
     * @param string|null $moveTo Destination the sidebar posted, e.g. 'order', 'cart', 'wishlist_2'.
     * @param int|float|string|null $qty
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeMoveQuoteItem(
        Create $subject,
        int|string|Item $item,
        ?string $moveTo,
        int|float|string|null $qty
    ): void {
        if (explode('_', (string)$moveTo)[0] === 'cart') {
            $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_ADD);
        }
    }

    /**
     * Refuse removing an item from a locked customer cart; other sources pass untouched.
     *
     * @param Create $subject
     * @param int|string $itemId
     * @param string|null $from Source list the sidebar posted: 'quote', 'cart', 'wishlist', 'compared'.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeRemoveItem(Create $subject, int|string $itemId, ?string $from): void
    {
        if ($from === 'cart') {
            $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_REMOVE);
        }
    }

    /**
     * Refuse the Clear Shopping Cart action on a locked customer cart; all other sidebar data passes.
     *
     * @param Create $subject
     * @param array<string, mixed> $data
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeApplySidebarData(Create $subject, array $data): void
    {
        if ((int)($data['empty_customer_cart'] ?? 0) === 1) {
            $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_EMPTY);
        }
    }

    /**
     * Read the id of the customer's active cart — the same read core performs right after.
     */
    private function customerCartId(Create $subject): int
    {
        return (int)$subject->getCustomerCart()->getId();
    }
}
