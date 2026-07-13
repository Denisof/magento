<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

/**
 * Sole decision point for the immutability of a materialized quote.
 *
 * Whether a given quote may still be mutated is a cross-cutting decision: plugins, controllers and
 * services never inline the check, they delegate to this guard. The implementation ships with the
 * cart lock unit.
 *
 * The guard is identified to by the quote's INTEGER id, not by a CartInterface. The lock decision
 * needs nothing off the quote but the key into the proposal linkage (getByQuoteId), and the id-only
 * seams the guard protects — CouponManagementInterface::set($cartId, ...),
 * CartItemRepositoryInterface::deleteById($cartId, $itemId) — carry only the id. Taking a
 * CartInterface would force those seams to load a whole quote through the repository purely to read
 * its id: an extra query on every ordinary cart, which the repository's identity map exists to avoid.
 * The guard is derived and stateless: it holds no cache and keeps no state between calls, so it never
 * needs resetting between requests — the repository owns the only cache.
 *
 * @api
 */
interface CartLockGuardInterface
{
    /**
     * Assert that the quote with the given id may still be mutated by the given operation.
     *
     * Returns silently when the quote is not a materialized (enabled or accepted) quote or the operation is
     * permitted; a zero id — an unsaved cart — returns without a lookup. Otherwise the mutation is
     * refused: the attempt is announced on salesproposal_modification_blocked and audited, then the
     * exception is thrown.
     *
     * @param int $quoteId Identifier of the quote the mutation targets; 0 for an unsaved cart.
     * @param string $operation One of the Vendor\SalesProposalApi\Api\CartLockOperation constants.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException When the quote is locked.
     */
    public function assertMutable(int $quoteId, string $operation): void;
}
