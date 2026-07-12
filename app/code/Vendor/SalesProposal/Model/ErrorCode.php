<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

/**
 * The module's public error vocabulary (ADR-011).
 *
 * A message is translated and may be reworded by a merchant; a code is part of the contract. Clients
 * build retry and error-handling logic on these strings, so they are treated as public API: codes are
 * additive-only, and renaming one is a breaking change that no test in this repository will catch.
 *
 * Kept in one class rather than scattered across the throwers, so the whole vocabulary can be read at
 * once and documented in API_DOCUMENTATION.md without archaeology.
 */
final class ErrorCode
{
    /**#@+
     * Bad input: the caller sent something the domain cannot accept (400 at the edge).
     */
    public const CUSTOMER_NOT_FOUND = 'customer_not_found';
    public const STORE_NOT_FOUND = 'store_not_found';
    public const SKU_NOT_FOUND = 'sku_not_found';
    public const QTY_NOT_POSITIVE = 'qty_not_positive';
    public const PRICE_NEGATIVE = 'price_negative';
    public const EXPIRY_IN_PAST = 'expiry_in_past';
    public const FEE_NEGATIVE = 'fee_negative';
    public const FEE_TAX_CLASS_NOT_FOUND = 'fee_tax_class_not_found';
    public const PRODUCT_TYPE_NOT_SUPPORTED = 'product_type_not_supported';
    public const CUSTOMER_REFERENCE_TOO_LONG = 'customer_reference_too_long';
    /**#@-*/

    /**#@+
     * Conflict: the payload was fine, the world was in the wrong state (409 at the edge).
     */
    public const PROPOSAL_NOT_DRAFT = 'proposal_not_draft';
    public const INVALID_TRANSITION = 'invalid_transition';
    public const PROPOSAL_LOCKED = 'proposal_locked';
    /**#@-*/

    /**
     * Refused: the caller is authenticated, but this operation is not theirs to perform (403).
     */
    public const OPERATION_NOT_PERMITTED_FOR_ACTOR = 'operation_not_permitted_for_actor';
}
