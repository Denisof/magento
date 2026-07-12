---
stage: design
bolt: 006-pricing-extensions
created: 2026-07-12T15:55:00Z
---

## Technical Design: pricing-extensions (bolt 006)

### The pipeline we are inserting into

```text
100  subtotal              (negotiated prices, via setCustomPrice — bolt 007 puts them there)
200  tax_subtotal
230  salesproposal_fee  ← OUR COLLECTOR: fee amount + associated taxables on the ADDRESS
300  discount (SalesRule)  ← silenced for materialized quotes (no_discount on items)
350  shipping
450  tax                   ← taxes our associated taxables and folds the tax into `tax`
550  grand_total           ← sums everything
```

**One collector, not two.** `Tax::processExtraTaxables()` ends with
`$total->addTotalAmount('tax', $taxDetails->getRowTax())` — core already folds an associated
taxable's tax into the tax total. WEEE's second collector exists for incl/excl-tax display juggling,
not to make the tax land. We do not need it, and re-implementing tax would break the standing rule
that Magento stays the pricing engine.

### `Model\Total\Quote\ProposalFee extends AbstractTotal` (sort 230)

```php
public function collect(Quote $quote, ShippingAssignmentInterface $assignment, Total $total): self
{
    parent::collect($quote, $assignment, $total);        // resets amount/base to 0

    $proposal = $this->proposalRepository->getByQuoteId((int)$quote->getId());
    if ($proposal === null || $proposal->getFees() === []) {
        return $this;                                    // every ordinary cart lands here
    }
    ...
}
```

**Every ordinary cart in the shop runs this method.** It must cost nothing: one request-cached
lookup whose *negative* answer is cached (ADR-005), and an early return. A pricing extension that
taxes the whole shop to serve a handful of carts is a bug, not a feature.

**Idempotence — a money bug, not a nicety.** A quote is collected many times per checkout (shipping
estimate, payment step, place order). We use `setTotalAmount()` / `setBaseTotalAmount()`
(**assign**), never `addTotalAmount()` (**accumulate**). `parent::collect()` additionally zeroes the
address amounts. A collector that accumulates would have tripled a €25 fee to €75 by the time the
order is placed — and the FR-6 verification would then abort the activation of a perfectly good
offer.

**Currency.** Fees are base-currency snapshots on the aggregate (ADR-002). `base_amount` is the
snapshot; `amount` is `PriceCurrency::convert()`ed to display — the same rule FR-6 applies to item
prices, so the two cannot disagree.

**Associated taxables — on the ADDRESS, not the item.** This is the crux. WEEE hangs taxables off
items (`$item->setAssociatedTaxables()`) because a WEEE fee belongs to a product. A pallet deposit
belongs to the *offer*; there is no item to hang it on. `Tax::mapQuoteExtraTaxables()` reads
`$address->getAssociatedTaxables()` — that is the door for a quote-level taxable:

```php
$taxables = $address->getAssociatedTaxables() ?? [];
$taxables = array_filter($taxables, fn($t) => $t[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE] !== self::TAXABLE_TYPE);
foreach ($proposal->getFees() as $i => $fee) {
    $taxables[] = [
        KEY_ASSOCIATED_TAXABLE_TYPE          => self::TAXABLE_TYPE,           // 'salesproposal_fee'
        KEY_ASSOCIATED_TAXABLE_CODE          => self::TAXABLE_TYPE . '_' . $i,
        KEY_ASSOCIATED_TAXABLE_UNIT_PRICE    => $displayAmount,
        KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE => $fee->getAmount(),
        KEY_ASSOCIATED_TAXABLE_QUANTITY      => 1,
        KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID  => $fee->getTaxClassId(),
        KEY_ASSOCIATED_TAXABLE_PRICE_INCLUDES_TAX => false,
        KEY_ASSOCIATED_TAXABLE_ASSOCIATION_ITEM_CODE => null,
    ];
}
$address->setAssociatedTaxables($taxables);
```

Note the `array_filter`: we **remove our own taxables from a previous run** before adding them, for
the same idempotence reason — WEEE does exactly this (`Weee.php:186`). We state the fee and its tax
class; **Magento decides the tax**. A fee with tax class 0 ("None", ADR-012's sibling correction in
bolt 004) is still added to the totals but declared with class 0, and core taxes it at nothing.

**`fetch()`** returns the segment for display, carrying the **negotiated label** — "Pallet deposit
€25", not "Fee €25". A proposal with no fees returns nothing, rather than an empty €0.00 line.

### `Plugin\SalesRule\ExcludeMaterializedQuotes` (FR-8)

An automatic rule ("10% off this week") on a materialized quote would discount a price the sales
side already negotiated down — the business pays the discount twice, and the total no longer matches
the proposal, so FR-6 **aborts the activation** and the customer cannot accept their own offer.

Magento's own mechanism for "this line is not discountable" is the item flag `no_discount`, honored
by `Discount::collect()` (line 199) and by `Validator`. So:

```php
public function beforeCollect(Discount $subject, Quote $quote, ShippingAssignmentInterface $a, Total $t): ?array
{
    if ($this->proposalRepository->getByQuoteId((int)$quote->getId()) !== null) {
        foreach ($quote->getAllItems() as $item) {
            $item->setNoDiscount(true);
        }
    }
    return null;
}
```

Core then does all the resetting and aggregation itself; we re-implement nothing. Same cached
lookup, same zero cost for ordinary carts.

**Scope, stated precisely (ADR-012).** FR-8 says rules must not stack **on negotiated prices**.
`no_discount` excludes *item* discounts — exactly that. A **free-shipping** rule still applies:
shipping was never negotiated, sits outside the proposal's total by definition, and a merchant
waiving carriage on a negotiated order is doing something sane. Coupons are refused by the cart lock
guard (unit 004), not here. This is a decision, not an omission.

### The fee on the order — and why no core table changes (ADR-012)

- **The money** reaches the order by itself: `Grand::collect` sums our segment into
  `quote.base_grand_total`, and `fieldset.xml` copies `grand_total`/`base_grand_total` quote → order.
- **The line** is rendered from the proposal, looked up by the `order_id` linkage we already own —
  one indexed, request-cached read. `Model\Order\FeeTotal` (an order-totals block) reads the fees and
  renders them.
- **No column on `sales_order`.** WEEE adds columns to four core tables; the standing rule forbids
  that, and the fee already lives in our aggregate (ADR-002). This is what "extension data belongs in
  the module's own aggregate" means when it is actually applied.
- **Consequence, enforced in bolt 008**: a proposal in `ordered` status cannot be deleted, or the
  order keeps a charge its display can no longer explain.

### Files

```text
Vendor/SalesProposal/
├── etc/sales.xml                                  quote totals: salesproposal_fee @ 230
├── etc/di.xml                                     + the SalesRule plugin
├── Model/Total/Quote/ProposalFee.php              the collector (fee + associated taxables)
├── Plugin/SalesRule/ExcludeMaterializedQuotes.php no_discount on a locked quote's items
├── Block/Order/Fee.php  +  view/frontend/…        the order's fee line, read from the proposal
└── Test/Unit/… + Test/Integration/…
```

### Verification (Stage 4/5 exit checks)

1. **Idempotence**: `collectTotals()` three times → the fee is identical each time (the test that
   would have caught a €25 fee becoming €75).
2. **Ordinary carts pay nothing**: no fee segment, no extra query beyond the cached negative lookup,
   totals byte-identical to a store without the module.
3. **Tax**: a fee with a taxable class produces the correct tax **computed by core**, folded into the
   `tax` total, and thence into `base_grand_total`. A fee with class 0 is taxed at nothing.
4. **The negotiated invariant (ADR-012)**: in a store **with tax configured and a carrier selected**,
   `base_subtotal + fee segment == proposal.grand_total`, while `base_grand_total` legitimately
   exceeds it by tax + shipping.
5. **SalesRule**: with an active site-wide 10% cart rule, a materialized quote shows **zero item
   discount** and its negotiated total is intact; **a regular cart still gets its 10%**.
6. **Free shipping still applies** to a materialized quote (the documented scope of FR-8).
7. Order: the fee reaches `sales_order.base_grand_total` and renders as a labelled line, with **no
   schema change**.
8. `setup:upgrade`, `di:compile`, PHPCS green; the existing 405 tests stay green.
