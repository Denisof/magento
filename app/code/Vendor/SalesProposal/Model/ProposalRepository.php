<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Data\Collection as DataCollection;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposal\Model\ResourceModel\Proposal\CollectionFactory as ProposalCollectionFactory;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem\CollectionFactory as ProposalItemCollectionFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalSearchResultsInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The only way in or out of the proposal aggregate.
 *
 * Identity map (ADR-005): the repository keeps two request-scope maps — proposals by entity id and
 * proposals by materialized quote id, the latter caching negative results too, because "this cart is
 * not linked to a proposal" is the answer the cart lock guard gets on almost every cart in the shop.
 * Under php-fpm and CLI, DI makes this class a per-request singleton, so instance state *is* request
 * scope. Long-lived runtimes — message-queue consumers, application-server mode — reuse the object
 * manager across requests, and there the maps would outlive the request they were built for and start
 * serving stale negotiated prices: exactly the failure ADR-005 exists to prevent. Implementing
 * ResetAfterRequestInterface is what makes "request scope" true everywhere, not just under fpm; core's
 * ProductRepository holds its instance caches under the same contract.
 *
 * The single invalidation rule, stated once and honored by every write path: save(), delete() and
 * deleteById() purge BOTH maps for the affected entity before they return. A stale instance is never
 * served.
 *
 * Derived money is computed here, never accepted (ADR-004): save() recomputes every item's row_total
 * and the proposal's grand_total, so a caller cannot persist a total it invented.
 */
class ProposalRepository implements ProposalRepositoryInterface, ResetAfterRequestInterface
{
    /**
     * Proposals already loaded in this request, keyed by entity id.
     *
     * @var array<int, ProposalInterface>
     */
    private array $byId = [];

    /**
     * Quote-to-proposal linkage answers already given in this request, keyed by quote id.
     *
     * A null value is a cached "this quote has no proposal" — a hit, not a miss.
     *
     * @var array<int, ProposalInterface|null>
     */
    private array $byQuoteId = [];

    /**
     * @param ProposalResource $proposalResource
     * @param ProposalFactory $proposalFactory
     * @param ProposalItemResource $itemResource
     * @param ProposalCollectionFactory $proposalCollectionFactory
     * @param ProposalItemCollectionFactory $itemCollectionFactory
     * @param CollectionProcessorInterface $collectionProcessor
     * @param ProposalSearchResultsInterfaceFactory $searchResultsFactory
     */
    public function __construct(
        private ProposalResource $proposalResource,
        private ProposalFactory $proposalFactory,
        private ProposalItemResource $itemResource,
        private ProposalCollectionFactory $proposalCollectionFactory,
        private ProposalItemCollectionFactory $itemCollectionFactory,
        private CollectionProcessorInterface $collectionProcessor,
        private ProposalSearchResultsInterfaceFactory $searchResultsFactory
    ) {
    }

    /**
     * Load a proposal by id, hydrated with its items.
     *
     * Costs two queries on a miss (root row + one item collection) and none on a repeat lookup.
     *
     * @inheritDoc
     */
    public function get(int $proposalId): ProposalInterface
    {
        if (isset($this->byId[$proposalId])) {
            return $this->byId[$proposalId];
        }

        $proposal = $this->proposalFactory->create();
        $this->proposalResource->load($proposal, $proposalId, ProposalInterface::ENTITY_ID);
        if ($proposal->getEntityId() === null) {
            throw new NoSuchEntityException(
                __('No sales proposal with ID "%1" exists.', $proposalId)
            );
        }

        $this->hydrateItems($proposal);
        $this->register($proposal);

        return $proposal;
    }

    /**
     * Load the proposal a native quote was materialized from, or null when the quote is not linked.
     *
     * The negative answer is cached as well, so an ordinary (unlinked) cart costs exactly one
     * indexed query per request and none on repeat — the cart lock guard asks this on every cart
     * mutation. A linked quote additionally hydrates the aggregate's items, because callers of this
     * method (the materializer, the fee collector) work with the whole aggregate (ADR-006 keeps the
     * item query out of getList(), not out of the single-entity lookups).
     *
     * @inheritDoc
     */
    public function getByQuoteId(int $quoteId): ?ProposalInterface
    {
        // array_key_exists, not isset: a cached null is a hit, and isset() would re-query it.
        if (array_key_exists($quoteId, $this->byQuoteId)) {
            return $this->byQuoteId[$quoteId];
        }

        $proposal = $this->proposalFactory->create();
        $this->proposalResource->load($proposal, $quoteId, ProposalInterface::MATERIALIZED_QUOTE_ID);
        if ($proposal->getEntityId() === null) {
            $this->byQuoteId[$quoteId] = null;

            return null;
        }

        $this->hydrateItems($proposal);
        $this->register($proposal);

        return $proposal;
    }

    /**
     * Load the proposals matching the given search criteria.
     *
     * Design note (ADR-006): list results carry root-level fields and fees only — items are NOT
     * hydrated. Hydrating them per row would be the N+1 the performance NFR forbids, and no listing
     * surface renders line items. Callers that need items must call get() for a single proposal.
     *
     * @inheritDoc
     */
    public function getList(SearchCriteriaInterface $searchCriteria): ProposalSearchResultsInterface
    {
        $collection = $this->proposalCollectionFactory->create();
        $this->collectionProcessor->process($searchCriteria, $collection);

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems(array_values($collection->getItems()));
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }

    /**
     * Persist the proposal together with its items and fees.
     *
     * Runs in a transaction, recomputes all derived totals server-side (ADR-004) and purges both
     * identity maps before returning.
     *
     * @inheritDoc
     */
    public function save(ProposalInterface $proposal): ProposalInterface
    {
        $connection = $this->proposalResource->getConnection();
        $connection->beginTransaction();
        try {
            $this->hydrateItemsIfNeverLoaded($proposal);
            $this->recomputeTotals($proposal);
            $this->proposalResource->save($proposal);
            $this->syncItems($proposal);
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $this->purgeIdentity($proposal);

            throw new CouldNotSaveException(__('The sales proposal could not be saved.'), $e);
        }

        $this->purgeIdentity($proposal);
        $this->register($proposal);

        return $proposal;
    }

    /**
     * Delete the given proposal; its items cascade at database level.
     *
     * @inheritDoc
     */
    public function delete(ProposalInterface $proposal): bool
    {
        if ($proposal->getEntityId() === null) {
            throw new NoSuchEntityException(__('The sales proposal has never been persisted.'));
        }

        try {
            $this->proposalResource->delete($proposal);
        } catch (\Exception $e) {
            $this->purgeIdentity($proposal);

            throw new CouldNotDeleteException(__('The sales proposal could not be deleted.'), $e);
        }

        $this->purgeIdentity($proposal);

        return true;
    }

    /**
     * @inheritDoc
     */
    public function deleteById(int $proposalId): bool
    {
        return $this->delete($this->get($proposalId));
    }

    /**
     * Drop the identity maps at the end of a request.
     *
     * Under php-fpm the process dies and the maps die with it, but a message-queue consumer or an
     * application-server worker keeps this singleton alive across requests. Without this hook the maps
     * would hand a second request the proposals — and the cached "not linked" answers — of the first,
     * which is precisely the stale negotiated price ADR-005 is written to prevent. The object manager
     * calls this on every object implementing ResetAfterRequestInterface.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     * The underscore is imposed by ResetAfterRequestInterface; the name is not ours to choose.
     */
    public function _resetState(): void
    {
        $this->byId = [];
        $this->byQuoteId = [];
    }

    /**
     * Load the items of one proposal onto it, in a deterministic order.
     *
     * One query. Sorted by sort_order, then by item_id so that items sharing a sort_order still come
     * back in a stable, reproducible sequence.
     */
    private function hydrateItems(ProposalInterface $proposal): void
    {
        $proposal->setItems(array_values($this->loadItems((int)$proposal->getEntityId())));
    }

    /**
     * Load the persisted items of a proposal, keyed by item id.
     *
     * @return array<int, ProposalItemInterface>
     */
    private function loadItems(int $proposalId): array
    {
        $collection = $this->itemCollectionFactory->create();
        $collection->addFieldToFilter(ProposalItemInterface::PROPOSAL_ID, $proposalId);
        $collection->setOrder(ProposalItemInterface::SORT_ORDER, DataCollection::SORT_ORDER_ASC);
        $collection->setOrder(ProposalItemInterface::ITEM_ID, DataCollection::SORT_ORDER_ASC);

        $items = [];
        foreach ($collection->getItems() as $item) {
            $items[(int)$item->getItemId()] = $item;
        }

        return $items;
    }

    /**
     * Load the persisted items onto an aggregate whose items were never hydrated.
     *
     * getItems() answers [] in two very different situations: the caller deliberately cleared the
     * items, and the instance never carried them in the first place — a proposal that came from
     * getList(), which does not hydrate items by design (ADR-006). Without this distinction, saving
     * a list-sourced proposal after touching one field would diff an empty list against the persisted
     * rows and delete every item it has, silently, and zero its grand total.
     *
     * Only the model's data key can tell the two apart: absent means "never loaded", an explicit []
     * means "remove every item". A never-loaded aggregate is completed from the database so that a
     * partial update cannot destroy what it never saw. Callers that really want to clear the items
     * call setItems([]) and are honored.
     */
    private function hydrateItemsIfNeverLoaded(ProposalInterface $proposal): void
    {
        $proposalId = (int)$proposal->getEntityId();
        if ($proposalId === 0) {
            return;
        }

        $itemsWereLoaded = $proposal instanceof Proposal
            ? $proposal->getData(ProposalInterface::ITEMS) !== null
            : $proposal->getItems() !== [];

        if ($itemsWereLoaded) {
            return;
        }

        $proposal->setItems(array_values($this->loadItems($proposalId)));
    }

    /**
     * Recompute every derived money value on the aggregate.
     *
     * row_total = qty * negotiated_price; grand_total = sum(row totals) + sum(fee amounts).
     * Whatever the caller supplied for either is discarded (ADR-004).
     */
    private function recomputeTotals(ProposalInterface $proposal): void
    {
        $grandTotal = 0.0;
        foreach ($proposal->getItems() as $item) {
            $rowTotal = round($item->getQty() * $item->getNegotiatedPrice(), 4);
            $item->setRowTotal($rowTotal);
            $grandTotal += $rowTotal;
        }

        foreach ($proposal->getFees() as $fee) {
            $grandTotal += $fee->getAmount();
        }

        $proposal->setGrandTotal(round($grandTotal, 4));
    }

    /**
     * Persist the aggregate's items and remove the ones it no longer carries.
     */
    private function syncItems(ProposalInterface $proposal): void
    {
        $proposalId = (int)$proposal->getEntityId();
        $persisted = $this->loadItems($proposalId);

        $keptIds = [];
        foreach ($proposal->getItems() as $item) {
            $item->setProposalId($proposalId);
            $this->itemResource->save($item);
            $keptIds[(int)$item->getItemId()] = true;
        }

        foreach ($persisted as $itemId => $item) {
            if (!isset($keptIds[$itemId])) {
                $this->itemResource->delete($item);
            }
        }
    }

    /**
     * Register a loaded proposal in both identity maps.
     */
    private function register(ProposalInterface $proposal): void
    {
        $entityId = $proposal->getEntityId();
        if ($entityId === null) {
            return;
        }

        $this->byId[$entityId] = $proposal;

        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId !== null) {
            $this->byQuoteId[$quoteId] = $proposal;
        }
    }

    /**
     * Drop every trace of a proposal from both identity maps.
     *
     * Purges the quote key the proposal currently points at (which also drops a cached "no proposal"
     * answer for a quote it was just linked to) and any key still holding this entity under an older
     * linkage.
     */
    private function purgeIdentity(ProposalInterface $proposal): void
    {
        $entityId = $proposal->getEntityId();
        if ($entityId !== null) {
            unset($this->byId[$entityId]);
        }

        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId !== null) {
            unset($this->byQuoteId[$quoteId]);
        }

        foreach ($this->byQuoteId as $key => $cached) {
            if ($cached !== null && $cached->getEntityId() === $entityId) {
                unset($this->byQuoteId[$key]);
            }
        }
    }
}
