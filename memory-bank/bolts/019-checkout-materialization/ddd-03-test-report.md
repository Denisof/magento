---
stage: test
bolt: 019-checkout-materialization
created: 2026-07-13T19:20:00Z
---

## Test Report: checkout-materialization (revision 2 — cart-focus operations)

### Summary

- **Unit Tests**: 501/501 passed (both modules, via ddev), 1279 assertions — includes the
  NEW `ProposalDisablerTest` (order/transaction/rollback/never-cartless), `CartSwitcher`
  resume-rule tests (linkage-decided ordinariness, vanished-candidate fall-through,
  fresh-cart fallback), materializer demotion + re-enable-transition tests, and the
  `ProposalManagement` status-conditional terms gate + disable delegation/refusal tests.
- **Integration Tests**: 157/157 passed (153 pre-existing + 4 NEW in
  `Model/CartFocus/DisableResumeTest`), 936 assertions.
- **API Tests (touched surface)**: `EnableEndpointTest` + `HostileBodyTest` 7/7 — the
  enable route's behavior for open proposals is byte-compatible.
- **PHPCS (PSR-12)**: clean across all three modules.

### Acceptance Criteria Validation

**Story 006 — re-enable as transition**
- ✅ `accepted → enabled` switch-back is a real transition inside one transaction with the
  cart move (`salesproposal_enabled`, `source_status=accepted`) — integration round-trip.
- ✅ Auto-demotion: enabling B demotes enabled A first, same transaction, behind the
  `FOR UPDATE` locking read; A's `salesproposal_disabled` carries `auto_demoted=true` +
  B's id; DB counts exactly one enabled proposal per customer after every operation.
- ✅ Terms status-conditional: `accept_terms` required (and stamped once) only on
  `open → enabled`; ignored on re-enable — `terms_accepted_at` asserted byte-stable
  across the full disable/re-enable excursion.
- ✅ Already-enabled: idempotent no-op preserved (pre-existing `ReEnableTest`
  double-enable test still green — one quote row, one event across both calls).
- ✅ Byte-identity: the negotiated money snapshot (subtotals, item custom prices, row
  totals) identical before disable and after re-enable.

**Story 007 — disable / resume shopping**
- ✅ Round trip: enable on a non-empty ordinary cart → disable → the ORIGINAL cart is
  active again with its item; the negotiated cart is parked, kept, still linked;
  exactly one active quote in the DB.
- ✅ No surviving ordinary cart → fresh EMPTY active cart (never the parked one, never
  cartless).
- ✅ Explicit-disable event: `auto_demoted=false`, no superseder; exactly one dispatch.
- ✅ Refusal: double disable → `ProposalStateConflictException` /
  `proposal_not_enabled`, no state change, audited via the blocked-action event
  (unit-asserted across accepted/open/ordered).
- ✅ Never cartless: injected restore failure rolls back transition + parking, purges
  the identity map, wraps the cause as coded `disable_failed` (unit).
- ✅ Ownership + plane: foreign proposal → oracle-closing 404; non-customer actors
  refused (unit).

### Corrections & findings recorded

1. **FR-17 HTTP status corrected: 409, not 400.** The deployed error mapper renders
   `ProposalStateConflictException` as 409 with its `error_code`, and ADR-011's split is
   explicit: disable-on-not-enabled means "the world moved — re-read and retry", which
   is 409 semantics. The FR's literal "400 `proposal_not_enabled`" was wrong; bolt 020
   documents and asserts 409.
2. **Environment finding (pre-existing): the integration sandbox leaks quote rows across
   runs** — the per-test rollback does not always reclaim `quote` inserts (verified: the
   untouched bolt-008 `ReEnableTest` leaks 2 rows per run too). Invisible until now
   because no test scanned the quote table; the resume tests do, and the fixture
   customer id is constant. Contained by a per-test purge of the fixture customer's
   quote rows (inside the test transaction). The framework-level cause is out of this
   bolt's scope; recorded for an environment cleanup session alongside the bolt-018
   findings (CartLockBannerTest core fixture, RateLimitTest lockout).

### Recommendations

- Bolt 020: expose `POST /mine/:id/disable` (asserting 409 + `proposal_not_enabled`),
  document the `accept_terms` silent-ignore on re-enable, wire the `proposal-disable`
  Backpressure typeId at BOTH points (extractor + limit config).
- Bolt 021: storefront disable button + switch form; drop `ProposalView`'s dead-link
  gate on `accepted` (re-enable now re-materializes through the same service).
