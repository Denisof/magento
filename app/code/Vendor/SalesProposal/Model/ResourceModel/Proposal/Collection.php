<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\ResourceModel\Proposal;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Vendor\SalesProposal\Model\Proposal as ProposalModel;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;

/**
 * Proposal collection.
 *
 * Backs getList(); it never joins or hydrates line items (ADR-006).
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
        $this->_init(ProposalModel::class, ProposalResource::class);
    }
}
