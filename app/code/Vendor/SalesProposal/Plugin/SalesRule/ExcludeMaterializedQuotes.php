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
 * HOW. Magento already has a flag for "this line receives no cart-rule benefit": `no_discount`,
 * honored by `Discount::collect()` and by `SalesRule\Model\Validator`. We set it on the items before
 * core runs and then step aside — core does all the resetting and aggregation itself, and we
 * re-implement none of it. Same request-cached lookup as the collector (ADR-005), so an ordinary cart
 * pays for one cached negative answer and nothing else.
 *
 * SCOPE — AND IT IS WIDER THAN FR-8 ASKED FOR. `no_discount` does not mean "no item discount". It
 * means NO CART-RULE BENEFIT AT ALL, and free shipping is one of those benefits: free shipping is not
 * implemented in Magento_SalesRule but in Magento_OfflineShipping, and
 * `OfflineShipping\Model\Quote\Address\FreeShipping::isFreeShipping()` skips every item carrying the
 * flag before it ever reaches processFreeShipping(). A materialized quote therefore does NOT receive a
 * site-wide free-shipping promotion.
 *
 * That is a DECISION, taken with the cost known and stated (ADR-012, corrected): a materialized
 * proposal is the complete commercial agreement — the negotiated prices ARE the deal — and no
 * automatic rule adds to it. The alternative, lowering the flag between the discount collector (300)
 * and the shipping collector (350) to let carriage through, fights the framework for a benefit nobody
 * negotiated, and breaks the day core reorders the pipeline. The consequence a merchant will notice:
 * a customer holding a negotiated quote does not get the free-shipping promotion an ordinary customer
 * gets. Proved, both halves, in Test\Integration\Plugin\SalesRule\ExcludeMaterializedQuotesTest.
 *
 * Coupons are a different question again, and are refused at the cart lock guard (unit 004), not here.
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
