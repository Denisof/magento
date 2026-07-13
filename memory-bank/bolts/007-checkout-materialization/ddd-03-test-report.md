---
stage: test
bolt: 007-checkout-materialization
created: 2026-07-13T07:45:00Z
---

## Test Report: checkout-materialization (bolt 007)

### Summary

| Check | Result |
|---|---|
| Unit tests (whole module) | **424/424 passed**, 1047 assertions |
| — of which materializer unit tests | 21 (4 classes, `Test/Unit/Model/Materializer`) |
| Integration tests (whole module) | **133/133 passed** (131 pre-existing + 2 added at this close-out) |
| — of which `ProposalMaterializerTest` (integration) | 12 tests, 57 assertions |
| PSR-12 | clean |
| Coverage vs ddd-02's 18-point verification list | complete (mapping below) |

Commands (host PHP is 8.4 without intl; only the ddev results count):

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist \
    app/code/Vendor/SalesProposal/Test/Unit app/code/Vendor/SalesProposalApi/Test/Unit
ddev exec bash -c 'cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration'
```

### What the suites prove, invariant by invariant

**The negotiated money is pinned (ADR-012), before and after checkout.**
`ProposalMaterializerTest::testNegotiatedInvariantHoldsBeforeAndAfterCheckout` (integration) drives the
real `ProposalMaterializer` and asserts `round(base_subtotal + base_salesproposal_fee_amount) ==
proposal.grand_total` twice: at materialization time (no address, no carrier — tax and shipping are
zero) and again after a Californian address and `flatrate_flatrate` are chosen — where
`base_grand_total` legitimately *exceeds* the offer by exactly tax + shipping while the pinned equality
still holds. This is the pre-checkout case bolt 006 could not prove on a hand-built quote.

**TOTAL_MISMATCH → full rollback, zero trace (story 003 — the test this bolt exists for).**
`ProposalMaterializerTest::testPostFlightMismatchRollsBackLeavingNoTrace` (integration,
`@magentoDbIsolation disabled` so the rollback under test is a genuine level-1 rollback, not a no-op
decrement inside the framework's wrapping transaction). The drift is manufactured through the
shared-repository hazard the totals harness documents: the materializer gets a private repository
instance, so the fee collector — holding the shared one — never sees the linkage, collects the fee as
zero, and `base_subtotal + 0 ≠` the fee-inclusive grand total. The real `TotalVerifier` throws
`ProposalValidationException(total_mismatch)`, and afterwards the test proves all four zero-trace
properties from the database: **no quote row persists, `materialized_quote_id` is NULL, status is still
`open`, and the customer's previous cart is active again**. The unit-level twin
(`testAVerificationMismatchRollsBackAndInvalidatesTheIdentityMap`) additionally proves the ADR-005
hygiene: the in-memory linkage is nulled and `ProposalRepository::invalidate()` closes the identity-map
key the rolled-back DB no longer backs.

**Mid-sequence failure behaves identically (story 003 AC3).**
`testMidSequenceThrowRollsBackEverything` injects the failure at the *last* step inside the transaction
(the real `FailingStateMachine` support double) — after build and linkage — and proves the same
zero-trace outcome plus the wrapped `materialization_failed` domain exception with the cause chained
(`testAnUnexpectedFailureIsRolledBackAndWrappedWithTheCauseChained` at unit level; the three declared
contract exceptions pass through unwrapped, `testNoSuchEntityPassesThroughUnwrapped`).

**The five pre-flight gates refuse cleanly, audited, before any transaction (story 002).**
Integration: `testWrongStatusIsRefused` (InvalidTransitionException, nothing materialized),
`testExpiredProposalIsRefused` (ADR-009 read-time refusal of a still-`open` row past `expires_at`),
`testCurrencyDriftIsRefused` (`currency_mismatch`), `testTaxInclusiveStoreIsRefused`
(`tax_inclusive_not_supported`, `price_includes_tax=1` fixture),
`testOutOfStockLineIsRefusedAuditedAndLeavesQtyUntouched` — a 5000-qty line against a 1000-qty stock is
refused with `sku_not_salable`, exactly one audit line with `result: blocked` is written by the real
observer through the real logger, and the negotiated qty in `sales_proposal_item` is untouched (never
silently reduced). Unit: `ActivationPreflightTest` covers gate order (cheap gates before MSI),
every-refusal-audited (design-gate decision extending story 002's salability-only wording), and the
all-failing-SKUs-in-one-message rule.

**The build is deactivate-kept, fresh, ordered, converted (story 001).**
Integration: `testActivationDeactivatesTheKeptCartAndActivatesViaTheStateMachine` (old cart row kept
with `is_active=0`, fresh active quote, linkage + `activated_at` + status all persisted),
`testActivationWithNoPreExistingCart` (edge, not error). Unit: `QuoteBuilderTest` proves the
deactivate-before-create order, super-mode custom pricing, core-refusal handling, insertion in the
aggregate's sort order, and the fully-virtual refusal (`quote_fully_virtual`, the design-gate
out-of-scope made explicit).

**FR-6 currency conversion against a real rate (bolt success criterion #1) — added at this close-out.**
`testConvertedCustomPriceWithDifferingDisplayCurrency`: store displays CNY at 7.0000 to the USD base
(`Magento/Directory/_files/usd_cny_rate.php`). Each line carries the CONVERTED price as its
`custom_price` (280.00 / 560.00 CNY) while `base_price` and `base_row_total` equal the negotiated base
numbers exactly (40.00 / 80.00 USD) — and, pre-checkout, `base_grand_total` *is* the proposal total.
`quote_item.price` is asserted as base deliberately: core's own tax collector rewrites it to the base
amount after collect (`CommonTaxCollector::updateItemTaxInfo`, "The price should be base price"). The
same test hands the items over in reversed array order and proves the quote lines follow the negotiated
`sort_order` (list #5). The rate-1.0 edge (list #4) is every other test in the class — display == base
runs through the same `PriceCurrency::convert()` call, one code path.

**A live site-wide cart rule cannot drift the total (list #16) — added at this close-out.**
`testSiteWideCartRuleCannotDriftTheNegotiatedTotal`: a 10%-off-everything rule for every customer group
demonstrably bites the same customer's ordinary cart first (the control), yet materialization succeeds
with the equality intact, zero discount on the materialized quote and `no_discount` raised on every
line. Had the bolt-006 exclusion failed, the discount would have moved `subtotal + fee` off the offer
and the post-flight mismatch rollback would have refused the activation — the equality is the assertion.

**Status only via the state machine, dispatch exactly once (story 001 AC4).**
The unit coordinator test (`testHappyPathRunsTheSequenceInOrderInsideOneTransaction`) proves the exact
order — preflight, begin, build, link+save, verify, transition, commit — and that the materializer never
touches a status field or dispatches a lifecycle event itself; the integration activation tests observe
the outcome (`activated` + `activated_at` stamped by `StateMachine`, `salesproposal_activated` heard by
the real audit observer). `testAPreflightRefusalNeverOpensTheTransaction` proves a refusal costs no
transaction at all.

**Float discipline (story 003).** `TotalVerifierTest` pins the explicit-epsilon design: a whole-cent
drift fails, sub-precision noise (±0.0001) passes, comparison never uses `==`, and `recollect()` clears
`totals_collected_flag` before collecting (without which the verifier would measure nothing).

### Verification-list mapping (ddd-02 → test)

| # | Check | Proven by |
|---|---|---|
| 1 | deactivate-kept + fresh cart | integration `testActivationDeactivatesTheKeptCart…` |
| 2 | no active cart edge | integration `testActivationWithNoPreExistingCart` |
| 3 | differing display currency | integration `testConvertedCustomPriceWithDifferingDisplayCurrency` |
| 4 | rate 1.0 | every base==display test, same convert() path |
| 5 | sort order | integration (reversed input) + unit `testItemsAreAddedInTheAggregatesSortOrder` |
| 6/7 | invariant pre- and post-checkout | integration `testNegotiatedInvariantHoldsBeforeAndAfterCheckout` |
| 8 | status only via machine, one event | unit sequence test + integration activation tests |
| 9–13 | five pre-flight refusals | integration refusal tests + `ActivationPreflightTest` |
| 14 | TOTAL_MISMATCH rollback | integration `testPostFlightMismatchRollsBackLeavingNoTrace` |
| 15 | mid-sequence rollback | integration `testMidSequenceThrowRollsBackEverything` |
| 16 | cart-rule drift caught | integration `testSiteWideCartRuleCannotDriftTheNegotiatedTotal` |
| 17 | missing fee → mismatch → rollback | the #14 test IS this case (unseen linkage ⇒ fee 0) |
| 18 | suites + PHPCS green | totals above |

### Notes for whoever reads this next

- **The Luma sample cart rules are live in this installation** ("20% off every $200+ purchase" among
  them). The cart-rule test keeps its control cart under $200 so the expected discount is exactly its
  own rule's; a future test asserting absolute discount numbers must do the same or deactivate the
  sample rules.
- The two `@magentoDbIsolation disabled` rollback tests clean up after themselves through the
  production delete cascade (ADR-013) — best-effort, never masking the assertion that brought them there.
- The ADR-007 bounded deviation (activated event dispatches one statement before the outer commit) is
  recorded on the amendment to ADR-007 and restated in the coordinator's class docblock; no test can
  observe the residual window without killing the connection mid-commit, and none pretends to.

### Verdict

Bolt 007 complete. `materialize()` builds a verified locked cart or leaves zero trace — both halves of
that sentence are now proven against the real quote engine, the real totals pipeline, and a real
rollback, with the currency, stock, expiry and status gates each refusing in their own audited way.
