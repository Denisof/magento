<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * Result of a proposal search performed with a search criteria.
 *
 * @api
 */
interface ProposalSearchResultsInterface extends SearchResultsInterface
{
    /**
     * Get the proposals matching the search criteria.
     *
     * @return ProposalInterface[]
     */
    public function getItems(): array;

    /**
     * Set the proposals matching the search criteria.
     *
     * @param ProposalInterface[] $items
     */
    public function setItems(array $items): ProposalSearchResultsInterface;
}
