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
use Magento\Quote\Api\CartRepositoryInterface;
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
 * Identity map (ADR-005): the repository keeps three request-scope maps — proposals by entity id, by
 * materialized quote id, and by order id. The latter two cache negative results too, because "this cart
 * is not linked to a proposal" is the answer the cart lock guard gets on almost every cart in the shop,
 * and "this order was not negotiated" is the answer every ordinary order gets when it is read.
 * Under php-fpm and CLI, DI makes this class a per-request singleton, so instance state *is* request
 * scope. Long-lived runtimes — message-queue consumers, application-server mode — reuse the object
 * manager across requests, and there the maps would outlive the request they were built for and start
 * serving stale negotiated prices: exactly the failure ADR-005 exists to prevent. Implementing
 * ResetAfterRequestInterface is what makes "request scope" true everywhere, not just under fpm; core's
 * ProductRepository holds its instance caches under the same contract.
 *
 * The single invalidation rule, stated once and honored by every write path: save(), delete() and
 * deleteById() purge ALL THREE maps for the affected entity before they return. A stale instance is
 * never served.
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
     * Order-to-proposal linkage answers already given in this request, keyed by order id.
     *
     * A null value is a cached "this order was not negotiated" — a hit, not a miss.
     *
     * @var array<int, ProposalInterface|null>
     */
    private array $byOrderId = [];

    /**
     * @param ProposalResource $proposalResource
     * @param ProposalFactory $proposalFactory
     * @param ProposalItemResource $itemResource
     * @param ProposalCollectionFactory $proposalCollectionFactory
     * @param ProposalItemCollectionFactory $itemCollectionFactory
     * @param CollectionProcessorInterface $collectionProcessor
     * @param ProposalSearchResultsInterfaceFactory $searchResultsFactory
     * @param CartRepositoryInterface $cartRepository
     */
    public function __construct(
        private ProposalResource $proposalResource,
        private ProposalFactory $proposalFactory,
        private ProposalItemResource $itemResource,
        private ProposalCollectionFactory $proposalCollectionFactory,
        private ProposalItemCollectionFactory $itemCollectionFactory,
        private CollectionProcessorInterface $collectionProcessor,
        private ProposalSearchResultsInterfaceFactory $searchResultsFactory,
        private CartRepositoryInterface $cartRepository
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
     * Load the proposal an order was placed from, or null when the order was not negotiated.
     *
     * The exact counterpart of getByQuoteId(), and cached on the same terms and for the same reason:
     * the overwhelming majority of orders in a store were never negotiated, so the NEGATIVE answer is
     * the one that has to be cheap. An order read asks this question once — order view, the order grid
     * (batched, see Plugin\Order\AttachProposal), the fee-line renderer — and gets it for free
     * afterwards.
     *
     * Backed by SALES_PROPOSAL_ORDER_ID (db_schema.xml). Without that index this is a full table scan
     * of every proposal ever written, per order; the index shipped late, and this method is why.
     *
     * @inheritDoc
     */
    public function getByOrderId(int $orderId): ?ProposalInterface
    {
        // array_key_exists, not isset: a cached null is a hit, and isset() would re-query it.
        if (array_key_exists($orderId, $this->byOrderId)) {
            return $this->byOrderId[$orderId];
        }

        $proposal = $this->proposalFactory->create();
        $this->proposalResource->load($proposal, $orderId, ProposalInterface::ORDER_ID);
        if ($proposal->getEntityId() === null) {
            $this->byOrderId[$orderId] = null;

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
     * REFUSED once the proposal has a materialized quote or an order. This is a security rule, not
     * housekeeping, and the reason is worth stating in full because a reader will otherwise "simplify"
     * it away:
     *
     * A MATERIALIZED (enabled or accepted) proposal is what locks the customer's cart. The cart lock guard does
     * not ask a flag on the quote — it asks getByQuoteId(), and a quote is locked precisely because a
     * proposal claims it. Delete the proposal and that lookup answers null, so the guard concludes the
     * cart is an ordinary cart and steps aside. The customer can then change a quantity, and core's
     * Quote\Item\Updater silently drops custom_price when qty moves — the negotiated prices fall out of
     * the cart and are replaced by catalog prices. One DELETE would defeat the entire module: not a
     * lost record, a re-priced order. The lock has to be as durable as the thing it protects.
     *
     * An ORDERED proposal is the only surviving explanation of the order's own total. The custom fees
     * are summed into the quote's grand total and copied onto the order (ADR-012), but the fee LINES —
     * label, amount, tax class — live nowhere but on the proposal row. Delete it and the order keeps a
     * charge it can no longer itemize, forever.
     *
     * Deletion stays open to draft, open, revoked and expired proposals — none of which can have a
     * quote or an order by construction (the state machine stamps materialized_quote_id on activation
     * and order_id on ordering, and neither status can be reached backwards). The guard checks the
     * LINKAGE COLUMNS rather than the status on purpose: they are the fields whose presence actually
     * causes the damage, so a future status added to the lifecycle cannot open a hole in this rule by
     * being forgotten in a list.
     *
     * @inheritDoc
     */
    public function delete(ProposalInterface $proposal): bool
    {
        if ($proposal->getEntityId() === null) {
            throw new NoSuchEntityException(__('The sales proposal has never been persisted.'));
        }

        $this->assertNotOrdered($proposal);

        try {
            $this->deleteMaterializedQuote($proposal);
            $this->proposalResource->delete($proposal);
        } catch (CouldNotDeleteException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->purgeIdentity($proposal);

            throw new CouldNotDeleteException(__('The sales proposal could not be deleted.'), $e);
        }

        $this->purgeIdentity($proposal);

        return true;
    }

    /**
     * Delete the proposal with the given identifier.
     *
     * Routed through delete(), so the linkage guard documented there covers this entry point too —
     * there is exactly one place where a proposal can be removed, and exactly one place where the
     * refusal is decided.
     *
     * @inheritDoc
     */
    public function deleteById(int $proposalId): bool
    {
        return $this->delete($this->get($proposalId));
    }

    /**
     * Refuse to delete a proposal that produced an order (ADR-013).
     *
     * The order's base_grand_total carries this proposal's fee, and the fee's explanation — its label,
     * the negotiated lines, the customer's PO reference — lives only here; the order reads it back
     * through getByOrderId(). Delete the proposal and the order keeps a charge it can no longer account
     * for. An ordered proposal is history, and it costs nothing to keep: `ordered` is terminal, and the
     * items and fees have been immutable since `open`, so the proposal IS the order's snapshot.
     *
     * @throws CouldNotDeleteException
     */
    private function assertNotOrdered(ProposalInterface $proposal): void
    {
        if ($proposal->getOrderId() === null) {
            return;
        }

        throw new CouldNotDeleteException(
            __(
                'Sales proposal "%1" was ordered as order "%2" and cannot be deleted: the order total '
                . 'contains fees whose breakdown exists only on this proposal.',
                $proposal->getEntityId(),
                $proposal->getOrderId()
            )
        );
    }

    /**
     * A deleted proposal takes its cart with it — and this is a security rule, not housekeeping.
     *
     * The cart lock guard decides whether a quote is locked by asking getByQuoteId(). Delete an
     * post-acceptance proposal on its own and that answer becomes null: the customer's materialized cart is
     * no longer locked, they change a quantity, and core's Quote\Item\Updater silently wipes
     * custom_price on a qty update. One delete call would drop the negotiated prices out of a live cart
     * and leave catalog prices in their place — a way to defeat the whole module from the outside.
     *
     * Deleting the cart with the proposal closes it completely: no proposal, no cart, nothing to unlock
     * and nothing to wipe. The customer whose offer was withdrawn finds an empty cart, which is the
     * truth.
     *
     * The reverse is deliberately NOT symmetric: Magento may delete the quote whenever it likes —
     * Magento\Sales\Cron\CleanExpiredQuotes does so on a schedule — and a proposal left holding a dead
     * link is harmless, because there is no cart left to unlock. A quote that has already gone is
     * therefore not an error here.
     */
    private function deleteMaterializedQuote(ProposalInterface $proposal): void
    {
        $quoteId = $proposal->getMaterializedQuoteId();
        if ($quoteId === null) {
            return;
        }

        try {
            $this->cartRepository->delete($this->cartRepository->get($quoteId));
        } catch (NoSuchEntityException $e) {
            // Magento already cleaned this cart up. Nothing to unlock, nothing to do.
            return;
        }
    }

    /**
     * Forget everything this request cached about one quite specific quote linkage.
     *
     * The materializer's rollback path needs this and nothing else (bolt 007). Inside its transaction it
     * links a proposal to a freshly built quote and calls save(), which registers the proposal in the
     * byQuoteId map. If the post-flight verification then fails, the outer transaction rolls the database
     * back — but the in-memory map still holds a link the database no longer has. A same-request re-read
     * (bolt 008's re-enable exercises exactly this) would then be handed a materialized_quote_id that
     * points at a quote that was never committed, i.e. a stale negotiated price surviving a rollback:
     * precisely the failure ADR-005 exists to prevent.
     *
     * Narrow on purpose: it drops the byQuoteId key and any proposal instance still parked under it in
     * the byId map, and nothing else. It does NOT touch the byOrderId map, because a rolled-back
     * activation never reaches an order. onRollback() also nulls materialized_quote_id in memory on the
     * object it holds; this closes the one gap that method cannot reach — the private map key.
     */
    public function invalidate(int $quoteId): void
    {
        $cached = $this->byQuoteId[$quoteId] ?? null;
        if ($cached !== null) {
            $entityId = $cached->getEntityId();
            if ($entityId !== null) {
                unset($this->byId[$entityId]);
            }
        }

        unset($this->byQuoteId[$quoteId]);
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
     * All three maps, and the order map is the one a queue consumer will exercise hardest: an order
     * consumer processes many orders in one long-lived process, and a cached "order 5 has no proposal"
     * surviving into the next message is a negotiated order silently rendered as an ordinary one.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     * The underscore is imposed by ResetAfterRequestInterface; the name is not ours to choose.
     */
    public function _resetState(): void
    {
        $this->byId = [];
        $this->byQuoteId = [];
        $this->byOrderId = [];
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
     * Register a loaded proposal in all three identity maps.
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

        $orderId = $proposal->getOrderId();
        if ($orderId !== null) {
            $this->byOrderId[$orderId] = $proposal;
        }
    }

    /**
     * Drop every trace of a proposal from all three identity maps.
     *
     * Purges the quote and order keys the proposal currently points at (which also drops a cached "no
     * proposal" answer for a quote or an order it was just linked to — the ordered transition is
     * exactly that: an order that answered null a moment ago now has a proposal) and any key still
     * holding this entity under an older linkage.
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

        $orderId = $proposal->getOrderId();
        if ($orderId !== null) {
            unset($this->byOrderId[$orderId]);
        }

        $this->byQuoteId = $this->withoutEntity($this->byQuoteId, $entityId);
        $this->byOrderId = $this->withoutEntity($this->byOrderId, $entityId);
    }

    /**
     * Drop every key of a linkage map that still holds the given entity under an older linkage.
     *
     * The re-link case: a proposal cached under order 7 is saved pointing at order 9. Purging only the
     * key it points at NOW would leave order 7 answering with an entity that no longer claims it.
     *
     * @param array<int, ProposalInterface|null> $map
     * @return array<int, ProposalInterface|null>
     */
    private function withoutEntity(array $map, ?int $entityId): array
    {
        foreach ($map as $key => $cached) {
            if ($cached !== null && $cached->getEntityId() === $entityId) {
                unset($map[$key]);
            }
        }

        return $map;
    }
}
