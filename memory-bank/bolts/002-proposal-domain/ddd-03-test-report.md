---
stage: test
bolt: 002-proposal-domain
created: 2026-07-12T01:00:00Z
---

## Test Report: proposal-domain — persistence core (bolt 002)

### Summary

| Check | Result |
|---|---|
| Unit tests | **30/30 passed**, 81 assertions |
| Integration tests | **22/22 passed**, 124 assertions (real DB, real query counts, real EXPLAIN) |
| PSR-12 | clean, exit 0 |
| `setup:upgrade` | green — both tables created, index change applied |
| `setup:di:compile` | green |
| Code/standards review | **1 SEVERE (data loss) — fixed**, 1 moderate (deferral, documented) |
| Performance review | **1 real index defect — fixed**; NFRs otherwise met with evidence |
| Integration-test agent | **1 design gap (ResetAfterRequestInterface) — fixed** |

### The NFRs, measured — not asserted

Query counts came from the adapter's own profiler, not from reasoning:

| Behavior | Measured | NFR |
|---|---|---|
| `get()` cold | **2 queries** (root + one item collection) | ≤ 2 ✅ |
| `get()` repeat in-request | **0** | identity map ✅ |
| `getByQuoteId()` unlinked (the guard's common case) | **1**, then **0** on three repeats | ≤ 1, request-cached ✅ |
| `getByQuoteId()` linked | 2, then 0 | callers need the full aggregate |
| `getList()` of a page | **2 total** (rows + count), independent of page size | no N+1 ✅ |
| `get()` after `save()` | fresh state, verified against the table by a second repository instance | no stale reads ✅ |

`EXPLAIN` asserts the index *by name* for all three query patterns:
`SALES_PROPOSAL_CUSTOMER_ID_STATUS` (ref), `SALES_PROPOSAL_MATERIALIZED_QUOTE_ID` (ref),
`SALES_PROPOSAL_STATUS_EXPIRES_AT` (range).

### Issues found and fixed

**1. [SEVERE — silent data loss] `save()` deleted the items it had never loaded.**
Two correct decisions collided. ADR-006 has `getList()` return proposals *without* items;
`getItems()` therefore answers `[]` for them — the same answer it gives when a caller
deliberately clears the items. `save()` could not distinguish the two, so it diffed the
empty list against the persisted rows and deleted every one: **rename a proposal from a
grid row, and all its line items are destroyed and its grand total zeroed.** All 27
existing tests passed, because every one of them saved a fully-populated proposal.

Fixed by separating "never loaded" (data key absent → items are read back before the
diff) from "explicitly cleared" (`setItems([])` → removal honored). The regression test
was verified to *fail against the pre-fix code* (`delete() was not expected to be
called`), so it genuinely pins the bug rather than merely passing. Covered in both the
unit suite and the integration suite.

**2. [HIGH — scaling] The expiry index led with the wrong column.**
The cron asks `status='open' AND expires_at <= NOW()`. The index was
`(expires_at, status)`, so MySQL range-scans every row whose expiry has ever passed — a
set that grows for as long as the store exists — and filters status inside it. Open
proposals are a small, roughly constant slice, so the equality column belongs first.

Verified empirically rather than by rule-of-thumb: on 50k rows with 5% open,
`(status, expires_at)` examines **2,392 rows at 100% filtered**;
`(expires_at, status)` examines **24,612 at 10%**. Index reordered to
`SALES_PROPOSAL_STATUS_EXPIRES_AT`, schema applied, requirements NFR corrected.

**3. [HIGH — correctness in long-lived runtimes] The identity map had no reset hook.**
ADR-005 rested on "DI makes the repository a per-request singleton". True under php-fpm
and CLI — **false for message-queue consumers and application-server mode**, where 2.4.7
reuses the object manager and only resets classes implementing
`ResetAfterRequestInterface`. A consumer would have served the next request the previous
one's proposals and cached "not linked" answers: the stale negotiated price ADR-005
exists to prevent, reintroduced by the mechanism meant to avoid it.

Fixed: the repository now implements `ResetAfterRequestInterface::_resetState()` (core's
`ProductRepository` holds its instance caches under the same contract), with a unit test
proving both maps go cold. ADR-005 updated — *"request scope" is a claim a class must
earn in every runtime, not something DI hands it for free* — and a binding acceptance
criterion was added to unit 004's guard story, which is specified to request-cache the
same way and would otherwise inherit the identical bug.

**4. [MODERATE — documented, not a defect] No events or audit records on the write paths.**
Correct for this bolt, but it read as a gap. The repository persists what it is given; it
does not decide that a *domain action* occurred. Dispatching from `save()` would fire on
every incidental write (a name correction, a totals recompute) and flood the audit log
with non-events attributed to no actor. FR-14/FR-15 attach events and audit to *state
transitions*, which the StateMachine owns — bolt 003. Now recorded as an explicit cut
line in the technical design, alongside the deferred di.xml preferences (ADR-001).

### Acceptance Criteria Validation

**Story 003-proposal-db-schema** — ✅ two tables; every column, type and precision as
designed; `custom_fees` a native `json` column; four indexes; **exactly one FK in the
whole design** (`item.proposal_id`, CASCADE) and none into core tables — verified in
`information_schema`, not just in XML; whitelist generated and committed.

**Story 004-proposal-models-and-resources** — ✅ models implement the Api/Data contracts;
full column round-trip incl. decimal precision and NULLs for unset optionals; fee JSON
decoded at exactly one point (six corrupt payloads each yield `[]` without throwing);
items load in a deterministic order under `sort_order` collision.

**Story 005-proposal-repository** — ✅ full contract (get / getList / save / delete /
deleteById / getByQuoteId); `NoSuchEntityException` on missing ids; CASCADE proven by
querying the item table after a delete; SearchCriteria filter/paginate/sort matrix with
accurate `total_count`; identity map with negative caching and purge-on-write; totals
recomputed server-side (a caller-supplied `grand_total: 0.01` persists as the computed
`29.5`); `getList()` issues zero item queries.

### Notes for whoever runs the integration suite

- The integration DB is **not** rebuilt when `db_schema.xml` changes. A schema change
  requires dropping `magento_integration_tests`, or EXPLAIN/schema assertions silently
  test yesterday's tables. (This bit us once during this bolt and was caught.)
- The harness needed `generated/metadata` removed to force dynamic DI: the sandbox
  installs *all* modules, including `Magento_TwoFactorAuth`, which is disabled in the
  main app's compiled DI. Re-running `setup:di:compile` restores that conflict.
- Run: `ddev exec -d /var/www/html/dev/tests/integration -- php -d memory_limit=-1
  ../../../vendor/bin/phpunit -c phpunit.xml --testsuite "Vendor Sales Proposal"`

### Verdict

Bolt 002 complete. The persistence core meets every performance NFR with measured
evidence, and three genuine defects — one of them capable of silently destroying customer
data — were found and fixed before any of this code was ever called by a service. The
reviews earned their keep: none of the three would have been caught by the tests that
existed when the implementation was declared "done".
