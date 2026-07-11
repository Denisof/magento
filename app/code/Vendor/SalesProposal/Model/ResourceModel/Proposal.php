<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Proposal aggregate root resource model.
 */
class Proposal extends AbstractDb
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
        $this->_init('sales_proposal', 'entity_id');
    }
}
