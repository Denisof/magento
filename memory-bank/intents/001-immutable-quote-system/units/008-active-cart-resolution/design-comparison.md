# Active-Cart Mechanism: Disciplined Mirror vs. Single Source of Truth

Comparison of two designs for "which cart is the customer's current cart", written
to decide whether unit 008 (the read-interception refactor) should proceed. All
claims below were verified against the module's code and `vendor/magento` 2.4.x
core sources; nothing is asserted from memory.

## The two designs

**A. Disciplined mirror (current, shipped).** The module records cart focus in its
own status (`enabled` ⇄ `accepted`) and *mirrors* it into core's `quote.is_active`
by a transactional flag rocade: enable deactivates the ordinary cart and activates
the materialized one (`Model/Materializer/CartSwitcher.php`), disable parks the
materialized cart and restores the newest ordinary one
(`Model/CartFocus/ProposalDisabler.php`). Core is never plugged on the read side:
every consumer of "the active cart" — checkout, REST `/carts/mine`, GraphQL,
minicart, admin grids, reports, third-party code — agrees automatically, because
the module speaks core's own flag.

**B. Single source of truth with read interception (unit 008 proposal).** The
module never writes `is_active`. The ordinary cart stays active forever; the
materialized quote stays inactive forever; proposal status alone answers "which
cart", enforced by four read-side seams: `CartRepositoryInterface::
getActiveForCustomer`, `CartRepositoryInterface::getActive` (the checkout gates),
`Checkout\Session::loadCustomerQuote` (login merge + deletion protection),
`Checkout\Session::restoreQuote` (failed-payment flag re-flip).

---

## Defect inventory of the current design

### Confirmed bug (found while writing this document)

**B-1. The failed-payment retry window unlocks the negotiated cart and breaks the
lifecycle.** Verified chain:

1. Order is placed from the proposal cart. `checkout_submit_all_after` fires after
   the order commits and the quote is deactivated; `OrderPlacedObserver`
   transitions `enabled → ordered` (terminal) and stamps `order_id`.
2. Payment subsequently fails or the customer cancels at a redirect gateway. Core's
   `Checkout\Session::restoreQuote()` reactivates the materialized quote
   (`setIsActive(1)`) so the customer can retry — standard Magento behavior.
3. The quote is now the customer's active cart again, **but the guard does not lock
   it**: `CartLockGuard` locks only `enabled` and `accepted`
   (`Model/CartLockGuard.php:72`), and the proposal is `ordered`. The
   negotiated-composition cart is fully mutable during retry.
4. If the customer re-places the order, the observer's `ordered → ordered`
   transition is refused by the state machine and deliberately swallowed (the
   observer never rethrows over a successful purchase) — so the **second, real
   order is never linked**; `order_id` keeps pointing at the dead first order, and
   the audit trail records one `ordered` event for the wrong order.

The module subscribes to neither `restore_quote` nor any order-cancellation event
(verified: no such handlers exist), so nothing compensates. Severity: high — it
violates the two core promises (offer immutability, accurate lifecycle) in a flow
that real payment gateways trigger daily.

**Design B does not fix B-1.** Under B, `restoreQuote` still reactivates the
materialized quote; the resolver answers "no enabled proposal" (status is
`ordered`) and falls through to core, whose `getActiveForCustomer` picks the newest
active row — likely the restored proposal quote — with the same unlocked-mutable
outcome plus a channel split-brain. The bug is **orthogonal to the mechanism
choice**; its fix is the same in both designs (lock the `ordered` status while its
materialized quote is active, and let the order observer re-link `order_id` on a
retried placement — or handle `restore_quote` / order cancellation explicitly).

### Compensated hazards (working as designed, at a cost)

| # | Hazard | Compensation | Residual cost |
|---|--------|--------------|---------------|
| H-1 | Mirror desync: status and `is_active` are two records of one fact | Single writer (`CartSwitcher`), one transaction per rocade, stored-status validation in the state machine | Discipline, not construction: any *external* flag write (see B-1) desyncs silently |
| H-2 | `sales_clean_quotes` cron deletes the parked (inactive, aging) cart — no `is_active` filter in core | Rebuild-on-enable self-heal, integration-tested | Shipping data entered in an earlier checkout attempt is lost on rebuild |
| H-3 | `resumeOrdinaryCart` heuristic: newest non-linked inactive quote among 10 candidates | Bound + linkage check via identity map | With >10 linked quotes in history the ordinary cart is unreachable and the customer silently gets an empty one |
| H-4 | Repository save re-collects totals on every switch | Byte-identical money assertion in the re-enable integration test | Every enable/disable pays two totals collections; a third-party collector that is not re-entrant can drift the parked cart |
| H-5 | Rocade race: two parallel switches can momentarily leave zero or two active quotes | Transaction per operation | Cross-session interleaving is not serialized; core has no unique index on (customer, is_active) and picks newest `updated_at` |
| H-6 | Guest items are detached (not merged anywhere) when logging in against an enabled proposal | Deliberate rule (`SkipMergeIntoLockedQuote`), audited | UX: pre-login items are lost to the customer |

### Maintenance cost

~325 lines of switch orchestration (`CartSwitcher` + `ProposalDisabler`) plus their
tests, for what is conceptually a one-field focus change; disable writes three
places (proposal row, parked quote, restored quote) inside one transaction.

---

## Hazard inventory of design B (from core analysis, before any code exists)

| # | Hazard | Note |
|---|--------|------|
| B-H1 | Every core/third-party consumer that reads `is_active` *without* `CartRepositoryInterface` disagrees with the module: admin customer-view cart tab, abandoned-cart reports, marketing integrations | Unenumerable long tail; not crashes but channel split-brain — admin sees a different cart than the customer |
| B-H2 | `Checkout\Session` internals: `_quote`/`quote_id` cached per website; an override that desynchronizes them breaks masked ids, `replaceQuote`, restore paths | Known mitigation (sync via `setQuoteId`), but this is the exact class where live verification found bugs three times (bolts 016/017/022) in a simpler design |
| B-H3 | `Session::loadCustomerQuote()` physically deletes the quote row whose id differs on login-merge | Must be intercepted *inside* core's flow; a regression here loses the negotiated cart |
| B-H4 | GraphQL deferred (scope decision): `customerCart` serves the ordinary cart; mutations on the proposal cart id fail core's is-active check | Documented split-brain while a proposal is enabled |
| B-H5 | All four seams are `around` interceptions of core read paths, exercised **per request** (vs. per transition in A) | Upgrade fragility surface moves from one write primitive to four read paths |
| B-H6 | Zero production mileage: designs A's hazards are compensated *and tested through 23 bolts including live verification*; B's mitigations are unbuilt | Schedule risk against the submission deadline |

What B genuinely removes: H-1 by construction (no mirror), H-3 and most of the
orchestration cost (disable becomes a pure transition), H-4 (no switch, no
re-collect), H-5 (nothing to race). H-2 and H-6 remain in both designs. B-1 is
fixed by neither.

---

## Verdict

| Criterion | A: disciplined mirror | B: single source of truth |
|---|---|---|
| Agreement of the whole ecosystem (core, admin, reports, third-party) | **By construction** — speaks core's own flag | Only the four intercepted seams; long tail disagrees |
| Conceptual purity of domain state | Mirror, held by discipline | **One source of truth** |
| Correctness risk location | Per *transition* (2 writes, transactional, tested) | Per *request* (4 read paths, `around` plugins) |
| Fixes the one confirmed bug (B-1) | No | No — orthogonal |
| Orchestration code | ~325 lines + tests | Removed, replaced by ~4 thin plugins + resolver |
| Upgrade fragility | One write primitive core itself uses | Four core read paths, one inside a method that deletes data |
| Production mileage | 23 bolts, live-verified | None |
| Repo's own standard ("cross-cutting decision in ONE service") | Decision in `CartSwitcher`/state machine | Decision in resolver — equal footing |

**Recommendation: keep design A; do not execute unit 008 as a refactor.** The
decisive argument is not that B is conceptually wrong — it is cleaner state — but
that B moves risk from the well-tested, transaction-scoped write side to an
untested, per-request read side days before submission, and the only *confirmed*
bug in the system (B-1) is fixed by neither design. B's real gains (no mirror, no
rocade orchestration) are refactoring economies, while its losses (ecosystem
split-brain, four core read seams, zero mileage) are correctness risks. When a
trade weighs economy against correctness under a deadline, correctness wins.

**What should be done instead, in priority order:**

1. **Fix B-1** (small, high value): extend the guard's locked set with `ordered`
   while the materialized quote is active — checkout operations are not
   intercepted, so payment retry still completes, but the negotiated composition
   stays fixed; let `OrderPlacedObserver` re-link `order_id` when the same quote
   produces a new order for an already-`ordered` proposal (audited).
2. Keep this document's analysis as the ADR for "read-interception considered and
   rejected", with the seam inventory as evidence.
3. Fold H-2's residual (lost checkout-attempt data on rebuild) and H-3's bound
   into ARCHITECTURE.md §8 as documented limitations.
