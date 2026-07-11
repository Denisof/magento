<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Proposal line item resource model.
 *
 * Items are persisted only as part of their aggregate root; nothing outside the proposal repository
 * is allowed to use this resource directly.
 */
class ProposalItem extends AbstractDb
{
    /**
     * Bind the resource to its table and primary key.
     *
     * _construct is the framework's initialization hook; the underscore is Magento's, not ours.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     */
    protected function _construct(): void
    {
        $this->_init('sales_proposal_item', 'item_id');
    }
}
