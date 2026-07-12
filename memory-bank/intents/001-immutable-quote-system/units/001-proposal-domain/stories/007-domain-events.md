---
id: 007-domain-events
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 003-proposal-domain
implemented: true
depends_on:
  - 006-lifecycle-state-machine
---

# Story: 007-domain-events

## User Story

**As a** developer
**I want** typed payload objects for the seven `salesproposal_*` domain events, dispatched exactly once per state transition
**So that** observers (audit trail, order linkage, future integrations) consume a stable, documented, type-safe event surface (FR-14)

## Acceptance Criteria

- [ ] **Given** the event payload classes, **When** inspected, **Then** there is one typed payload object per event — `salesproposal_created`, `salesproposal_opened`, `salesproposal_activated`, `salesproposal_revoked`, `salesproposal_expired`, `salesproposal_ordered`, `salesproposal_modification_blocked` — with typed getters and no raw associative arrays as the payload contract
- [ ] **Given** the `salesproposal_modification_blocked` payload, **When** inspected, **Then** it carries exactly the FR-14 fields: `quote_id`, `proposal_id`, `operation`, `actor` (typed)
- [ ] **Given** a legal state machine transition, **When** it completes and persists, **Then** the matching event is dispatched exactly once with the typed payload — verified by an integration test with a recording observer asserting one-and-only-one dispatch per transition
- [ ] **Given** a failed transition (`InvalidTransitionException` or persistence failure), **When** the exception propagates, **Then** NO event is dispatched (events fire only after successful persistence)
- [ ] **Given** the lifecycle transition→event mapping, **When** reviewed, **Then** it is: `draft→open` ⇒ `salesproposal_opened`, `open→activated` ⇒ `salesproposal_activated`, `draft/open→revoked` ⇒ `salesproposal_revoked`, `open→expired` ⇒ `salesproposal_expired`, `activated→ordered` ⇒ `salesproposal_ordered`; `salesproposal_created` is dispatched on initial persistence of a new draft proposal (creation is not a matrix transition)

## Technical Notes

- Dispatch via injected `Magento\Framework\Event\ManagerInterface` from the StateMachine's post-persist seam (story 006); Magento observers receive `$observer->getData('payload')` (or a named key per event) holding the typed object — document the key names
- Payload classes are immutable value objects (constructor-set, getters only, `final`), living in the domain module; common fields: proposal id, customer id, status from/to, actor (`created_by_type` + id), ISO 8601 UTC timestamp — the audit observer (story 008) needs who/what/when from the payload alone
- `salesproposal_modification_blocked` payload class is DEFINED here (part of the typed event surface) but its dispatcher is the CartLockGuard (unit 004) — this story only ships the type and documents the contract
- `salesproposal_created` dispatch point: the creation flow seam (repository/service post-save for new entities) — keep it exactly-once (guard against re-dispatch on subsequent saves of the same entity)
- Event names as class constants — no string literals scattered across dispatch sites
- Unit tests: payload construction/typing; integration test with a test observer registered via a test `events.xml` fixture proving exactly-once dispatch per transition — same commit
- Payload objects must be documented in ARCHITECTURE.md per FR-14 acceptance criteria (note for the docs task; do not create the doc in this story if it does not exist yet)

## Dependencies

### Requires
- 006-lifecycle-state-machine

### Enables
- 008-audit-trail-observer (subscribes to these events)
- 009-expiration-cron (each expired proposal emits `salesproposal_expired` through this mechanism)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Observer throws during dispatch | Synchronous Magento dispatch propagates — transition is already persisted; documented behavior (audit observer in 008 must therefore never throw) |
| Batch expiration of N proposals (cron) | N distinct `salesproposal_expired` events, one per proposal — never a single aggregate event |
| Same proposal saved twice without a status change | No lifecycle event dispatched — events are bound to transitions/creation, not to saves |

## Out of Scope

- The audit observer itself (story 008)
- Dispatching `salesproposal_modification_blocked` (CartLockGuard, unit 004 — only the payload type ships here)
- Async/queue-based event delivery (synchronous event manager only)
