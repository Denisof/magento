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
    /**
     * Enabling constitutes acceptance of the terms (FR-6): accept_terms must be explicitly true, and
     * an absent or false flag refuses the activation before anything — timestamp included — is written.
     */
    public const TERMS_NOT_ACCEPTED = 'terms_not_accepted';
    /**#@-*/

    /**#@+
     * Materialization refusals (bolt 007): the offer is well-formed but cannot be turned into a cart.
     *
     * PROPOSAL_EXPIRED, CURRENCY_MISMATCH and TAX_INCLUSIVE_NOT_SUPPORTED are pre-flight refusals — the
     * proposal is read-only and nothing is built. SKU_NOT_SALABLE is the audited stock refusal.
     * TOTAL_MISMATCH is the post-flight verdict: the collected quote disagreed with the negotiated
     * grand total and the whole materialization was rolled back. QUOTE_FULLY_VIRTUAL is the explicit
     * out-of-scope refusal for a quote that carries no physical line (ddd-02 IMPROVEMENTS).
     * MATERIALIZATION_FAILED wraps an unexpected infrastructure failure inside the transaction so the
     * caller still receives a typed domain exception rather than a leaked framework one.
     */
    public const PROPOSAL_EXPIRED = 'proposal_expired';
    public const CURRENCY_MISMATCH = 'currency_mismatch';
    public const TAX_INCLUSIVE_NOT_SUPPORTED = 'tax_inclusive_not_supported';
    public const SKU_NOT_SALABLE = 'sku_not_salable';
    public const TOTAL_MISMATCH = 'total_mismatch';
    public const QUOTE_FULLY_VIRTUAL = 'quote_fully_virtual';
    public const MATERIALIZATION_FAILED = 'materialization_failed';
    /**#@-*/

    /**#@+
     * Conflict: the payload was fine, the world was in the wrong state (409 at the edge).
     */
    public const PROPOSAL_NOT_DRAFT = 'proposal_not_draft';
    public const INVALID_TRANSITION = 'invalid_transition';
    public const PROPOSAL_LOCKED = 'proposal_locked';
    /**
     * Disable requires an enabled proposal (FR-17). A 409, not a 400: the request was well-formed,
     * the proposal had simply moved on (already disabled, already ordered) — re-read and retry.
     */
    public const PROPOSAL_NOT_ENABLED = 'proposal_not_enabled';
    /**
     * The disable transaction failed on infrastructure, was fully rolled back, and the customer's
     * cart is exactly what it was — the DISABLE_FAILED wrap of ProposalDisabler mirrors
     * MATERIALIZATION_FAILED so no framework exception leaks through the contract.
     */
    public const DISABLE_FAILED = 'disable_failed';
    /**#@-*/

    /**
     * Refused: the caller is authenticated, but this operation is not theirs to perform (403).
     */
    public const OPERATION_NOT_PERMITTED_FOR_ACTOR = 'operation_not_permitted_for_actor';
}
