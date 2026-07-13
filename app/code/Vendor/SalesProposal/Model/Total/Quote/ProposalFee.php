<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Total\Quote;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Magento\Tax\Model\Sales\Total\Quote\CommonTaxCollector;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The negotiated fees of a materialized quote, as a totals segment (sort 230, sales.xml).
 *
 * Where it sits, and why there:
 *
 *     100  subtotal          the negotiated prices
 *     200  tax_subtotal
 *     230  salesproposal_fee ← here: the fee amount, plus the fee declared as a TAXABLE
 *     300  discount          silenced for materialized quotes (Plugin\SalesRule\ExcludeMaterializedQuotes)
 *     450  tax               taxes what we declared, and folds that tax into `tax` itself
 *     550  grand_total       sums every segment above, ours included
 *
 * ONE collector, not two. `Tax::processExtraTaxables()` ends with
 * `$total->addTotalAmount('tax', $taxDetails->getRowTax())` — core ALREADY folds an associated
 * taxable's tax into the tax total. WEEE's second collector exists for incl/excl-tax display
 * juggling, not to make the tax land. We never compute tax here: we state an amount and its tax
 * class, and Magento stays the pricing engine.
 *
 * EVERY ORDINARY CART IN THE SHOP RUNS THIS COLLECTOR. For a cart with no proposal it must cost
 * nothing, and it does: one `getByQuoteId()` whose answer — including the NEGATIVE answer — is
 * request-cached (ADR-005), then an early return. A pricing extension that taxes the whole shop to
 * serve a handful of carts is a bug, not a feature.
 */
class ProposalFee extends AbstractTotal
{
    /**
     * The totals-segment code, matching etc/sales.xml.
     */
    public const COLLECTOR_CODE = 'salesproposal_fee';

    /**
     * The type under which our fees are declared to the tax engine as associated taxables.
     *
     * It is also how we recognise OUR OWN taxables on the address in order to strip them before a
     * re-collect — see collect().
     */
    public const TAXABLE_TYPE = 'salesproposal_fee';

    /**
     * Address/total data key carrying the per-fee breakdown from collect() to fetch().
     */
    private const DETAILS_KEY = self::COLLECTOR_CODE . '_details';

    /**
     * @param ProposalRepositoryInterface $proposalRepository
     * @param PriceCurrencyInterface $priceCurrency
     */
    public function __construct(
        private readonly ProposalRepositoryInterface $proposalRepository,
        private readonly PriceCurrencyInterface $priceCurrency
    ) {
        $this->setCode(self::COLLECTOR_CODE);
    }

    /**
     * Restore the code after a request reset.
     *
     * AbstractTotal::_resetState() nulls `_code`, and a collector without a code writes its amount
     * under the key `_amount`. Core's Discount collector re-sets its code here for the same reason.
     *
     * The underscore is core's, not ours: ResetAfterRequestInterface declares the method under that
     * name, and a class cannot rename a method it implements.
     *
     * @inheritDoc
     */
    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
    public function _resetState(): void
    {
        parent::_resetState();
        $this->setCode(self::COLLECTOR_CODE);
    }

    /**
     * Put the proposal's negotiated fees into the totals, and declare them to the tax engine.
     *
     * A quote is collected many times per checkout — shipping estimate, payment step, place order —
     * so what survives a collect pass, and what does not, is the whole story of this method.
     *
     * THE FEE AMOUNT CANNOT ACCUMULATE, AND THAT IS NOT OUR DOING. `TotalsCollector::collectAddress-
     * Totals()` builds a BRAND-NEW `Total` from the total factory on every pass, and
     * `AbstractTotal::collect()` then ASSIGNS zero to our segment of it (`_setAmount(0)` →
     * `$total->setTotalAmount($code, 0)`). The framework guarantees the amount structurally: it would
     * hold even if this method used `addTotalAmount()`. We use `setTotalAmount()` because assigning a
     * known total is clearer than accumulating onto a zero we are relying on someone else to have set
     * — not because accumulating would multiply the fee. It would not.
     *
     * THE HAZARD IS THE ADDRESS, WHICH IS *NOT* REBUILT BETWEEN PASSES — and neither is its
     * `associated_taxables` array. Appending our taxables to it would declare the same fee to the tax
     * engine once per collect pass: two pallet deposits by the payment step, three by place-order, and
     * the customer is charged the TAX on a EUR 25 fee three times over. So our taxables are STRIPPED
     * and rebuilt on every pass (see taxablesOfOtherModules()). WEEE does exactly this, for exactly
     * this reason (Weee.php:186).
     *
     * The ordinary cart — every cart in the shop that is not a materialized quote — leaves at the
     * early return, having paid for one request-cached lookup whose negative answer is cached.
     *
     * @param Quote $quote
     * @param ShippingAssignmentInterface $shippingAssignment
     * @param Total $total
     * @return $this
     */
    public function collect(
        Quote $quote,
        ShippingAssignmentInterface $shippingAssignment,
        Total $total
    ): self {
        parent::collect($quote, $shippingAssignment, $total);

        // ONE ASSIGNMENT CARRIES THE GOODS, AND THE FEE BELONGS TO IT.
        //
        // TotalsCollector::collect() runs every collector over EVERY address of the quote — a physical
        // quote has two, billing and shipping — and then SUMS each address's grand total into the
        // quote's. The billing address of a physical quote holds no items and no money; its assignment
        // is empty. A fee written there as well is a fee the customer is CHARGED TWICE: EUR 25 of goods
        // fees arrive at the order as EUR 50, and base_subtotal — which the FR-6 verification pins — does
        // not move, so the check passes and the overcharge ships.
        //
        // Core guards this in exactly one way, and every collector that handles money does it: Subtotal,
        // Tax, Shipping and SalesRule's Discount all bail out on an assignment with no items. It is also
        // why the guard is on the ITEMS and not on the address type — a virtual quote has no shipping
        // address at all and its items hang off the billing one, and the same line handles that.
        $items = $shippingAssignment->getItems();
        if ($items === null || $items === []) {
            return $this;
        }

        $fees = $this->feesOf($quote);
        if ($fees === []) {
            return $this;
        }

        /** @var Address $address */
        $address = $shippingAssignment->getShipping()->getAddress();
        $store = $quote->getStore();

        $baseTotal = 0.0;
        $amountTotal = 0.0;
        $details = [];
        $taxables = $this->taxablesOfOtherModules($address);

        foreach ($fees as $index => $fee) {
            // The fee is a snapshot in BASE currency on the aggregate (ADR-002); the display amount
            // is converted from it, exactly as FR-6 converts the negotiated item prices, so the two
            // can never disagree about what was promised.
            $baseAmount = $fee->getAmount();
            $amount = $this->priceCurrency->round($this->priceCurrency->convert($baseAmount, $store));

            $baseTotal += $baseAmount;
            $amountTotal += $amount;

            $details[] = [
                FeeInterface::LABEL => $fee->getLabel(),
                FeeInterface::AMOUNT => $amount,
                'base_' . FeeInterface::AMOUNT => $baseAmount,
            ];
            $taxables[] = $this->associatedTaxable($fee, $index, $amount, $baseAmount);
        }

        $total->setTotalAmount(self::COLLECTOR_CODE, $amountTotal);
        $total->setBaseTotalAmount(self::COLLECTOR_CODE, $baseTotal);
        $total->setData(self::DETAILS_KEY, $details);

        // ADDRESS-level, not item-level. `Tax::mapQuoteExtraTaxables()` reads
        // $address->getAssociatedTaxables() — that is the seam for a QUOTE-level taxable. WEEE hangs
        // its taxables off items because a WEEE fee belongs to a product; a pallet deposit belongs to
        // the offer and has no item to hang it on.
        $address->setAssociatedTaxables($taxables);

        return $this;
    }

    /**
     * The display segment, carrying the NEGOTIATED label.
     *
     * A customer reading "Pallet deposit EUR 25" and a customer reading "Fee EUR 25" are having two
     * different conversations with the business. With several fees the segment is their sum, and the
     * labels travel with it under `fees` so a renderer can list them.
     *
     * A quote with no fees — every ordinary cart, and a proposal that negotiated none — returns null
     * rather than an empty EUR 0.00 line.
     *
     * The amount is read from the total's DATA, not from getTotalAmount(): TotalsReader rebuilds the
     * Total from the address data before calling fetch(), and only the data survives that trip. Core
     * collectors read their own segment the same way (Shipping::fetch → getShippingAmount()).
     *
     * @param Quote $quote
     * @param Total $total
     * @return array<string, mixed>|null
     */
    public function fetch(Quote $quote, Total $total): ?array
    {
        // Self-sufficient by necessity (live-testing finding): the read path that actually feeds the
        // storefront — CartTotalRepository -> TotalsReader -> fetch() — rebuilds the Total from the
        // ADDRESS data, and this collector's collect-time details never land on an address column,
        // so reading them back from $total yields nothing and the segment silently vanished from
        // every cart's totals. The fees are recomputed from the aggregate instead: getByQuoteId() is
        // the identity-map-cached linkage lookup (ADR-005), so an ordinary cart pays one cached
        // negative answer and a negotiated one recomputes a handful of conversions per read.
        //
        // One address CAN still be told apart: when collect() ran on this very Total object, our
        // amount key is present — and an explicit ZERO means collect() charged this address nothing
        // (the billing side of a physical quote). No fee line there; recomputing would invent a
        // second one. The repository-rebuilt Total carries no such key at all and falls through.
        $collected = $total->getData(self::COLLECTOR_CODE . '_amount');
        if ($collected !== null && abs((float)$collected) < 0.00001) {
            return null;
        }

        $fees = $this->feesOf($quote);
        if ($fees === []) {
            return null;
        }

        $store = $quote->getStore();
        $amountTotal = 0.0;
        $details = [];
        foreach ($fees as $fee) {
            $baseAmount = $fee->getAmount();
            $amount = $this->priceCurrency->round($this->priceCurrency->convert($baseAmount, $store));
            $amountTotal += $amount;
            $details[] = [
                FeeInterface::LABEL => $fee->getLabel(),
                FeeInterface::AMOUNT => $amount,
                'base_' . FeeInterface::AMOUNT => $baseAmount,
            ];
        }

        return [
            'code' => self::COLLECTOR_CODE,
            // A Phrase, not a string, and that is load-bearing: TotalsConverter keeps a segment's
            // title ONLY when it is an object it can ->render() (is_object check) — a plain string
            // title reaches the storefront as '' and the row shows an amount with no label (the
            // second half of the same live-testing finding).
            'title' => __('%1', $this->title($details)),
            'value' => $amountTotal,
            'fees' => $details,
        ];
    }

    /**
     * The fees of the proposal this quote was materialized from, or none when it was not.
     *
     * @param Quote $quote
     * @return FeeInterface[]
     */
    private function feesOf(Quote $quote): array
    {
        $quoteId = $quote->getId();
        if ($quoteId === null) {
            return [];
        }

        $proposal = $this->proposalRepository->getByQuoteId((int)$quoteId);
        if ($proposal === null) {
            return [];
        }

        return $proposal->getFees();
    }

    /**
     * The address's associated taxables with OURS removed — the ones another module declared stay.
     *
     * THIS is where the idempotence of the collector actually lives. The `Total` is new on every
     * collect pass, but the ADDRESS is the same object throughout the checkout, and this array on it
     * is whatever the last pass left behind. Rebuilding our entries from scratch — rather than
     * appending to them — is what stops the same fee being handed to the tax engine two, three, four
     * times and being TAXED that many times over.
     *
     * Surgically, though: a foreign taxable (a WEEE fee on the same address) is another module's
     * declaration to the same tax engine, and dropping it would untax that module's fee. We remove
     * only what we recognise as ours, by TAXABLE_TYPE.
     *
     * @param Address $address
     * @return array<int, array<string, mixed>>
     */
    private function taxablesOfOtherModules(Address $address): array
    {
        $taxables = $address->getAssociatedTaxables();
        if (!is_array($taxables) || $taxables === []) {
            return [];
        }

        $foreign = array_filter(
            $taxables,
            static fn ($taxable): bool => !is_array($taxable)
                || ($taxable[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE] ?? null) !== self::TAXABLE_TYPE
        );

        return array_values($foreign);
    }

    /**
     * Declare one fee to the tax engine: an amount, a quantity and a tax class — and no tax.
     *
     * A fee whose tax class is 0 ("None") is still declared, with class 0, and core taxes it at
     * nothing. Skipping it here would be us deciding the tax, which is precisely what this module
     * does not do.
     *
     * @param FeeInterface $fee
     * @param int $index
     * @param float $amount Display-currency amount.
     * @param float $baseAmount Base-currency snapshot from the aggregate.
     * @return array<string, mixed>
     */
    private function associatedTaxable(FeeInterface $fee, int $index, float $amount, float $baseAmount): array
    {
        return [
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE => self::TAXABLE_TYPE,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE => self::TAXABLE_TYPE . '_' . $index,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE => $amount,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE => $baseAmount,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_QUANTITY => 1,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID => $fee->getTaxClassId(),
            // The negotiated amounts of this module are ex-tax by definition (ADR-012), whatever the
            // catalog's price display is configured to do.
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_PRICE_INCLUDES_TAX => false,
            // No item to associate with: the fee belongs to the offer, not to a line of it.
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_ASSOCIATION_ITEM_CODE => null,
        ];
    }

    /**
     * The segment title: the fee's own label, or the labels of all of them.
     *
     * The label is negotiated data, not a UI string, so it is NOT passed through __() — translating
     * "Pallet deposit, 3 pallets" against the store's dictionary would be translating the offer.
     *
     * @param array<int, array<string, mixed>> $details
     * @return string
     */
    private function title(array $details): string
    {
        return implode(', ', array_column($details, FeeInterface::LABEL));
    }
}
