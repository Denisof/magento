<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Magento\Quote\Api\Data\CartInterface;

/**
 * Sole decision point for the immutability of a materialized quote.
 *
 * Whether a given quote may still be mutated is a cross-cutting decision: plugins, controllers and
 * services never inline the check, they delegate to this guard. The implementation ships with the
 * cart lock unit.
 *
 * @api
 */
interface CartLockGuardInterface
{
    /**
     * Assert that the given quote may still be mutated by the given operation.
     *
     * Returns silently when the quote is not a materialized quote or the operation is permitted;
     * otherwise the mutation is refused and audited.
     *
     * @param string $operation Machine-readable name of the attempted mutation, for instance "add_item".
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException When the quote is locked.
     */
    public function assertMutable(CartInterface $quote, string $operation): void;
}
