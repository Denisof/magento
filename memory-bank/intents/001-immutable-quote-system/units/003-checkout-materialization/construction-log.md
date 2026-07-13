---
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
started: 2026-07-12T23:00:00Z
---

# Construction Log: 003-checkout-materialization

## Entries

- **2026-07-12T23:00:00Z**: 007-checkout-materialization started - Stage 1: Domain Model
- **2026-07-13T07:50:00Z**: 007-checkout-materialization completed - All 5 stages done.
  Delivered: ProposalMaterializer (the coordinator: one transaction, one order),
  ActivationPreflight (five audited gates, all before the transaction), QuoteBuilder
  (deactivate-kept, fresh cart, converted custom prices under super mode), TotalVerifier
  (base_subtotal + fee == grand_total, explicit epsilon — ADR-012), di.xml preference,
  ErrorCode materialization block. Design-gate outcomes: the ADR-007 amendment (bounded
  dispatch-before-outer-commit — atomicity wins), every pre-flight refusal audited (not
  only salability), fully-virtual quotes refused explicitly.
  Close-out added the two missing verification-list tests: differing display currency
  against a real 7.0000 CNY rate (base money untouched, display on custom_price — core's
  tax collector rewrites quote_item.price to BASE after collect, worth knowing), and a
  live site-wide cart rule that bites the same customer's ordinary cart while the
  materialized one stays to-the-cent intact. The Luma sample rules are live in this
  installation: keep control carts under $200 or "20% off every $200+" stacks into your
  expected numbers.
  Tests: TOTAL_MISMATCH rollback proven as a genuine level-1 rollback (@magentoDbIsolation
  disabled — the framework's wrapper would have made it a no-op decrement), zero trace
  proven from the table: no quote row, NULL linkage, status open, previous cart active.
- **2026-07-13T08:00:00Z**: 008-checkout-materialization started - Stage 1: Domain Model
- **2026-07-13T09:40:00Z**: 008-checkout-materialization completed - unit 003 COMPLETE.
  Delivered: the materializer's activated branch (switch via new CartSwitcher — the one
  home of "which cart is active", QuoteBuilder now delegates its deactivation there;
  re-materialize when the cart is GONE per ADR-013's corrected AC: gates 3-5, build,
  relink, verify, NO transition), and Observer/OrderPlacedObserver on
  checkout_submit_all_after (activated → ordered through the state machine, order_id
  stamped, salesproposal_ordered exactly once, never throws into a paid checkout).
  Re-enable dispatches NO event by recorded decision (ADR-008: no transition happened,
  so nothing may be announced); the switch and the rebuild go to the operational log.
  Expiry is NOT re-checked on re-enable (ADR-009: the predicate is open-only — an
  accepted offer does not lapse out of its own cart).
  **Found and fixed a bolt-007 gap**: the verified fee-inclusive totals were never
  persisted (the builder saved pre-linkage, the verifier collected in memory only), so
  the quote row said 160 while the offer said 185 until the next save. The re-enable
  byte-identity test caught it; persistVerifiedTotals() now saves the proven numbers
  inside the transaction on both paths.
  Proven end to end: a real placeOrder on a materialized quote — order.base_subtotal +
  fees == proposal.grand_total, extension attributes name the offer, and the lock
  releases NATURALLY (assertMutable stops refusing) because it was always derived, never
  stored.
- **2026-07-13T18:20:00Z**: 019-checkout-materialization started - Stage 1: domain-model
  (revision 2: re-enable as accepted → enabled transition + auto-demotion; disable/resume
  shopping, FR-17). Prior-ADR constraints: ADR-007 (+in-transaction amendment), ADR-008,
  ADR-009, ADR-013, ADR-015 as amended (bolt 018).
- **2026-07-13T19:10:00Z**: 019-checkout-materialization stage-complete - implement → test
  (ProposalDisabler + resumeOrdinaryCart + materializer three-path rework + demotion behind
  a FOR UPDATE locking read + status-conditional terms gate + disable contract/error codes)
- **2026-07-13T19:20:00Z**: 019-checkout-materialization stage-complete - test → done.
  Gates: 501/501 unit, 157/157 integration (4 new round-trip/demotion/refusal tests),
  7/7 touched API tests, PHPCS clean. Corrections: FR-17 maps to 409 (ADR-011), not 400.
  Environment finding: the sandbox leaks quote rows across runs (pre-existing — ReEnableTest
  leaks too); contained by per-test purge in the new tests.
