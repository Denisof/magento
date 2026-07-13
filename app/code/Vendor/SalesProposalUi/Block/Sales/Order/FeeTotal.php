<?php

declare(strict_types=1);

namespace Vendor\SalesProposalUi\Block\Sales\Order;

use Magento\Framework\DataObject;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The negotiated fee line on order, invoice and credit memo totals (FR-9/FR-11 display).
 *
 * The fee reaches the order with no column of its own: it rides inside base_grand_total, copied
 * quote -> order (ADR-012/ADR-013). That keeps the schema clean, but it also means the document's
 * visible total rows do not add up to its grand total unless somebody renders the explanation —
 * which is exactly this block's job, and the reason an ordered proposal can never be deleted (the
 * order's total would keep money whose story lived nowhere).
 *
 * The Weee/FPT display pattern, verbatim: a child of the document's totals block whose initTotals()
 * is called while the parent assembles its rows, adding one DataObject after the subtotal. The same
 * class serves the storefront and adminhtml layouts, and order, invoice and credit memo alike —
 * getSource() is whichever document the parent renders, and the order is one step away from any of
 * them. The amounts come from the PROPOSAL via the request-cached getByOrderId() linkage (ADR-005,
 * ADR-013): one indexed lookup for a negotiated order, one cached negative for the overwhelming
 * majority that never were.
 *
 * Known simplification: the fee is negotiated once per offer, so invoices and credit memos show the
 * full fee rather than prorating it — partial invoicing of a locked, fixed cart is not a flow this
 * module optimizes for.
 */
class FeeTotal extends Template
{
    /**
     * The totals-row code; matches the quote collector so themes can target one name everywhere.
     */
    private const TOTAL_CODE = 'salesproposal_fee';

    /**
     * @param Context $context
     * @param ProposalRepositoryInterface $proposalRepository
     * @param PriceCurrencyInterface $priceCurrency
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly ProposalRepositoryInterface $proposalRepository,
        private readonly PriceCurrencyInterface $priceCurrency,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Add the fee row to the parent totals block, right after the subtotal it extends.
     *
     * Called by the parent (Magento\Sales\Block\Order\Totals and its adminhtml/invoice/creditmemo
     * descendants) during its own _initTotals(). A document whose order was never negotiated, or
     * whose proposal carries no fees, adds nothing — no empty zero row.
     *
     * @return $this
     */
    public function initTotals(): self
    {
        $order = $this->resolveOrder();
        if ($order === null || $order->getEntityId() === null) {
            return $this;
        }

        $proposal = $this->proposalRepository->getByOrderId((int)$order->getEntityId());
        if ($proposal === null) {
            return $this;
        }

        $fees = $proposal->getFees();
        if ($fees === []) {
            return $this;
        }

        $baseTotal = 0.0;
        $labels = [];
        foreach ($fees as $fee) {
            $baseTotal += $fee->getAmount();
            $labels[] = $fee->getLabel();
        }

        // The fee snapshot is base currency (ADR-002); the display amount uses the rate the ORDER
        // recorded at purchase time, so this row can never drift from the grand total it explains.
        $rate = (float)$order->getBaseToOrderRate() ?: 1.0;
        $value = $this->priceCurrency->round($baseTotal * $rate);

        $this->getParentBlock()->addTotal(
            new DataObject(
                [
                    'code' => self::TOTAL_CODE,
                    'label' => implode(', ', $labels),
                    'value' => $value,
                    'base_value' => $baseTotal,
                ]
            ),
            'subtotal'
        );

        return $this;
    }

    /**
     * The order behind whatever document the parent totals block is rendering.
     *
     * getSource() is the order on order pages, the invoice or credit memo on theirs; both child
     * documents carry their order one call away.
     */
    private function resolveOrder(): ?Order
    {
        $source = $this->getParentBlock()->getSource();

        if ($source instanceof Order) {
            return $source;
        }

        if (method_exists($source, 'getOrder')) {
            $order = $source->getOrder();

            return $order instanceof Order ? $order : null;
        }

        return null;
    }
}
