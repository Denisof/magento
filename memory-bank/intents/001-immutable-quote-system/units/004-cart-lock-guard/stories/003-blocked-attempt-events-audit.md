---
id: 003-blocked-attempt-events-audit
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 010-cart-lock-guard
implemented: true
depends_on: [001-cart-lock-guard-service]
---

# Story: 003-blocked-attempt-events-audit

## User Story

**As a** compliance-minded store operator
**I want** every blocked modification attempt on a locked quote to dispatch a domain event and write a structured audit record
**So that** there is a complete, machine-readable trail of who tried to change a negotiated quote, when, from where, and with what result

## Acceptance Criteria

- [ ] **Given** any guard block on any seam, **When** `ProposalLockedException` is raised, **Then** `salesproposal_modification_blocked` is dispatched exactly once per block with a typed payload object (no raw arrays) carrying `quote_id`, `proposal_id`, `operation`, `actor` (FR-14)
- [ ] **Given** a dispatched `salesproposal_modification_blocked` event, **When** the audit observer handles it, **Then** exactly one parseable JSON line is appended to `var/log/sales_proposal_audit.log` containing all five fields: who (actor type + id), what (operation + quote/proposal ids), when (ISO 8601), IP, result (`blocked`) (FR-15)
- [ ] **Given** a guard block during a single request that triggers multiple guard calls for the same failed operation, **When** the block is recorded, **Then** the event fires exactly once for that block (integration-observed, per FR-14 "exactly once")
- [ ] **Given** a normal (unlocked) quote passing through any seam, **When** the operation succeeds, **Then** no `salesproposal_modification_blocked` event and no audit line are produced
- [ ] **Given** the audit log and the operational log, **When** a block is recorded, **Then** the audit JSON line goes to the dedicated audit log only — operational logging stays in a separate file (PSR-3, injected `LoggerInterface`, context arrays not interpolated strings)

## Acceptance Criteria (added — Stage 5 security review of bolt 003)

- [ ] **Given** the `operation` string carried by `ProposalModificationBlockedPayload`, **When** the guard dispatches a blocked-attempt event, **Then** `operation` comes from a fixed, guard-defined enum of seam names (e.g. `cart_item_save`, `coupon_set`) and is NEVER raw request input — it lands in the audit log, and free-text there is an injection surface (the formatter escapes it, but an unbounded attacker-controlled field in a compliance log is still wrong)
- [ ] **Given** an actor for a blocked attempt, **When** the `TransitionContext`/payload is built, **Then** the actor is derived from the session/token, never from caller-supplied data (see unit 002 story 001 — same trust boundary)

## Technical Notes

- Domain emits, audit listens (FR-15 pattern): the guard/block path dispatches the event; a dedicated observer subscribed to `salesproposal_modification_blocked` writes the audit line — seam plugins stay ≤3 lines and contain no logging or dispatch code themselves
- Event payload is a typed object documented in ARCHITECTURE.md; `actor` covers customer, admin, and integration callers (polymorphic actor typing consistent with `created_by_id`/`created_by_type`)
- Dispatch happens at the single choke point (guard block path), not per-plugin — this is what makes "exactly once" structurally guaranteed across all six seams, including seams added later
- Audit writer reuses unit 001 event/audit infrastructure (dedicated PSR-3 audit logger channel writing structured JSON lines); IP resolved from the request context, absent/CLI contexts recorded explicitly rather than omitted
- Event dispatch and audit failures must never turn a block into a success: the `ProposalLockedException` still propagates; observability errors are chained/logged operationally, never swallowed silently
- Plugins remain stateless and never mutate `$subject`; no same-module classes are plugged

## Dependencies

### Requires
- 001-cart-lock-guard-service (the block choke point this story instruments)
- Unit 001 (proposal-domain): event/audit infrastructure (audit logger, event payload conventions)

### Enables
- 002-cart-item-and-coupon-seams, 004-address-and-shipping-seams, 005-login-merge-guard, 006-admin-order-create-seam (their FR-7 "blocks audited + event dispatched" acceptance criteria)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Block triggered from a context with no resolvable client IP (e.g. CLI/cron-driven flow) | Audit line still written with all five fields; IP field explicitly marked (e.g. `null`/`cli`), never a missing key |
| Audit log file not writable at block time | `ProposalLockedException` still propagates (block holds); the logging failure is reported operationally with the original cause chained |
| Anonymous/guest actor hits a seam on a locked quote (e.g. pre-login flow touching a locked target) | Event and audit line still produced; actor recorded with an explicit guest/unknown type rather than a fabricated ID. This requires a NON-THROWING actor path: `ActorResolver::resolve()` correctly refuses unresolvable identities for state transitions (ADR-010), so blocked-attempt recording uses a separate audit-only resolver that degrades to guest/unknown instead of throwing (approved at the bolt-010 design gate) |
| Two distinct blocked operations in one request (e.g. item save then coupon set) | Two events, two audit lines — "exactly once" is per block, not per request |

## Out of Scope

- The seam plugins themselves (stories 002, 004, 005, 006)
- Audit of legal state-machine transitions and rate-limit rejections (unit 001 / FR-13 scope)
- Event payloads for the other six `salesproposal_*` events (unit 001, FR-14)
- Alerting/monitoring on top of the audit log
- Frontend messaging of blocked attempts (unit 007)
