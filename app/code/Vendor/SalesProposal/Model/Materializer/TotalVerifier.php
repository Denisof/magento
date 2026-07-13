<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Materializer;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Total\Quote\ProposalFee;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The check that makes materialization safe: the collected quote must still say what the offer says
 * (story 003). It re-implements no total — it reads Magento's own collected numbers and asserts one
 * equality, in base currency.
 *
 * The invariant is base_subtotal + fee segment == grand_total, NOT base_grand_total (ADR-012). Tax
 * needs a jurisdiction and shipping needs a carrier; at materialization time the customer has chosen
 * neither, so both are zero — and both are excluded from the comparison by design. The equality is
 * correct before the customer chooses anything and stays correct after they do (bolt 006 proved the
 * taxed/carried case; this proves the pre-checkout one). Comparing base_grand_total instead would abort
 * every activation in any taxed, carried store.
 *
 * There is no single canonical framework float-comparison utility, so the epsilon is explicit:
 * grand_total is stored at 4-decimal precision (ProposalRepository::recomputeTotals rounds to 4), so
 * both sides are rounded and compared with abs(...) <= 0.0001 — half the aggregate's least significant
 * digit. Genuine drift (a wiped custom_price, a stacked discount, an uncollected fee) moves subtotal +
 * fee by whole cents and fails loudly; sub-precision rounding noise passes. Never == on floats.
 */
class TotalVerifier
{
    /**
     * Half the least significant digit of the 4-decimal grand_total: the widest gap that is still noise.
     */
    private const EPSILON = 0.0001;

    /**
     * @param PriceCurrencyInterface $priceCurrency
     */
    public function __construct(
        private PriceCurrencyInterface $priceCurrency
    ) {
    }

    /**
     * Re-collect the quote and assert the negotiated money is intact, or throw to trigger the rollback.
     *
     * @param Quote $quote The linked, saved materialized quote.
     * @param ProposalInterface $proposal The aggregate whose grand_total is the source of truth.
     * @throws ProposalValidationException When the collected total disagrees with the offer.
     */
    public function verify(Quote $quote, ProposalInterface $proposal): void
    {
        $this->recollect($quote);

        $verified = $this->priceCurrency->round(
            (float)$quote->getBaseSubtotal() + $this->feeBaseAmount($quote)
        );
        $expected = $this->priceCurrency->round($proposal->getGrandTotal());

        if (abs($verified - $expected) <= self::EPSILON) {
            return;
        }

        throw new ProposalValidationException(
            __(
                'The materialized cart for sales proposal "%1" totalled %2 but the offer is %3; the '
                . 'activation was rolled back.',
                (int)$proposal->getEntityId(),
                $verified,
                $expected
            ),
            ErrorCode::TOTAL_MISMATCH
        );
    }

    /**
     * Run the real totals pipeline the way a checkout request does.
     *
     * Clearing totals_collected_flag is mandatory, not a trick: Quote::collectTotals() returns
     * immediately when the flag is set, and CartRepository::save() has already set it during the first
     * collect. Without clearing it this method would measure nothing. This is exactly what every
     * checkout step does when it re-collects a loaded quote.
     */
    private function recollect(Quote $quote): void
    {
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /**
     * The base-currency fee amount the bolt-006 collector wrote onto the shipping address.
     *
     * Total::setBaseTotalAmount('salesproposal_fee', x) stores x under 'base_salesproposal_fee_amount'
     * (the prefix goes in front of the whole key), and collectAddressTotals copies it onto the address.
     * A quote with no fees carries no such key and reads 0.0.
     */
    private function feeBaseAmount(Quote $quote): float
    {
        return (float)$quote->getShippingAddress()->getData('base_' . ProposalFee::COLLECTOR_CODE . '_amount');
    }
}
