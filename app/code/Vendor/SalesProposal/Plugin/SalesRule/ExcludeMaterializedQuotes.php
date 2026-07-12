<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\SalesRule;

use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\SalesRule\Model\Quote\Discount;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * No automatic cart price rule discounts the items of a materialized quote (FR-8).
 *
 * WHY. An automatic rule — "10% off everything this week" — applied to a quote materialized from a
 * proposal would discount a price the sales side has ALREADY negotiated down: the business pays the
 * discount twice, and the collected total no longer matches the proposal. FR-6's post-flight check
 * compares `quote.base_subtotal + <fee segment>` against `proposal.grand_total` (ADR-012) and ABORTS
 * the activation on a mismatch — so the customer would not merely get an unintended discount, they
 * would be unable to accept their own offer at all.
 *
 * HOW. Magento already has a flag for "this line is not discountable": `no_discount`, honored by
 * `Discount::collect()` and by `SalesRule\Model\Validator`. We set it on the items before core runs
 * and then step aside — core does all the resetting and aggregation itself, and we re-implement
 * none of it. Same request-cached lookup as the collector (ADR-005), so an ordinary cart pays for
 * one cached negative answer and nothing else.
 *
 * SCOPE — A DECISION, NOT AN OMISSION (ADR-012). FR-8 says rules must not stack ON NEGOTIATED
 * PRICES. `no_discount` excludes exactly that: item-level discounts. A FREE-SHIPPING rule still
 * applies to a materialized quote — shipping was never negotiated, it sits outside the proposal's
 * total by definition, it cannot break the FR-6 verification, and a merchant waiving carriage on a
 * negotiated order is doing something sane. Coupons are a different question again, and are refused
 * at the cart lock guard (unit 004), not here.
 */
class ExcludeMaterializedQuotes
{
    /**
     * @param ProposalRepositoryInterface $proposalRepository
     */
    public function __construct(
        private readonly ProposalRepositoryInterface $proposalRepository
    ) {
    }

    /**
     * Mark every item of a materialized quote as not discountable, before the discount is collected.
     *
     * Returns null: the arguments are unchanged, and core proceeds normally.
     *
     * @param Discount $subject
     * @param Quote $quote
     * @param ShippingAssignmentInterface $shippingAssignment
     * @param Total $total
     * @return array{0: Quote, 1: ShippingAssignmentInterface, 2: Total}|null
     */
    public function beforeCollect(
        Discount $subject,
        Quote $quote,
        ShippingAssignmentInterface $shippingAssignment,
        Total $total
    ): ?array {
        $quoteId = $quote->getId();
        if ($quoteId === null) {
            return null;
        }

        if ($this->proposalRepository->getByQuoteId((int)$quoteId) === null) {
            return null;
        }

        foreach ($quote->getAllItems() as $item) {
            $item->setNoDiscount(true);
        }

        return null;
    }
}
