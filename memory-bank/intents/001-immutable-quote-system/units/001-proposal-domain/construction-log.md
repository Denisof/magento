---
unit: 001-proposal-domain
intent: 001-immutable-quote-system
started: 2026-07-11T21:05:00Z
---

# Construction Log: 001-proposal-domain

## Entries

- **2026-07-11T21:05:00Z**: 001-proposal-domain started - Stage 1: Domain Model
- **2026-07-11T21:05:00Z**: standards bootstrap — `memory-bank/standards/tech-stack.md`
  and `coding-standards.md` derived from `.claude/CLAUDE.md` (was empty; construction
  context requirement)
- **2026-07-11T21:05:00Z**: note — `.claude/agents/` specialist definitions
  (magento-model-developer etc.) are deleted in the working tree; stage work routed
  to the session's available Magento agents or executed directly by the construction
  agent with skills context
- **2026-07-11T21:18:00Z**: T&C gap caught by user at Stage 1 checkpoint — restored
  per APPROACH §3 (`terms_accepted_at`, `activated_at`, `custom_fees` JSON,
  `ProposalException` hierarchy) across requirements, domain model, stories
- **2026-07-11T21:20:00Z**: 001-proposal-domain stage-complete - domain-model →
  technical-design (checkpoint approved)
- **2026-07-11T21:30:00Z**: 001-proposal-domain stage-complete - technical-design →
  adr-analysis (checkpoint approved)
- **2026-07-11T21:35:00Z**: 001-proposal-domain stage-complete - adr-analysis →
  implement (3 ADRs created, decision index initialized)
- **2026-07-11T21:55:00Z**: 001-proposal-domain stage-complete - implement → test.
  Branch `feature/immutable-quote-system` created; `.gitignore` added (repo had
  none); 14 PHP files + 4 XML + 2 composer.json across both modules.
  Verified: module:status (Api sequenced first), setup:upgrade green,
  setup:di:compile green (extension interfaces generated), phpcs PSR-12 clean.
  Fix during verification: Magento TypeProcessor requires explicit `@return`
  docblocks on `getExtensionAttributes()` (native return types are not read) —
  added to both data interfaces.
  Decision: PK column is `entity_id` (sales_order precedent), item FK stays
  `proposal_id`; domain model updated.
  Commits: 7f4de02 (Api), e71c6ad (implementation skeleton), 1fdbf5f (docs)
- **2026-07-11T22:15:00Z**: 001-proposal-domain completed - All 5 stages done.
  Tests: 8/8 unit tests green (exception hierarchy), PSR-12 clean, di:compile green.
  Reviews: standards → no blocking findings; security → 2 HIGH (mass assignment via
  data-interface setters bound as webapi DTOs; IDOR on `self`-resource customer
  reads). Neither is fixable at the contract layer — both converted into ADR-004 plus
  binding acceptance criteria on unit 002 stories 001/002/005 (incl. a required
  hostile-body API test). Also fixed: stale `magento/module-quote` line in ddd-02.
  bolt-complete.cjs run (needed `npm i fs-extra js-yaml` first — not installed).
  Stories 001-module-skeletons + 002-di-preferences-and-acl-root → complete.
- **2026-07-11T22:25:00Z**: 002-proposal-domain started - Stage 1: Domain Model
- **2026-07-12T01:05:00Z**: 002-proposal-domain completed - All 5 stages done.
  Delivered: db_schema (2 tables, 4 indexes, 1 FK), models with single-point fee JSON
  decode, ProposalRepository (identity map, negative caching, server-side totals),
  5 di.xml preferences. ADR-005 (identity map = the caching strategy) and ADR-006
  (getList never hydrates items).
  Tests: 30 unit + 22 integration green; query counts measured via the adapter profiler
  (get=2/0, getByQuoteId unlinked=1/0, getList=2 regardless of page size); EXPLAIN
  asserts all three indexes by name.
  **3 defects found by review and fixed before any service ever called this code:**
  (1) SEVERE data loss — save() diffed a list-sourced proposal's empty item list against
      the persisted rows and deleted every item + zeroed the total; regression test
      verified to fail against the pre-fix code;
  (2) expiry index led with the range column — reordered to (status, expires_at),
      measured 2,392 vs 24,612 rows examined on 50k rows;
  (3) identity map had no ResetAfterRequestInterface — a queue consumer would have
      served the next request the previous one's proposals; ADR-005 corrected and a
      binding AC added to unit 004's guard story, which caches the same way.
  Deferral documented: events/audit belong to the StateMachine (bolt 003), not the
  repository, which must not fire domain events on incidental saves.
  Commits: 52331e9 (schema/models/repo), bffd040 (data-loss fix + index),
  c278447 (reset), 4d49a6a (integration tests).
- **2026-07-12T01:15:00Z**: 003-proposal-domain started - Stage 1: Domain Model
- **2026-07-12T09:00:00Z**: 003-proposal-domain completed - All 5 stages done.
  **UNIT 001 COMPLETE** (all 3 bolts, all 9 stories).
  Delivered: StateMachine (sole status writer, 6x6 matrix), TransitionContext,
  7 typed event payloads, audit observer + formatter + handler + virtualType,
  ExpiryChecker, batched expiry cron. ADR-007 (dispatch after commit, audit fails
  soft), ADR-008 (no self-transitions), ADR-009 (predicate decides expiry, cron
  persists it).
  Tests: 114 unit + 41 integration green. Dispatch-after-commit proven by a real
  observer that reloads from the DB inside the event and sees the new status.
  Audit trail exercised through the real logger wiring; log-injection closed.
  **5 defects found by review and fixed:**
  (1) CRITICAL — the expiry guarantee was enforced by convention: StateMachine never
      consulted ExpiryChecker, so open->activated was unconditionally legal and a
      withdrawn price could be activated in the window before the sweep. Now refused
      in the one class that writes status;
  (2) two clock reads per transition — the row's activated_at and the event's
      occurred_at could straddle a second boundary;
  (3) audit evasion — JSON_THROW_ON_ERROR + fail-soft meant an unencodable value
      deleted the whole record; now the field degrades and the record survives;
  (4) cron log-flood — a stuck row was re-logged every iteration (~100k lines/tick);
  (5) audit key collision — payload context could rename the action it reported.
  Propagated: actor-spoofing ACs to unit 002 story 001 and unit 004 story 003
  (actors from token/session only; `operation` from a fixed enum, never raw input).
  Env note: the integration sandbox caches events.xml/di.xml — any bolt changing them
  must clear dev/tests/integration/tmp/sandbox-*/var/cache or its tests will lie.
  Commits: 8da5707 (lifecycle), 83dca7a (expiry guard + 3 fixes), 66ab460 (integration).

- **2026-07-13T15:59:07Z**: 018-proposal-domain started - Stage 1: domain-model
  (revision 2 — lifecycle split enabled ⇄ accepted + vocabulary/schema migration;
  stories 011, 012). Prior-ADR constraints loaded: ADR-015 (lock derived from status —
  the derivation SET must widen to {enabled, accepted}), ADR-007 (+bolt-007 amendment),
  ADR-008, ADR-009, ADR-005, ADR-011, ADR-010.
- **2026-07-13T16:05:00Z**: 018-proposal-domain stage-complete - domain-model → technical-design
- **2026-07-13T16:10:00Z**: 018-proposal-domain scope change (Stage 2 checkpoint) -
  story 012 data patch DEFERRED by user ("no migration for existing data right now");
  db_schema rename absorbed into story 011; bolt 018 now carries story 011 only.
  Pre-existing 'activated' rows: documented manual UPDATE / dev-data reset.
- **2026-07-13T16:12:00Z**: 018-proposal-domain stage-complete - technical-design → adr-analysis
- **2026-07-13T16:15:00Z**: 018-proposal-domain stage-complete - adr-analysis → implement
  (ADR-015 amended in place: lock derivation set {enabled, accepted} + rename substitution rule)
- **2026-07-13T17:30:00Z**: 018-proposal-domain stage-complete - implement → test
  (codebase-wide rename under the substitution rule; guard set-membership; schema rename;
  new/renamed payloads; 41-file sweep)
- **2026-07-13T17:58:59Z**: 018-proposal-domain stage-complete - test → done.
  Gates: 487/487 unit, PHPCS clean, 153/153 SalesProposal integration, 11/11 Hyvä proposal
  controllers, 40/47 API (all rename-touched green). Pre-existing env failures attributed
  by stash A/B: CartLockBannerTest (core fixture vs sample-data test DB), RateLimitTest
  (token-service login, file untouched). setup:upgrade applied; 3 legacy 'activated' dev
  rows remapped by the documented manual UPDATE (story 012 patch deferred by user).
