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
 * within a single request issue no additional query.
 *
 * @api
 */
interface ProposalRepositoryInterface
{
    /**
     * Persist the proposal together with its items and fees.
     *
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalValidationException When the aggregate is invalid.
     * @throws \Magento\Framework\Exception\CouldNotSaveException When persistence fails.
     */
    public function save(ProposalInterface $proposal): ProposalInterface;

    /**
     * Load a proposal by its identifier.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     */
    public function get(int $proposalId): ProposalInterface;

    /**
     * Load the proposals matching the given search criteria.
     */
    public function getList(SearchCriteriaInterface $searchCriteria): ProposalSearchResultsInterface;

    /**
     * Delete the given proposal.
     *
     * @throws \Magento\Framework\Exception\CouldNotDeleteException When deletion fails.
     */
    public function delete(ProposalInterface $proposal): bool;

    /**
     * Delete the proposal with the given identifier.
     *
     * @throws \Magento\Framework\Exception\NoSuchEntityException When no proposal has that identifier.
     * @throws \Magento\Framework\Exception\CouldNotDeleteException When deletion fails.
     */
    public function deleteById(int $proposalId): bool;

    /**
     * Load the proposal a native quote was materialized from, or null when the quote is not linked.
     *
     * This is the single source of truth for the quote-to-proposal linkage: the materializer, the
     * cart lock guard and the pricing units all resolve the link through this method rather than
     * querying the linkage column themselves. Like get(), it is served from the request-scope
     * identity map, so the guard can call it on every quote mutation without extra queries.
     */
    public function getByQuoteId(int $quoteId): ?ProposalInterface;
}
