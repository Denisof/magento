---
stage: test
bolt: 006-pricing-extensions
created: 2026-07-12T22:45:00Z
---

## Test Report: pricing extensions (bolt 006)

### Summary

| Suite | Result |
|---|---|
| Unit | **320/320** (312 SalesProposal + 8 Api) |
| Integration | **107/107** (94 existing + 13 new, 652 assertions) |
| API functional | **33/33** |
| PSR-12 | clean |

**460 tests.** The 13 new integration tests run the **real totals pipeline** — real collectors, real
tax engine, real SalesRule — against a taxed, carried cart, not mocks. Two of them exist to keep the
harness itself honest (`testTheHarnessBuildsARealTaxedCarriedCart` proves the fixture cart is taxed
and carried *before* any claim is made on top of it).

### The gate this bolt had to pass

**The ADR-012 invariant, against a real taxed quote** — the precondition for the materializer
(bolt 007):

> `base_subtotal + fee segment == proposal.grand_total`, while `base_grand_total` legitimately
> exceeds it by tax + shipping.

Proven by `testNegotiatedMoneyIsIntactWhileTaxAndShippingRideOnTop` and
`testTheFeeSegmentAgreesWithTheAggregateItWasSnapshotFrom`. The invariant holds. Bolt 007 may build.

### Two bugs the real pipeline found that mocks could not

**1. The fee was charged twice (production bug, fixed here).** `TotalsCollector::collect()` runs
every collector over **every address** of the quote and sums each address's grand total into the
quote's. The billing address of a physical quote carries no items — and the collector wrote the fee
segment there too: `base_grand_total` came out at **238.50** where subtotal + fee + tax + shipping is
**213.50**. The overcharge was invisible to the FR-6 verification, because `base_subtotal` does not
move. Fixed with the guard every core money collector uses — bail out on an assignment with no items;
on the *items*, not the address type, because a virtual quote hangs its items off the billing address.
Pinned at both levels: unit (`testTheBillingAddressOfAPhysicalQuoteIsChargedNothing`) and integration
(the invariant tests now see one fee exactly).

**2. ADR-012's free-shipping claim was false (design defect, ADR amended).** The ADR stated that a
free-shipping rule still applies to a materialized quote. It does not: `no_discount` is core's single
flag for *no cart-rule benefit at all* — `OfflineShipping\...\FreeShipping::isFreeShipping()` skips
every flagged item before `processFreeShipping()` is reached. The isolating experiment
(`testCoreItselfRefusesFreeShippingToAnyItemFlaggedNoDiscount`) flags an ordinary cart **by hand**,
with no proposal and no plugin in the picture, and carriage stays paid — the flag alone is the cause,
not our wiring and not the fixture. The behavior is **kept** as a decision (the negotiated offer is the
complete agreement), and its visible cost is stated in the ADR amendment: a negotiated cart does not
receive a site-wide free-shipping promotion. Both halves are asserted so a future "fix" fails the
suite, not the customer.

*(Earlier in this bolt's test stage, the standards review also caught a false idempotence narrative —
the "€25 becomes €75" story. `TotalsCollector` allocates a fresh `Total` every pass, so the amount
cannot accumulate regardless of set-vs-add; the genuine cross-pass hazard is the **taxables array on
the Address**, which does survive. The unit test was rewritten to mirror production and verified to
fail with the strip removed: the fee's TAX would multiply, not the fee. Commit `dc031eb`.)*

### Success criteria

- [x] Taxable fee → quote shows fee + correct tax
      (`testTheFeeIsTaxedByCoreAndTheDeclaredTaxablesAreConsumed`, and per-class:
      `testSeveralFeesWithDifferentTaxClassesAreEachChargedAndEachTaxedCorrectly` — including the
      untaxed class-0 fee)
- [x] Active site-wide rule → materialized quote total = proposal total, regular cart discounted
      (`testAMaterializedQuoteIsExcludedFromASiteWideRuleAndAnOrdinaryCartIsNot`)
- [x] Collector idempotent across repeated `collectTotals()`
      (`testCollectingThreeTimesChangesNothing` integration;
      taxables strip-before-rebuild pinned in unit with a mutation-verified failure)
- [x] Ordinary carts pay one cached lookup and nothing else
      (`testAnOrdinaryCartHasNoFeeSegmentAndCostsOneCachedLookup`)
- [~] Fee on the **order**: by design there is no order-level collector and no core-table column
      (ADR-012) — the money reaches the order inside `base_grand_total`, and the fee line renders from
      the proposal via the `order_id` linkage (bolt 015). The end-to-end order proof is exercised where
      an order first exists: bolts 007/008.

### Verdict

Bolt 006 complete. The fee is collected once, taxed by core, invisible to ordinary carts, and cart
rules — all of them, free shipping included — keep their hands off a negotiated quote. The ADR-012
invariant holds against a real taxed quote, which is the gate bolt 007 was waiting on.
