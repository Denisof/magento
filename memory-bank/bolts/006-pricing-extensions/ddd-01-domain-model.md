---
stage: model
bolt: 006-pricing-extensions
created: 2026-07-12T15:20:00Z
---

## Static Model: pricing-extensions (bolt 006)

Two extension points into Magento's totals pipeline, and one job between them: **make the
materialized quote's negotiated money come out exactly equal to the proposal's.** FR-6's post-flight
check compares `quote.base_subtotal + <fee segment>` against the proposal's `grand_total` (ADR-012)
and aborts the whole activation on a mismatch — so if fees are missing, or a cart rule quietly
discounts the negotiated prices, activation fails and no customer can accept an offer at all. This
bolt is what makes bolt 007 possible.

Note what is deliberately NOT in that comparison: tax and shipping. They are added on top by Magento
and legitimately make `base_grand_total` larger than the proposal total — tax needs a shipping
address and shipping needs a carrier, and an offer is written before either exists (ADR-012).

### Prior decisions in force

- **ADR-002** — fees live as a JSON column on the aggregate, decoded once, in the model layer.
- **ADR-005** — the guard and the collectors ask `getByQuoteId()` on every cart operation; the
  answer is request-cached, and **the negative answer is cached too**. This bolt is the main
  beneficiary: the collector runs on *every cart in the shop*, and for almost all of them the
  answer is "not a proposal".

### The totals pipeline, as it actually is

Verified against the installed 2.4.7, not assumed:

| sort | collector | |
|---|---|---|
| 100 | `subtotal` | |
| 200 | `tax_subtotal` | |
| 225 | `weee` | *(the pattern we are following)* |
| **230** | **`salesproposal_fee`** | **← our fee segment lands here** |
| 300 | `discount` (SalesRule) | ← the one we must silence |
| 350 | `shipping` | |
| 450 | `tax` | ← taxes our fee, because we asked it to |
| 460 | `weee_tax` | |
| 550 | `grand_total` | sums everything above |

### The finding that halves this bolt

The story assumed a WEEE-style **two-collector** pattern: one to add the fee, a second (after tax)
to fold the fee's tax back in. Reading `Magento\Tax\Model\Sales\Total\Quote\Tax` shows that is not
necessary. `Tax::processExtraTaxables()` ends with:

```php
$total->addTotalAmount('tax', $taxDetails->getRowTax());
$total->addBaseTotalAmount('tax', $baseTaxDetails->getRowTax());
```

Core's tax collector **already folds an associated taxable's tax into the `tax` total**, which
`grand_total` (550) then sums. WEEE needs its second collector only for incl/excl-tax *display*
juggling — not to make the tax land.

**So: one collector, not two.** Stories 001 and 002 are two aspects of one class, and the second
one is three lines: put the fee into `$address->setAssociatedTaxables()` with its tax class, and
core does the arithmetic. Re-implementing tax here would violate the standing rule that Magento
stays the pricing engine.

### Domain Concepts

**The fee is a quote-level charge, not an item-level one.** That distinction decides the whole
design. WEEE hangs its taxables off *items* (`$item->setAssociatedTaxables()`), because a WEEE fee
belongs to a product. A proposal fee — a pallet deposit, a rush-handling charge — belongs to the
*offer*, and there is no item to hang it on. Magento has a seam for exactly this:
`Tax::mapQuoteExtraTaxables()` reads **`$address->getAssociatedTaxables()`**. That is the door for a
quote-level taxable, and it is the one we use.

**A fee is negotiated, therefore it is a snapshot.** The amounts come from the proposal aggregate
(base currency, ADR-002), never recomputed from configuration. If a merchant changes their handling
charge tomorrow, an offer sent yesterday still says what it said.

### Domain Services

**`ProposalFeeCollector`** (`AbstractTotal`, sort 230)

For a quote with no linked proposal — every ordinary cart in the shop — it does nothing and costs
nothing (the cached negative lookup). For a materialized quote:

1. `collect()` — set the fee amount from the proposal snapshot. A quote is collected many times
   (shipping estimate, payment step, place order), and the thing that survives those passes is not
   the `Total` — Magento builds a fresh one each pass and `AbstractTotal::collect()` zeroes our
   segment of it — but the **address**. See the correction below: the fee amount is safe by
   construction; the *taxables on the address* are what we have to rebuild.
2. Convert base → display (`PriceCurrency::convert`), mirroring FR-6's rule, and set both `amount`
   and `base_amount`.
3. Hand each fee to the tax engine as an **associated taxable** on the address, carrying its
   `tax_class_id` — and nothing else. We state the fee and its class; Magento decides the tax.
4. `fetch()` — return the segment for display, with the fee's negotiated **label**. A customer
   reading "Pallet deposit €25" and a customer reading "Fee €25" are having different conversations
   with the business.

A proposal with **zero fees** produces no segment at all, rather than an empty €0.00 line.

> **Correction — where idempotence actually lives.** An earlier draft of this document (and of the
> collector's docblocks) claimed the money bug was *accumulation of the fee amount*: "a collector that
> adds instead of assigns will quietly triple a €25 fee to €75". **That was wrong**, and it was wrong
> in a way that flattered us — it credited our `setTotalAmount()` for a guarantee the framework was
> already providing. `TotalsCollector::collectAddressTotals()` (line 249) allocates a **brand-new
> `Total` on every collect pass**, and `AbstractTotal::collect()` then *assigns* zero to our segment of
> it. The fee amount therefore cannot accumulate across passes whatever the collector does — even
> `addTotalAmount()` would produce the right number.
>
> The real hazard is one level up: the **`Address` is reused across passes**, and so is its
> `associated_taxables` array. Appending our taxables without stripping the previous ones declares the
> same fee to the tax engine again on every pass — two pallet deposits by the payment step, three by
> place-order — and it is the **TAX** on the fee that multiplies, not the fee. That is what WEEE guards
> against (`Weee.php:186`), and what `ProposalFee::taxablesOfOtherModules()` guards against here.
>
> **How it was caught:** a code review of the test suite, not a failing test — which is the point. The
> "idempotence" unit test reused a single `Total` across its three `collect()` calls, so
> `parent::collect()`'s zeroing hid everything; the test would have passed just as green with
> `addTotalAmount()` in place of `setTotalAmount()`. It was **vacuous**: it could not fail. It has been
> rewritten to mirror production (a fresh `Total` per pass, one shared address) and now asserts the
> invariant that actually bites — *exactly one taxable per fee on the address after three passes* —
> which fails loudly if the strip is removed.

**`SalesRuleExclusion`** — the answer to FR-8.

An automatic cart price rule ("10% off everything this week") applied to a materialized quote would
discount a price the sales side already negotiated down — the business would give the discount
twice, and the total would no longer match the proposal, so FR-6's verification would *abort the
activation*. The customer could not accept their own offer.

Magento's own mechanism for "this line is not discountable" is the item flag `no_discount`, which
both `Discount::collect()` (line 199) and `Validator` honor. So the exclusion is: for a materialized
quote, mark every item `no_discount` before the discount collector runs. Core then does all the
resetting and aggregation itself, and we re-implement none of it.

**Scope, stated precisely.** FR-8 says automatic rules must not stack **on negotiated prices**.
`no_discount` covers exactly that: item-level discounts. A rule offering *free shipping* still
applies — shipping is not part of the proposal's total (it is chosen later, at checkout), so it
cannot break the FR-6 verification, and a merchant who wants to offer free shipping on a negotiated
order is doing something reasonable. Coupons are a separate matter and are already refused by the
cart lock guard (unit 004). This is a decision, not an omission.

### Invariants added by this bolt

1. **Every ordinary cart pays nothing.** No fee segment, no extra query (cached negative lookup), no
   behavior change. A pricing extension that taxes the whole shop to serve a few carts is a bug.
2. **The collector is idempotent — on the address.** N runs of `collectTotals()` declare each fee to
   the tax engine exactly ONCE: our associated taxables are stripped and rebuilt every pass, because
   the address (unlike the `Total`) survives them. The fee *amount* needs no defence from us; the
   framework hands each pass a fresh `Total` and zeroes our segment of it.
3. **We never compute tax.** We declare a taxable and its class; `CommonTaxCollector` computes.
4. **A materialized quote receives no item-level discount**, so the negotiated price is the price.
5. **`quote.base_subtotal + <fee segment>` equals the proposal's `grand_total`** (ADR-012) — NOT
   `base_grand_total`, which legitimately carries tax and carriage on top. This is the whole point of
   the collector, and bolt 007's verification is what will hold us to it.

### Ubiquitous Language

- **Fee segment**: the totals line carrying the negotiated fees, between subtotal and tax.
- **Associated taxable**: the thing we hand the tax engine — an amount plus a tax class, no tax.
- **Not discountable**: a materialized quote's items; the price was already negotiated.

### Story Coverage

- ✅ 001-custom-fee-totals-collector: the collector, idempotence, zero cost for ordinary carts, quote→order
- ✅ 002-fee-tax-integration: associated taxables on the **address** (not the item), tax class per fee
- ✅ 003-salesrule-exclusion: `no_discount` on the items of a materialized quote
