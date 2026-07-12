<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Order;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Carries the order -> proposal reference onto every order the repository hands out.
 *
 * The linkage is stored where it belongs — `sales_proposal.order_id`, on the row this module owns —
 * and NOT as a column on sales_order (extension_attributes.xml has the full argument). What the outside
 * world sees is the reference on the order's extension attributes, resolved here:
 *
 *     sales_proposal_id  the id, for a caller that only needs to know THAT the order was negotiated
 *     sales_proposal     the aggregate, for the one that renders the fee lines from it
 *
 * An order with no proposal — nearly every order in a store — gets NEITHER attribute. Not an id of 0,
 * not an empty proposal: absent. Inventing an empty value would push the "is there really one?" question
 * onto every consumer, and someone would get it wrong.
 *
 * THE LIST PATH IS THE WHOLE DESIGN PROBLEM. The obvious afterGetList — loop the rows, call
 * getByOrderId() on each — is an N+1: the admin order grid renders 20 to 200 rows, so it would issue up
 * to 200 queries to answer a question about 200 ids that one query answers. The identity map does not
 * save it either; the map turns REPEAT lookups free, and a grid looks up each order exactly once. So the
 * page's order ids are collected and resolved in ONE indexed `order_id IN (...)` query, and the rows are
 * matched up in memory. The unit test asserts the query count on a 50-order page, because "no N+1" is
 * only true for as long as someone is counting.
 *
 * The list-sourced proposals carry no line items (ADR-006: getList() does not hydrate them). That is
 * correct for the surfaces a listing feeds — a grid column showing that an order was negotiated, and its
 * total — and a consumer that needs the items reads the order through get(), where getByOrderId()
 * hydrates the full aggregate.
 */
class AttachProposal
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderExtensionFactory $orderExtensionFactory
     */
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private OrderExtensionFactory $orderExtensionFactory
    ) {
    }

    /**
     * Attach the proposal an order was placed from, if it was placed from one.
     *
     * One indexed lookup, request-cached including the negative answer (ADR-005), so an order read
     * twice in a request pays for the question once and an ordinary order pays almost nothing.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderInterface $order
     * @return OrderInterface
     */
    public function afterGet(OrderRepositoryInterface $subject, OrderInterface $order): OrderInterface
    {
        $orderId = $order->getEntityId();
        if ($orderId === null) {
            return $order;
        }

        $proposal = $this->proposalRepository->getByOrderId((int)$orderId);
        if ($proposal === null) {
            return $order;
        }

        $this->attach($order, $proposal);

        return $order;
    }

    /**
     * Attach the proposals of a whole page of orders, in a single query.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderSearchResultInterface $searchResults
     * @return OrderSearchResultInterface
     */
    public function afterGetList(
        OrderRepositoryInterface $subject,
        OrderSearchResultInterface $searchResults
    ): OrderSearchResultInterface {
        $orders = $searchResults->getItems();
        if ($orders === []) {
            return $searchResults;
        }

        $proposals = $this->loadProposalsFor($orders);
        if ($proposals === []) {
            return $searchResults;
        }

        foreach ($orders as $order) {
            $proposal = $proposals[(int)$order->getEntityId()] ?? null;
            if ($proposal !== null) {
                $this->attach($order, $proposal);
            }
        }

        return $searchResults;
    }

    /**
     * Resolve the proposals of a page of orders with ONE query, keyed by the order they belong to.
     *
     * No page size is set on the criteria on purpose: the result set is already bounded by the caller's
     * own page of orders, and naming a page size here would only expose the batch to the repository's
     * page-size cap (Plugin\Repository\CapPageSize), which would silently drop the proposals of the
     * orders past the cap — a truncation that would look exactly like "those orders were not
     * negotiated".
     *
     * @param OrderInterface[] $orders
     * @return array<int, ProposalInterface> Keyed by order id.
     */
    private function loadProposalsFor(array $orders): array
    {
        $orderIds = [];
        foreach ($orders as $order) {
            $orderId = $order->getEntityId();
            if ($orderId !== null) {
                $orderIds[] = (int)$orderId;
            }
        }

        if ($orderIds === []) {
            return [];
        }

        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(ProposalInterface::ORDER_ID, $orderIds, 'in')
            ->create();

        $byOrderId = [];
        foreach ($this->proposalRepository->getList($searchCriteria)->getItems() as $proposal) {
            $orderId = $proposal->getOrderId();
            if ($orderId !== null) {
                $byOrderId[$orderId] = $proposal;
            }
        }

        return $byOrderId;
    }

    /**
     * Set the two attributes without trampling whatever another module has already put there.
     *
     * The order's extension object is shared: shipping assignments, gift messages and payment info all
     * live on it. Creating a fresh one and assigning it would throw theirs away, which is why the
     * existing object is taken first and the factory is only a fallback for the order that has none.
     */
    private function attach(OrderInterface $order, ProposalInterface $proposal): void
    {
        $extensionAttributes = $order->getExtensionAttributes() ?? $this->orderExtensionFactory->create();
        $this->setProposal($extensionAttributes, $proposal);
        $order->setExtensionAttributes($extensionAttributes);
    }

    /**
     * Write the reference onto the extension object.
     *
     * Its own method so that the generated setters — which exist only after di:compile has read
     * extension_attributes.xml — are called from exactly one place.
     */
    private function setProposal(OrderExtensionInterface $extensionAttributes, ProposalInterface $proposal): void
    {
        $extensionAttributes->setSalesProposalId((int)$proposal->getEntityId());
        $extensionAttributes->setSalesProposal($proposal);
    }
}
