<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Api\SearchResults;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;

/**
 * Search results container for proposals.
 *
 * ProposalSearchResultsInterface declares native return types (getItems(): array), which the generic
 * Magento\Framework\Api\SearchResults — whose accessors are untyped — cannot satisfy. This thin
 * subclass restates the two accessors with the contract's types; the same pattern core uses for its
 * typed contracts (see Magento\AdminAdobeIms\Model\ImsWebapiSearchResults).
 */
class ProposalSearchResults extends SearchResults implements ProposalSearchResultsInterface
{
    /**
     * @inheritDoc
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalInterface[]
     */
    public function getItems(): array
    {
        return parent::getItems();
    }

    /**
     * @inheritDoc
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalInterface[] $items
     */
    public function setItems(array $items): ProposalSearchResultsInterface
    {
        return parent::setItems($items);
    }
}
