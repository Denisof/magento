<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Vendor\SalesProposal\Model\Event\AbstractProposalEventPayload;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The observer that proves ADR-007: it goes back to the database while the event is being handled.
 *
 * ADR-007 says a listener that hears salesproposal_activated must be able to load the proposal and
 * find it activated — dispatching before the save would hand observers a status that does not exist
 * yet. The only way to prove that ordering is to have an observer re-read the row *during* the
 * dispatch, which is what this one does: once straight from the table, and once through a repository
 * whose identity map is cold, so neither answer can be an echo of the in-memory object the state
 * machine happens to be holding.
 */
class DatabaseReloadSpyObserver implements ObserverInterface
{
    /**
     * What the database said, at dispatch time.
     *
     * @var array<string, string|null>
     */
    private array $observed = [];

    /**
     * @param ResourceConnection $resource
     * @param ProposalRepositoryInterface $coldRepository A repository with an empty identity map, so a
     *                                                    get() during the event is a real SELECT.
     */
    public function __construct(
        private ResourceConnection $resource,
        private ProposalRepositoryInterface $coldRepository
    ) {
    }

    /**
     * Re-read the proposal from the database while the event is in flight.
     */
    public function execute(Observer $observer): void
    {
        $payload = $observer->getEvent()->getData('payload');
        if (!$payload instanceof AbstractProposalEventPayload) {
            return;
        }

        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName('sales_proposal'), ['status', 'activated_at', 'order_id'])
                ->where('entity_id = ?', $payload->getProposalId())
        );

        $this->observed = [
            'column_status' => isset($row['status']) ? (string)$row['status'] : null,
            'column_activated_at' => isset($row['activated_at']) ? (string)$row['activated_at'] : null,
            'column_order_id' => isset($row['order_id']) ? (string)$row['order_id'] : null,
            'repository_status' => $this->coldRepository->get($payload->getProposalId())->getStatus(),
        ];
    }

    /**
     * What the database said while the event was being handled.
     *
     * @return array<string, string|null>
     */
    public function getObserved(): array
    {
        return $this->observed;
    }
}
