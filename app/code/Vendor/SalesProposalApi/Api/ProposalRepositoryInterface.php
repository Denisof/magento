<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;

/**
 * Persistence contract for the proposal aggregate.
 *
 * Implementations keep a request-scope identity map, so repeated lookups of the same proposal
 * within a single request issue no additional query. That has a consequence anything reading through
 * this contract must respect: the object you get back is shared with every other caller in this
 * request. Do not mutate it to decorate a response — see EffectiveStatusProjector for the read-model
 * pattern instead.
 *
 * The @return annotations restate the native types on purpose: Magento's TypeProcessor reads the
 * docblock, not the signature, when it builds the REST schema, and a public method without one makes
 * the webapi config fail to compile. See Data\FeeInterface for the full note.
 *
 * @api
 */
interface ProposalRepositoryInterface
{
    /**
     * Persist the proposal together with its items and fees.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalInterface $proposal
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When the aggregate is invalid.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails.
     */
    public function save(ProposalInterface $proposal): ProposalInterface;

    /**
     * Load a proposal by its identifier.
     *
     * @param int $proposalId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     */
    public function get(int $proposalId): ProposalInterface;

    /**
     * Load the proposals matching the given search criteria.
     *
     * The proposals returned carry no items (ADR-006).
     *
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): ProposalSearchResultsInterface;

    /**
     * Delete the given proposal.
     *
     * Only a proposal that never left the offer stage can be deleted. One that has been materialized
     * into a cart, or ordered, is refused — deleting it would unlock the customer's cart or strip an
     * order of the explanation of its own total. See the implementation for the full argument.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalInterface $proposal
     * @return bool
     * @throws \Magento\Framework\Exception\CouldNotDeleteException When the proposal is linked to a
     *         quote or an order, or when deletion fails.
     */
    public function delete(ProposalInterface $proposal): bool;

    /**
     * Delete the proposal with the given identifier.
     *
     * @param int $proposalId
     * @return bool
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Magento\Framework\Exception\CouldNotDeleteException When the proposal is linked to a
     *         quote or an order, or when deletion fails.
     */
    public function deleteById(int $proposalId): bool;

    /**
     * Load the proposal a native quote was materialized from, or null when the quote is not linked.
     *
     * This is the single source of truth for the quote-to-proposal linkage: the materializer, the
     * cart lock guard and the pricing units all resolve the link through this method rather than
     * querying the linkage column themselves. Like get(), it is served from the request-scope
     * identity map, so the guard can call it on every quote mutation without extra queries.
     *
     * @param int $quoteId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface|null
     */
    public function getByQuoteId(int $quoteId): ?ProposalInterface;

    /**
     * Load the proposal an order was placed from, or null when the order was not negotiated.
     *
     * The reverse of the linkage the state machine stamps when a proposal becomes ordered, and the
     * single source of truth for it: the order's extension attributes, the fee-line renderer and any
     * reporting on negotiated orders resolve the link through this method rather than reading the
     * column. Served from the request-scope identity map on the same terms as getByQuoteId(), negative
     * answers included — most orders in a store were never negotiated, and that answer must be cheap.
     *
     * The order does NOT carry a proposal column: the linkage lives on the row this module owns and
     * travels to the order as an extension attribute (Plugin\Order\AttachProposal). No core table is
     * touched.
     *
     * @param int $orderId
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface|null
     */
    public function getByOrderId(int $orderId): ?ProposalInterface;
}
