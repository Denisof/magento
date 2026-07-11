<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\ResourceModel\ProposalItem;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Vendor\SalesProposal\Model\ProposalItem as ProposalItemModel;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;

/**
 * Proposal line item collection.
 *
 * Only the proposal repository uses it, and only to load the items of one root at a time.
 */
class Collection extends AbstractCollection
{
    /**
     * Bind the collection to its model and resource model.
     *
     * _construct is the framework's initialization hook; the underscore is Magento's, not ours.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     */
    protected function _construct(): void
    {
        $this->_init(ProposalItemModel::class, ProposalItemResource::class);
    }
}
