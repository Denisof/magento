---
bolt: 006-pricing-extensions
created: 2026-07-12T15:45:00Z
status: accepted
superseded_by: null
---

# ADR-012: Immutability is about the offer, not the transaction — and the verification pins the negotiated money, not the grand total

## Context

Two clauses were approved into the requirements at Checkpoint 2 and would each have been fatal.
Neither had been implemented — the materializer and the guard are still contracts with no bodies —
so both were caught at the last cut line where fixing them is free.

**The money.** FR-6 said: *"collected `quote.base_grand_total` equals proposal `grand_total` or the
whole operation aborts."* But those two numbers are not the same kind of number:

```
proposal.grand_total   = Σ(qty × negotiated_price) + Σ(fees)      // base currency, PRE-tax, no shipping
quote.base_grand_total = subtotal + fees + tax + shipping − discounts
```

(The first is `ProposalRepository::recomputeTotals`, bolt 002. The second is `Grand::collect`, which
sums *every* total segment.) They can be equal only in a store with no tax and no carriage. **In any
real store, every activation would have aborted — no customer could ever accept an offer.**

And it cannot be fixed by putting tax into the proposal: **tax depends on the shipping address**,
which does not exist when a sales rep composes an offer. A proposal is an offer for goods, not a tax
assessment.

**The guard.** FR-7 listed `ShippingInformationManagementInterface::saveAddressInformation` and
`BillingAddressManagementInterface::assign` among the *blocked* seams. Those are the checkout:
`POST /V1/carts/mine/shipping-information` is the shipping step; billing-address assign is the
payment step. Blocking them means the customer accepts the offer and then **cannot enter an address,
cannot choose a carrier, and cannot reach payment.** FR-9 requires "customer completes standard
checkout on the locked cart" — the lock would have prevented the very purchase it exists to enable.

## Decision

**1. The verification pins the negotiated money.**

```
quote.base_subtotal + <fee segment base amount>  ==  proposal.grand_total
```

Tax and shipping are Magento's to add on top and are excluded from the comparison.

**2. Immutability is about the offer, not the transaction.**

| Guard **blocks** — changes the offer | Guard **allows** — completes the purchase |
|---|---|
| `CartItemRepository::save/deleteById` (items, qty, and the `custom_price`-wipe path) | shipping address + carrier (`saveAddressInformation`) |
| `CouponManagement::set/remove` | billing address (`assign`) |
| `Quote::merge` + `load_customer_quote_before` | payment (never intercepted, as before) |
| admin "Create New Order" item edits | |

**3. No schema changes, and none are needed** — see Consequences.

## Rationale

**On the money.** The module exists to protect *negotiated prices*. Tax is statutory and shipping is
chosen by the customer at checkout; neither was ever negotiated, and neither can be known when the
offer is written. Verifying the whole grand total conflates "the price we agreed" with "what the
state and the carrier charge", and the conflation does not merely produce a wrong number — it
produces an abort, every time.

Pinning `subtotal + fees` verifies exactly the money that was promised, and it verifies it *after* a
full `collectTotals()`, so it still catches the failure the check was written for: a `custom_price`
silently wiped, a cart rule stacking a discount on a negotiated line, a fee that failed to collect.

**On the guard.** A locked cart whose owner cannot pay for it is not immutable; it is broken. The
distinction that makes the lock coherent is: *what was agreed* (items, quantities, prices, fees)
versus *how it is fulfilled* (where it ships, by whom, paid how). Nothing in the second column can
touch the first — item prices are pinned by `setCustomPrice()` and defended by the item-repository
seam, and an address moves only tax and carriage, which sit outside the proposal's total *by
definition* under decision 1. The two decisions hold each other up.

**On why this was not caught earlier.** Both clauses read plausibly. "Verify the grand total" sounds
*more* rigorous than verifying a part of it; "lock the addresses" sounds *more* immutable than
locking only the items. Both are the stricter-sounding option, and both are wrong — a reminder that
in a design review, "stricter" is not a synonym for "safer".

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Keep `base_grand_total` and include tax + shipping in the proposal total | One number, verified whole | Tax needs the shipping address; shipping needs the carrier. Neither exists at proposal time. It would require the sales rep to know where the customer will ship *before* the customer decides | Physically impossible, not merely inconvenient |
| Keep the addresses locked; the materializer pre-populates address + carrier from the customer's defaults | Maximum literal immutability | A customer with no default address cannot check out at all; one who wants a different delivery address is stuck; a carrier chosen for them may not be the one they want to pay for. Solves a problem nobody has, at the cost of a checkout that half the customers cannot complete | The lock would be enforcing something the business never negotiated |
| Verify the grand total but subtract tax and shipping back out | Keeps FR-6's literal wording | Reconstructing "grand total minus tax minus shipping minus discounts" is exactly `subtotal + fees`, arrived at by a longer and more fragile road | Same answer, more ways to get it wrong |
| Add fee columns to `sales_order` (the WEEE pattern) | Conventional; core does it | Violates the standing rule against modifying core tables — and is unnecessary (see below) | Not needed, and forbidden |

## Consequences

### Positive

- Activation can actually succeed, in a store with tax and carriage — i.e. in a store
- Checkout can actually complete, which is what FR-9 asked for all along
- The verification still catches every failure it was written to catch (wiped custom price, stacked
  discount, uncollected fee), because those all move `subtotal + fees`
- **No schema changes.** The fee reaches the order without a single column on a core table: it is
  summed into `quote.base_grand_total`, which `fieldset.xml` copies quote → order, and the fee *line*
  is rendered from the proposal via the `order_id` linkage the module already owns. WEEE spreads one
  fee across four core tables; we keep it in the row we own. That is what "extension data belongs in
  the module's own aggregate" means when it is actually applied.

### Negative

- The customer's final bill is larger than the proposal's total (by tax and shipping). That must be
  *shown* clearly — the proposal detail view and the checkout must not look like the price changed.
  A UI concern for unit 007, and a real one.
- **A materialized quote receives NO cart-rule benefit at all — free shipping included.** See the
  amendment below; this bullet originally claimed the opposite, and the claim was false.

### Amendment (2026-07-12) — free shipping does NOT survive `no_discount`, and we accept that

**What this ADR originally said**, as a stated decision: *"A rule offering **free shipping** still
applies to a materialized quote. `no_discount` (FR-8) excludes *item* discounts... Shipping was never
negotiated, and a merchant waiving carriage on a negotiated order is doing something sane."*

**It is false.** `no_discount` does not mean "no item discount". It is Magento's single flag for
**"this line receives no cart-rule benefit"**, and free shipping is one of those benefits. Free
shipping is not implemented in `Magento_SalesRule` at all — it lives in `Magento_OfflineShipping`, and
`OfflineShipping/Model/Quote/Address/FreeShipping.php:45` opens its loop with:

```php
foreach ($items as $item) {
    if ($item->getNoDiscount()) {
        $addressFreeShipping = false;
        $item->setFreeShipping(false);
        continue;                    // processFreeShipping() is never reached
    }
```

Every item of a materialized quote carries the flag, so every item is skipped, and the shipping
address comes out with `free_shipping = 0`.

**Measured**, three carts, same store, same active site-wide free-shipping rule, same product, same
negotiated prices — the only variable is the flag:

| cart | `no_discount` | `base_shipping_amount` | `free_shipping` |
|---|---|---|---|
| ordinary | not set | **0.00** | 1 |
| ordinary, flagged **by hand** (this module not involved at all) | set | **10.00** | 0 |
| materialized (the plugin sets it) | set | **10.00** | 0 |

The second row is the one that settles the cause: with no proposal, no plugin and no module in the
picture, the flag alone refuses the free shipping. It is core's meaning of the flag, not our wiring
and not a broken fixture.

**The decision: we keep core's semantics.** A materialized proposal is the *complete commercial
agreement* — the sales rep's negotiated prices ARE the deal — and no automatic cart rule adds benefits
on top of it, free shipping included. The alternative is to lower the flag between the discount
collector (300) and the shipping collector (350) so that carriage slips through: that fights the
framework to hand back a benefit nobody negotiated, and it breaks the day core reorders the pipeline
or another module reads the flag.

**The cost, stated rather than hidden:** a customer holding a negotiated quote does **not** receive a
site-wide free-shipping promotion that an ordinary customer would receive. That is a visible product
consequence and a deliberate trade-off, not an oversight. If the business wants promotions to reach
negotiated carts, that is a feature with its own design — it is not a bug fix.

**How it was caught:** an integration test written straight from this document's own verification list
(item 6, "Free shipping still applies to a materialized quote"). The verification list asserted the
opposite of reality; the test believed the document, ran the real totals pipeline, and the document
lost. Both halves are now pinned by
`Test\Integration\Plugin\SalesRule\ExcludeMaterializedQuotesTest` — the materialized quote pays for
carriage, an ordinary cart does not — so the day someone "fixes" this by lowering the flag, the suite
says so.

### The assumption this made explicit

Verifying `base_subtotal` only works if `base_subtotal` *is* `Σ(qty × negotiated_price)` — and it is,
**provided catalog prices are configured tax-exclusive**. `Tax\...\Subtotal::collect()` reads
`priceIncludesTax($store)`, and in a tax-inclusive store Magento extracts the tax from the entered
price, so the two would no longer be equal and the check would abort every activation for a reason
that has nothing to do with the offer.

A negotiated price in this module means an **ex-tax** price — the B2B norm, and what "negotiated
prices in website base currency" has meant since CP1. That was an *unstated* assumption, and unstated
assumptions are how both of the bugs above happened. It is now a **pre-flight refusal** in the
materializer, standing next to the currency-drift check: a tax-inclusive store is refused at the
door, with a reason, rather than failing obscurely at verification. Supporting such stores is an
extension path, not a bug fix — it needs a decision about what a negotiated price *means* there.

### Risks

- **A proposal in `ordered` status must not be deletable.** The order's grand total contains the fee,
  and the fee *line* is rendered from the proposal — delete the proposal and the order keeps a charge
  its display can no longer explain. `ProposalRepository::delete`/`deleteById` are currently
  unconditional; this rule lands with bolt 008 (the order observer) and is added to unit 003's story.
- Someone reads the guard's seam list and "hardens" it by re-adding the address seams. This ADR is
  the answer, and the FR-7 acceptance criteria now demand a test that a customer **can** complete
  checkout on a locked cart — so the regression fails the suite rather than the customer.

## Related

- **Requirements**: FR-6 (verification formula), FR-7 (seam list), FR-8 (rule exclusion scope), FR-9 (checkout + no-delete-when-ordered), FR-11 (fee on the order)
- **Stories**: 003-total-verification-rollback, 005-order-placed-observer (unit 003); 004-address-and-shipping-seams (unit 004); 001-custom-fee-totals-collector, 003-salesrule-exclusion (unit 005)
- **Previous ADRs**: ADR-002 (fees on the aggregate — why no core column is needed), ADR-005 (the request-cached linkage lookup both the guard and the collector ride on)
