---
id: 011-lifecycle-split-state-machine
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-13T15:03:02Z'
assigned_bolt: 018-proposal-domain
implemented: true
depends_on:
  - 006-lifecycle-state-machine
  - 007-domain-events
  - 008-audit-trail-observer
---

# Story: 011-lifecycle-split-state-machine

> **Revision 2 (CP1 2026-07-13, CP2-approved).** The single `activated` status conflated
> "terms accepted, offer binding" with "this proposal's cart is my current active cart".
> This story splits it: `enabled` (cart focus, at most one per customer) ⇄ `accepted`
> (binding, cart kept but inactive). Cart switches become audited, event-dispatching
> state transitions — the user explicitly chose the stored pair over a derived
> projection (inception-log, CP1 rev2-A).

## User Story

**As a** customer with several negotiated proposals
**I want** exactly one proposal to read as "in my cart" while the others I have accepted read as accepted-but-parked
**So that** the status list truthfully tells me which offer I am currently checking out and which ones are waiting

## Acceptance Criteria

- [ ] **Given** the revised `StateMachine`, **When** the transition matrix is inspected/unit-tested, **Then** it is exactly: `draft → open|revoked`, `open → enabled|revoked|expired`, `enabled → accepted|ordered`, `accepted → enabled`, `ordered|revoked|expired → ∅` — and every move outside it (including all self-transitions and `accepted → ordered`, `accepted → revoked`, `accepted → expired`) throws `InvalidTransitionException`
- [ ] **Given** a customer with proposal A `enabled`, **When** proposal B is enabled, **Then** in the same operation A transitions `enabled → accepted` (its own `salesproposal_disabled` event + audit line, marked as auto-demotion carrying B's id) before B becomes `enabled`, and an integration test proves at most one `enabled` proposal per customer afterwards
- [ ] **Given** the `open → enabled` transition, **When** it commits, **Then** `enabled_at` is stamped (renamed from `activated_at`; same single-clock-read contract as before) — and `accepted → enabled` / `enabled → accepted` never touch `enabled_at` or `terms_accepted_at`
- [ ] **Given** the event layer, **When** transitions fire, **Then** `salesproposal_enabled` (renamed from `salesproposal_activated`; typed payload now carries the source status: `open` or `accepted`) and the new `salesproposal_disabled` (typed payload: proposal_id, actor, occurred_at, quote_id, `auto_demoted` bool, nullable `superseded_by_proposal_id`) are dispatched exactly once per transition, after persistence, and the audit observer writes one JSON line for each
- [ ] **Given** `CartLockGuard::assertMutable` (expert finding, CP3 2026-07-13 — the guard checks status EQUALITY today: `getStatus() !== STATUS_ACTIVATED` → unlocked, CartLockGuard.php:65), **When** the vocabulary is renamed, **Then** the check becomes **set membership `{enabled, accepted}`** — an `accepted` proposal's kept inactive cart MUST stay locked (integration-tested: qty/coupon/address mutations on a kept accepted cart throw `ProposalLockedException`); `ordered` remains unlocked (lock releases naturally)
- [ ] **Given** the full codebase after this story, **When** grepping for `activated`/`STATUS_ACTIVATED`/`ActivatedPayload`, **Then** no live vocabulary survives outside the migration patch (constants, interfaces, events.xml, audit strings, exception messages all renamed)

## Technical Notes

- `ProposalInterface`: `STATUS_ACTIVATED` → `STATUS_ENABLED`, new `STATUS_ACCEPTED`; `ACTIVATED_AT` → `ENABLED_AT`; getters/setters renamed. **Absorbed from story 012 (deferred 2026-07-13)**: the `db_schema.xml` column rename `activated_at` → `enabled_at` via `onCreate="migrateDataFrom(activated_at)"` + whitelist regeneration — schema only, NO data patch for existing status rows
- `StateMachine::TRANSITIONS` rewritten; `stamp()` adjusted (`open → enabled` stamps `enabled_at`; `enabled → ordered` stamps `order_id` as today); `assertNotActivatingAnExpiredProposal` renames to enablement wording and — per ADR-009, unchanged — applies **only** to `open → enabled`, never to `accepted → enabled` (an accepted offer does not lapse)
- Auto-demotion is the state machine caller's job (materializer, unit 003 story 006), not a hidden side effect inside `transition()` — but the *matrix* and the `salesproposal_disabled` payload live here
- `ProposalActivatedPayload` → `ProposalEnabledPayload` (+ source status field); new `ProposalDisabledPayload`; events.xml observer bindings updated; audit observer maps both to JSON lines
- **Decided at CP3 (expert finding 2)**: `auto_demoted` / `superseded_by_proposal_id` are **event-payload + audit-line data only** — no persisted columns; the audit log is the history of cart switches (consistent with the 1-column-per-feature scalability goal). `source_status` on the enabled payload is a constructor-asserted value (must be `open` or `accepted`, throw otherwise) — no free strings (expert finding 13)
- `EffectiveStatusProjector` / `StatusPresenter` (read-time expiry projection) updated for the new vocabulary — projection applies to `open` only, as today
- Unit tests: full-matrix legal/illegal sweep updated; event dispatch exactness; timestamps
- Cross-referenced FRs: FR-3 (matrix, invariant, rename), FR-14 (events)

## Dependencies

### Requires
- 006-lifecycle-state-machine, 007-domain-events, 008-audit-trail-observer (the artifacts being revised)

### Enables
- 012-status-rename-migration; unit 003 stories 006/007; unit 002 story 007; unit 007 story 007

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `enabled → enabled` (double-enable reaching the machine) | `InvalidTransitionException` — idempotent no-op is the service's job (ADR-008 unchanged) |
| Corrupt stored status (unknown value) | Reported via `InvalidTransitionException`, never silently repaired (unchanged) |
| `accepted` proposal past `expires_at` | NOT expired — expiry applies to `open` only (ADR-009); stays binding and re-enable-able |
| Demotion event fires but enabling transition then fails | Both run inside the materializer's transaction (unit 003 story 006); rollback restores A `enabled`, and the one-statement-wide dispatch-before-commit window is the already-accepted ADR-007 deviation |
