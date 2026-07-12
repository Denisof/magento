<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * Result of a proposal search performed with a search criteria.
 *
 * Its proposals carry root-level fields and fees, but no items (ADR-006): hydrating items per row
 * would be an N+1 on the most-used screen in the module, and no listing renders them.
 *
 * @api
 */
interface ProposalSearchResultsInterface extends SearchResultsInterface
{
    /**
     * Get the proposals matching the search criteria.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface[]
     */
    public function getItems(): array;

    /**
     * Set the proposals matching the search criteria.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalInterface[] $items
     * @return $this
     */
    public function setItems(array $items): ProposalSearchResultsInterface;
}
