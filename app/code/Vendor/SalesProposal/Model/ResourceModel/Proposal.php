<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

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

    /**
     * Find the customer's currently enabled proposal and LOCK its row until the transaction ends.
     *
     * The locking read is what makes "at most one enabled proposal per customer" true under
     * concurrency: two simultaneous enables both ask this question inside their transactions, the
     * second blocks on the first's row lock, and by the time it answers the winner's demotion and
     * enablement are committed facts. Direct SQL is justified here because a locking read is a
     * storage concern the repository contract deliberately does not express; the query rides the
     * existing customer_id+status index.
     *
     * Must be called inside an open transaction — FOR UPDATE outside one locks nothing.
     */
    public function getEnabledIdForUpdate(int $customerId): ?int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['entity_id'])
            ->where('customer_id = ?', $customerId)
            ->where('status = ?', ProposalInterface::STATUS_ENABLED)
            ->forUpdate(true);

        $id = $connection->fetchOne($select);

        return $id === false ? null : (int)$id;
    }
}
