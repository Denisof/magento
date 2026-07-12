---
id: 009-expiration-cron
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: cron
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 003-proposal-domain
implemented: true
depends_on:
  - 006-lifecycle-state-machine
---

# Story: 009-expiration-cron

## User Story

**As a** system
**I want** a cron job that transitions overdue `open` proposals to `expired`, plus read-time expiry derivation
**So that** expired proposals can never be enabled and displayed status never lags the cron schedule (FR-10)

## Acceptance Criteria

- [ ] **Given** `crontab.xml` declaring the job (own job code, sensible schedule, e.g. every 5 minutes), **When** the cron runs, **Then** every proposal with `status = open` and `expires_at <= now (UTC)` is transitioned to `expired` VIA the StateMachine (never a direct status write / mass UPDATE of the status column), and each one dispatches `salesproposal_expired` exactly once
- [ ] **Given** the sweep's candidate query, **When** its plan is examined in an integration test (or EXPLAIN assertion), **Then** it is backed by the `(expires_at, status)` index from story 003 and processes candidates in batches (bounded page size) rather than loading all rows into memory
- [ ] **Given** an `open` proposal whose `expires_at` has passed but the cron has NOT yet run, **When** it is read through the expiry-derivation service (used by display and by enable/guard decisions), **Then** it is reported as expired and an enable attempt is rejected with an actionable error — read-time derivation never lags the cron
- [ ] **Given** boundary unit tests, **When** run, **Then** they cover: `expires_at` exactly equal to "now" (expired — `<=` semantics), one second before (not expired), `expires_at = NULL` (never expires), and a store-timezone-formatted input proving comparison happens in UTC regardless of store timezone
- [ ] **Given** a proposal that fails to transition mid-batch (e.g. persistence error), **When** the sweep continues, **Then** the failure is logged to the operational log with the chained exception and remaining candidates are still processed (one bad row never aborts the sweep)

## Technical Notes

- `etc/crontab.xml` in `Vendor_SalesProposal`; group `default` is acceptable for the test scope; cron class is a thin orchestrator: fetch candidate batch (SearchCriteria on the repository: `status = open`, `expires_at <= now`) → `StateMachine::transition($proposal, STATUS_EXPIRED, $systemContext)` per proposal
- "Now" from injected `\Magento\Framework\Stdlib\DateTime\DateTime` / `TimezoneInterface`-independent UTC source — never `date()`/`time()` directly, and never store-timezone values in comparisons; `expires_at` is stored UTC (story 003), rendered in store timezone only at presentation
- Read-time derivation: a small `ExpiryChecker` (or method on a lifecycle service) `isExpired(ProposalInterface): bool` = `status === open && expires_at !== null && expires_at <= nowUtc` — the SHARED predicate consumed by unit 002 (enable pre-check), unit 004 (guard/display) and this cron, so the boundary rule lives in exactly one place; derivation never writes status (only the cron, via StateMachine, persists `expired`)
- Actor for cron transitions: system context (`created_by_type = system`-style actor in the TransitionContext) so audit lines (story 008) have a meaningful `who` and the CLI `ip` marker
- Batch size as a constructor-injected constant/config value; loop pages until no candidates remain, re-querying rather than offset-paging (status changes shrink the candidate set)
- Unit tests for `ExpiryChecker` boundaries and cron batching/error-continuation with mocked repository/state machine; integration test running the cron class against fixture rows — same commit
- Strict types, PSR-12, constructor DI, chained domain exceptions throughout

## Dependencies

### Requires
- 006-lifecycle-state-machine

### Enables
- None within this unit (unit 002 enable flow and unit 004 guard consume `ExpiryChecker`; they depend on this story cross-unit)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `expires_at` exactly equal to current UTC second | Expired (`<=` boundary) — asserted by the exactly-now unit test |
| Proposal in `draft` or `activated` with a past `expires_at` | Untouched by the sweep and NOT derived expired — expiry applies to `open` only (matrix: `expired` is reachable from `open` alone) |
| Cron runs concurrently / overlapping schedule | Second run finds the rows already `expired` (no longer match `status = open`); re-transition attempts are avoided by the candidate filter, and any race loser surfaces as a logged `InvalidTransitionException`, not a crash |
| Huge overdue backlog (first deploy) | Batched, index-backed processing completes without memory exhaustion; each proposal still gets its own event + audit line |

## Out of Scope

- Blocking enable/materialization of expired proposals in the API flow (unit 002 — it consumes `ExpiryChecker` from this story)
- Notifying customers about expiration (notifications are out of intent scope)
- Store-timezone rendering of `expires_at` (presentation, unit 007)
- Archival/cleanup of long-expired proposals
