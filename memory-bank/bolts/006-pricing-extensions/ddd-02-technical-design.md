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

    if ($assignment->getItems() === []) {
        return $this;                                    // the BILLING address — see below
    }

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

**One assignment carries the goods, and the fee belongs to it — or the customer pays it twice.**
`TotalsCollector::collect()` runs every collector over **every address of the quote** and then **sums
each address's grand total into the quote's**. A physical quote has two addresses, and the billing one
holds no items: its assignment is empty. A collector that writes the fee there as well charges it
twice — €25 of fees arrive at the order as €50 — and **`base_subtotal` does not move**, so the FR-6
verification passes and the overcharge ships. Every core collector that handles money guards this the
same way, on the assignment's *items* and never on the address type: `Subtotal`, `Tax`, `Shipping` and
SalesRule's `Discount` all bail out on an empty assignment. It is the items and not the address type
because a **virtual** quote has no shipping address at all and hangs its items off the billing one — an
address-type check would then charge the fee to nobody. (Caught by the bolt-006 integration tests:
`base_grand_total` came out at 238.50 where subtotal + fee + tax + shipping is 213.50.)

**Idempotence — a money bug, but not the one we first named.** A quote is collected many times per
checkout (shipping estimate, payment step, place order). What matters is what survives a pass.

- **The fee amount is safe, and not because of us.** `TotalsCollector::collectAddressTotals()`
  (line 249) allocates a **brand-new `Total`** from the total factory on *every* collect pass, and
  `AbstractTotal::collect()` then *assigns* zero to our segment of it (`_setAmount(0)` →
  `$total->setTotalAmount($code, 0)`). The amount cannot accumulate across passes **whatever this
  collector does** — `addTotalAmount()` would produce the same €25. We still use `setTotalAmount()` /
  `setBaseTotalAmount()` (**assign**), because stating a known total is clearer than accumulating onto
  a zero someone else was relied upon to set — but that is a readability choice, not a safety one, and
  it must not be sold as one.
- **The taxables on the address are NOT safe, and that is ours to get right.** The `Address` object
  *is* reused across passes, and so is its `associated_taxables` array. Appending our taxables without
  stripping the previous ones declares the same fee to the tax engine once per pass — and it is the
  **TAX** on the €25 fee that doubles and triples, not the fee. Hence the `array_filter` below.

> **Correction.** The original text of this section asserted the opposite: that "a collector that
> accumulates would have tripled a €25 fee to €75". That is false — the framework structurally
> prevents it. The claim was caught in a **code review of the test that supposedly proved it**: that
> test reused one `Total` across its three `collect()` calls, so `parent::collect()`'s zeroing masked
> the difference and the test would have passed identically with `addTotalAmount()`. A test that
> cannot fail proves nothing. It has been rewritten to mirror production (fresh `Total` per pass, one
> shared address) and now asserts the invariant that genuinely bites: **exactly one taxable per fee on
> the address after three passes**.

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

Note the `array_filter`: we **remove our own taxables from a previous pass** before adding them —
**this is the load-bearing line of the whole collector**, because the address (unlike the `Total`)
lives across passes, and appending here would tax the same fee twice, then three times. WEEE does
exactly this, for exactly this reason (`Weee.php:186`). Note also that it strips *ours only*, by
`KEY_ASSOCIATED_TAXABLE_TYPE`: clearing the array wholesale would untax a WEEE fee declared on the
same address by the module next door. We state the fee and its tax class; **Magento decides the
tax**. A fee with tax class 0 ("None", ADR-012's sibling correction in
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

**Scope, stated precisely — and it is WIDER than FR-8 asked for (ADR-012, amended).** `no_discount`
does *not* mean "no item discount". It is Magento's single flag for **"this line receives no cart-rule
benefit"**, and **free shipping is one of those benefits**: free shipping lives in
`Magento_OfflineShipping`, not in `Magento_SalesRule`, and
`OfflineShipping/Model/Quote/Address/FreeShipping.php:45` skips every `no_discount` item before
`processFreeShipping()` is ever reached. So a **free-shipping rule does NOT apply to a materialized
quote**.

That is the **decision** (ADR-012's amendment): we keep core's semantics. A materialized proposal is
the complete commercial agreement, and no automatic rule adds to it. Carving free shipping back out
would mean lowering the flag between the discount collector (300) and the shipping collector (350) —
fragile, and it breaks the day core reorders the pipeline. **The cost, stated:** a customer with a
negotiated quote does not receive a site-wide free-shipping promotion that an ordinary customer
receives.

Coupons are refused by the cart lock guard (unit 004), not here.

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

1. **Idempotence**: three collect passes — each with a **fresh `Total`**, as `TotalsCollector` really
   does, over one shared address — leave the fee identical AND leave **exactly one associated taxable
   per fee** on the address. The second half is the half that can fail: it is what stops the tax on the
   fee being charged once per pass. (Verified by deleting the strip and watching the test go red.)
2. **Ordinary carts pay nothing**: no fee segment, no extra query beyond the cached negative lookup,
   totals byte-identical to a store without the module.
3. **Tax**: a fee with a taxable class produces the correct tax **computed by core**, folded into the
   `tax` total, and thence into `base_grand_total`. A fee with class 0 is taxed at nothing.
4. **The negotiated invariant (ADR-012)**: in a store **with tax configured and a carrier selected**,
   `base_subtotal + fee segment == proposal.grand_total`, while `base_grand_total` legitimately
   exceeds it by tax + shipping. And `base_grand_total` is **subtotal + fee + tax + shipping exactly** —
   the fee is charged **once**. (The collector must bail out on a shipping assignment with no items, or
   it also writes the fee to the BILLING address, whose grand total `TotalsCollector::collect()` sums
   into the quote's: the fee is then charged twice, and `base_subtotal` does not move, so the check in
   the line above still passes and the overcharge ships.)
5. **SalesRule**: with an active site-wide 10% cart rule, a materialized quote shows **zero item
   discount** and its negotiated total is intact; **a regular cart still gets its 10%**.
6. **Free shipping does NOT apply** to a materialized quote — and a regular cart **does** get it
   (ADR-012, amended). `no_discount` is core's flag for *no cart-rule benefit at all*, not for *no item
   discount*: `OfflineShipping/Model/Quote/Address/FreeShipping.php:45` skips every flagged item before
   `processFreeShipping()` is reached. Both halves are asserted, so lowering the flag fails the suite
   rather than the customer. **Original verification item 6 said the opposite and was wrong.**
7. Order: the fee reaches `sales_order.base_grand_total` and renders as a labelled line, with **no
   schema change**.
8. `setup:upgrade`, `di:compile`, PHPCS green; the existing 405 tests stay green.
