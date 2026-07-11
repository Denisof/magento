<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Magento\Quote\Api\Data\CartInterface;

/**
 * Builds the native Magento quote an accepted proposal is checked out through.
 *
 * The contract lives in the Api module although its implementation ships with the checkout
 * materialization unit (ADR-003): the proposal management service delegates enable() to it and must
 * compile and unit-test against this interface before that implementation exists.
 *
 * @api
 */
interface MaterializerInterface
{
    /**
     * Build the native quote for an activated proposal and link it to the aggregate.
     *
     * The resulting quote is the materialized quote: it is locked against mutation from that moment
     * on, and the proposal carries its identifier.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When the proposal cannot be
     *     materialized, for instance on insufficient stock, a currency mismatch or a total mismatch.
     * @throws \Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException When the proposal status forbids
     *     materialization.
     */
    public function materialize(int $proposalId): CartInterface;
}
