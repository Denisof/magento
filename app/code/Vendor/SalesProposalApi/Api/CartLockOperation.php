<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

/**
 * The closed vocabulary of mutations the cart lock guard can refuse.
 *
 * Each seam passes its own constant; the guard turns the constant into the actionable customer
 * message and writes it verbatim into the compliance audit line's "what". The vocabulary is a fixed
 * enum defined here, NEVER request input: the operation string lands in a compliance log, and an
 * unbounded caller-controlled field in a compliance log is wrong even when the formatter escapes it
 * (story 003 security AC). It lives in the Api module because the domain plugins pass these values and
 * the guard interface is defined here — one vocabulary shared by both sides of the seam.
 *
 * @api
 */
final class CartLockOperation
{
    /**
     * Adding or updating a line item through the API cart-item repository (POST/PUT .../items).
     */
    public const CART_ITEM_SAVE = 'cart_item_save';

    /**
     * Removing a line item through the API cart-item repository (DELETE .../items/:itemId).
     */
    public const CART_ITEM_DELETE = 'cart_item_delete';

    /**
     * Applying a coupon through the API coupon management contract.
     */
    public const COUPON_SET = 'coupon_set';

    /**
     * Removing a coupon through the API coupon management contract.
     */
    public const COUPON_REMOVE = 'coupon_remove';

    /**
     * Adding a product through the storefront cart (cart page, minicart, add-to-cart controllers).
     */
    public const STOREFRONT_ADD = 'storefront_add';

    /**
     * Changing a line item — quantity or options — through the storefront cart.
     */
    public const STOREFRONT_UPDATE = 'storefront_update';

    /**
     * Removing a line item through the storefront cart (cart page, minicart).
     */
    public const STOREFRONT_REMOVE = 'storefront_remove';
}
