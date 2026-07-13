---
stage: test
bolt: 008-checkout-materialization
created: 2026-07-13T09:35:00Z
---

## Test Report: checkout-materialization, lifecycle completion (bolt 008)

### Summary

| Check | Result |
|---|---|
| Unit tests (whole module) | **461/461 passed**, 1130 assertions |
| Integration — `Test/Integration/Model/Materializer` (12 bolt-007 + 3 new `ReEnableTest`) | **15/15 passed**, 78 assertions |
| Integration — `Test/Integration/Observer` (incl. new `OrderPlacedObserverTest`) | **6/6 passed**, 40 assertions |
| PSR-12 | clean |
| New unit tests | `CartSwitcherTest` (4), `ProposalMaterializerTest` +3 re-enable, `ActivationPreflightTest` +3 rematerialize gates, `Observer/OrderPlacedObserverTest` (6) |

Commands:

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposal/Test/Unit
ddev exec bash -c 'cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration/Model/Materializer'
ddev exec bash -c 'cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration/Observer'
```

### Story 004 — idempotent re-enable, proven against real carts

**Double-enable converges** (`ReEnableTest::testDoubleEnableCreatesNoSecondQuoteAndNoSecondEvent`):
two `materialize()` calls return the same quote id, the second call adds **zero quote rows** (asserted
as a before/after count — the shared sandbox DB carries older rows, so an absolute count would lie),
exactly one cart is active, the linkage is unchanged — and across both calls exactly ONE
`salesproposal_activated` payload is observed, because the second call transitions nothing (ADR-008).

**The deterministic switch keeps every cart and every cent**
(`testReEnableSwitchesBackAndLeavesTheMoneyUntouched`): a regular cart takes over as the active cart;
re-enable deactivates it (kept, `is_active = 0`) and re-activates the materialized quote — and a full
database snapshot of the negotiated money (`base_subtotal`, `base_grand_total`, every item's
`custom_price` / `base_price` / `base_row_total`) is **byte-identical** before and after the switch.

**The gone cart is rebuilt, not mourned** (`testAGoneCartIsRematerializedAndRelinked`, the CORRECTED
AC, ADR-013): the materialized quote is deleted the way `CleanExpiredQuotes` would delete it;
re-enable builds a fresh quote, relinks `materialized_quote_id`, the ADR-012 equality verifies on the
rebuilt cart, status stays `activated`, and still no second activation event fires.

Unit level: the coordinator's routing (`activated` + cart ⇒ switch inside a transaction touching
*nothing* else — no preflight, no builder, no verifier, no state machine; `activated` + gone ⇒
rematerialize = first activation minus the transition), the failed-rematerialization rollback that
restores the ORIGINAL dangling linkage (not null — the rolled-back row still holds it) and invalidates
the new id from the identity map, `CartSwitcher`'s no-op/deactivate-kept/activate matrix, and
`assertCanRematerialize()` running gates 3–5 with audited refusals while **never consulting the
ExpiryChecker** (ADR-009: an accepted offer does not lapse out of its own cart).

### Story 005 — the order closes the lifecycle, end to end

`OrderPlacedObserverTest::testAnOrderFromAMaterializedQuoteClosesTheProposal` places a **real order**
(`CartManagementInterface::placeOrder`, checkmo + flatrate, real addresses) on a materializer-built
quote and asserts the whole exit from the database and the event stream:

- **The negotiated money survived Magento's own quote-to-order conversion**:
  `order.base_subtotal + fees == proposal.grand_total` to the cent, while `order.base_grand_total`
  additionally carries the shipping that was never negotiated (ADR-012's split, now proven on an order).
- **The close rides the state machine**: status `ordered`, `order_id` stamped on the row, exactly one
  `salesproposal_ordered` payload carrying proposal, quote AND order ids — dispatched by the machine,
  heard by the real audit observer.
- **The order names its offer** through `extension_attributes.sales_proposal_id` / `.sales_proposal`
  when read via `OrderRepositoryInterface` (story 005's added AC, no core column — ADR-013).
- **The lock released naturally**: the quote is inactive and `CartLockGuardInterface::assertMutable()`
  no longer refuses it. There is no unlock step to test because none exists — the guard derives the
  lock from `activated`, and the proposal has left `activated`.

Unit level, the safety properties that matter more than the happy path: an ordinary order is a
one-lookup no-op (state machine never touched); the Multishipping `orders`-array shape and malformed
payloads are read defensively; an order with no quote id is skipped before the repository is asked;
and a failed transition — including the expected `InvalidTransitionException` replay of an
at-least-once delivery — is logged with full context (proposal, order, quote, exception) and **never
rethrown into a completed, paid checkout**.

### A bolt-007 gap this bolt's tests caught, and its fix

The byte-identity assertion in the switch test failed on first run — and the failure was **real**:
after first activation the persisted quote row carried `base_grand_total = 160.0000` while the offer
(and the verifier's in-memory collect) said `185.0000`. The builder's save runs before the linkage
exists, so the persisted totals were collected without the fee; the verifier then proved the true
numbers in memory and nothing wrote them back. The fix — `ProposalMaterializer::persistVerifiedTotals()`,
one `CartRepository::save()` after verification, inside the transaction, on both the first-activation
and the re-materialize paths — persists exactly the verified numbers (the collected flag is still set,
so the repository's own collect no-ops). The coordinator's unit sequence test now pins
`verify → persist-quote → transition`, and the integration snapshot proves the stored row and the
verified quote finally say the same thing.

### Environment note for whoever runs this next

Two integration runs aborted mid-suite with `The ".../TestModuleFakePaymentMethod/etc/config.xml"
file doesn't exist`: the integration framework copies its test modules into `app/code/Magento/` at
bootstrap and **deletes them in a shutdown handler**, so a concurrent phpunit run finishing while
yours is mid-flight rips the modules out from under it. Not a product failure — wait for other runs
(`pgrep -f bin/phpunit`) and re-run.

### Verdict

Bolt 008 complete; unit 003 (checkout-materialization) complete with it. Enable is one idempotent
verb on every path, the lifecycle has its exit, and the `MaterializerInterface` contract is fully
honoured — with a stale-persisted-totals bug from bolt 007 found by these tests and fixed under them.
