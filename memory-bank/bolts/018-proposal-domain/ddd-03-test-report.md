---
stage: test
bolt: 018-proposal-domain
created: 2026-07-13T17:58:59Z
---

## Test Report: proposal-domain (revision 2 — lifecycle split)

### Summary

- **Unit Tests**: 487/487 passed (SalesProposal + SalesProposalHyva `Test/Unit`, run via ddev),
  1221 assertions — includes the rewritten 7×7 transition-matrix sweep (49 pairs, 8 legal /
  41 illegal incl. all self-transitions), the new expiry-gate pinning tests, payload
  transition-fact tests, and the guard accepted-locks test.
- **Integration Tests (SalesProposal)**: 153/153 passed, 901 assertions — state machine
  against the real DB (enabled_at stamping, dispatch-after-persist), guard membership incl.
  the NEW `testAnAcceptedProposalsKeptInactiveCartIsStillLocked`, materializer + re-enable
  byte-identity, cron sweep, audit trail, login-merge/admin seams.
- **Integration Tests (SalesProposalHyva)**: Proposal controllers 11/11 passed.
  `CartLockBannerTest`: FAILS — **pre-existing environment issue, proven not ours**: the
  identical failure reproduces with all bolt-018 changes stashed (git stash A/B test). Root
  cause: core fixture `Magento/Checkout/_files/quote_with_simple_product.php` →
  `Magento/Catalog/_files/products.php` dies on a product-link delete against this
  integration DB, which contains sample-data SKUs (24-UG01); reproduced identically on a
  freshly dropped/reinstalled test DB.
- **API Tests**: 40/47 passed — including everything this bolt touches: `EnableEndpointTest`
  (enable → status `enabled`, `enabled_at` stamped in the DB) and `HostileBodyTest` (forged
  `status: enabled` rejected). The 7 errors are all `RateLimitTest` (unit 006, file untouched
  by this bolt): `CustomerTokenService` login fails before any module code runs (fixture
  customer absent + OAuth request-throttler lockout) — pre-existing environment issue.
- **PHPCS (PSR-12)**: clean, 0 errors 0 warnings across all three modules.

### Deployment performed on the dev environment

- `bin/magento setup:upgrade` applied the declarative rename: `activated_at` → `enabled_at`
  (values carried over via `migrateDataFrom`).
- The 3 pre-existing `status='activated'` rows were remapped with the DOCUMENTED MANUAL
  UPDATE (story 012's data patch is deferred by user decision): the two rows whose
  materialized quote is their customer's active quote → `enabled` (two different customers —
  single-enabled invariant verified), the remaining dead-link row → `accepted`.

### Acceptance Criteria Validation (story 011)

- ✅ **Matrix**: exact legal set `draft→{open,revoked}`, `open→{enabled,revoked,expired}`,
  `enabled→{accepted,ordered}`, `accepted→{enabled}`; all 41 other pairs throw
  `InvalidTransitionException` (unit sweep) — `accepted → ordered/revoked/expired` and every
  self-transition included.
- ✅ **Demotion payload**: `salesproposal_disabled` carries `auto_demoted` +
  `superseded_by_proposal_id` (constructor-asserted XOR); dispatched exactly once per
  `enabled → accepted`; audit observer bound in events.xml and asserted. (The demote-then-
  enable ORCHESTRATION itself is unit 003 story 006 / bolt 019 — the machine exposes the
  legal edge and the payload.)
- ✅ **Stamps**: `open → enabled` stamps `enabled_at` (unit + integration, raw column);
  `enabled ⇄ accepted` stamps NOTHING (explicit unit test); `terms_accepted_at` untouched.
- ✅ **Expiry gate pinned by both ends**: past-dated `open → enabled` refused; past-dated
  `accepted → enabled` SUCCEEDS (the design-stage catch, unit-tested).
- ✅ **Events renamed**: `salesproposal_enabled` with constructor-asserted `source_status`
  (`open`/`accepted`); audit `what` includes `source_status`.
- ✅ **Guard set membership** (ADR-015 as amended, the one deliberate behavior change): an
  `accepted` proposal's kept, deactivated cart throws `ProposalLockedException` on item save
  (unit + integration); `ordered/draft/open/revoked/expired` stay mutable (provider sweep);
  Hyvä `CartLockStatus` mirrors the same set.
- ✅ **Grep proof**: `grep -rn "activated" app/code/Vendor` (php/xml/json) returns only:
  `db_schema.xml` `migrateDataFrom(activated_at)`, the whitelist's historical
  `activated_at` entry (Magento rename convention), and one historical-reference comment in
  the materializer's substitution-rule note.
- ✅ **Schema rename**: `enabled_at` present / `activated_at` absent on both the integration
  sandbox and the dev DB after `setup:upgrade`; pre-rename values survive.

### Issues Found

1. `CartLockBannerTest` (Hyvä integration) — pre-existing, environment: core catalog fixture
   vs sample-data-polluted integration DB. Attributed via stash A/B. Not fixed here (core
   fixture + environment concern, not module code).
2. `RateLimitTest` (API) — pre-existing, environment: token-service login fails before module
   code; file untouched by this bolt.
3. During the full integration run the ddev MySQL container crashed once (OOM-like); ddev
   auto-recovered and a clean re-run passed 153/153. The transient collateral failures from
   the crash were re-attributed by re-running.

### Recommendations

- Bolt 019 replaces the materializer's interim substitution (both post-acceptance statuses
  converging without a transition) with the real `accepted → enabled` transition +
  auto-demotion, and builds `disable()` (FR-17).
- Bolt 021 replaces the provisional Hyvä gating/labels (canEnable's dead-link gate on
  `accepted` should drop once re-enable re-materializes through the API path).
- The two environment issues above deserve a cleanup session (fresh integration DB without
  sample data; RateLimitTest fixture bootstrap) — tracked as observations, not this bolt's
  scope.
