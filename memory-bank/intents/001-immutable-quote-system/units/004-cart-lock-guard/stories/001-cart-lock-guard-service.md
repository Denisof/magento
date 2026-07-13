---
id: 001-cart-lock-guard-service
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 010-cart-lock-guard
implemented: true
depends_on: []
---

# Story: 001-cart-lock-guard-service

## User Story

**As a** sales representative who negotiated fixed prices on a proposal
**I want** a single lock-decision service that authoritatively decides whether a materialized quote may be mutated
**So that** every enforcement seam in the system delegates to one place and negotiated prices can never be corrupted by an uncovered or inconsistent lock check

## Acceptance Criteria

- [ ] **Given** a quote materialized from an `activated` proposal, **When** `CartLockGuard::assertMutable($quote, $operation)` is called, **Then** it throws `ProposalLockedException` carrying a context-aware, actionable message that names the blocked operation and references the linked proposal
- [ ] **Given** a normal quote with no linked proposal, **When** `assertMutable()` is called, **Then** it returns void and no exception is thrown
- [ ] **Given** the guard is invoked multiple times within one request for the same quote, **When** lock state is resolved, **Then** the `ProposalRepository::getByQuoteId()` lookup (indexed by `materialized_quote_id`) issues at most 1 query per request — subsequent calls hit the request-scope cache (NFR Performance: guard lock check ≤1 query/request)
- [ ] **Given** any plugged core method declaring `@throws LocalizedException` (or a subclass in that family), **When** `ProposalLockedException` propagates through it, **Then** the exception satisfies the declared `@throws` contract because it extends the `LocalizedException` family
- [ ] **Given** the full module codebase, **When** searched for lock-state decisions, **Then** `CartLockGuard` is the ONLY class that decides whether a quote is locked — no plugin, controller, or observer inlines the check (cross-cutting decision in one service, per project standard)
- [ ] **Given** a `NoSuchEntityException` from the repository lookup (no proposal for the quote), **When** the guard resolves lock state, **Then** the quote is treated as mutable and the negative result is also request-cached (no repeated misses)

## Acceptance Criteria (added — ADR-005, Stage 5 review of bolt 002)

- [ ] **Given** repeated lock checks in one request, **When** the class is reviewed, **Then** the guard is STATELESS — it holds no cache of its own and therefore has nothing to reset. The ≤1-query budget is met entirely by `ProposalRepository`'s identity map (ADR-005), which already implements `ResetAfterRequestInterface`; adding a second cache in the guard would duplicate that state and reintroduce the exact cross-request staleness this AC exists to prevent. (Amended at the bolt-010 design gate: the original wording demanded the guard cache + reset, contradicting this story's own technical note.)
- [ ] **Given** a unit test, **When** `_resetState()` is called, **Then** the next lookup re-queries rather than serving the previous request's answer

## Technical Notes

- `CartLockGuardInterface` defined in the Api/ namespace (`SalesProposalApi`), implementation in the domain module (`SalesProposal`), wired via di.xml preference
- Lock lookup delegates to unit 001 `ProposalRepositoryInterface::getByQuoteId()`; the request-scope identity map (FR-4) is the caching layer — the guard must not add a second cache with its own invalidation problem
- `ProposalLockedException` extends the `LocalizedException` family so it is throwable through every plugged core method's declared `@throws` without breaking contracts (project constraint)
- Exception message is context-aware: built from the `$operation` label passed by each seam (e.g. "update item quantity", "apply coupon") and actionable (points the customer at the proposal)
- Consumers (stories 002/004/005/006) are stateless ≤3-line plugins that never mutate `$subject`, never plug same-module classes, and prefer before-plugins — the guard's contract must support that shape (single void-or-throw call)
- Event dispatch and audit for blocked attempts are wired in story 003; this story provides the single choke point they hook into
- GraphQL cart mutations and Multishipping are documented out of scope (extension path in ARCHITECTURE.md) — the guard does not attempt to cover them

## Dependencies

### Requires
- Unit 001 (proposal-domain): `ProposalRepositoryInterface::getByQuoteId()` with request-scope identity map and `materialized_quote_id` index

### Enables
- 002-cart-item-and-coupon-seams
- 003-blocked-attempt-events-audit
- 004-address-and-shipping-seams
- 005-login-merge-guard
- 006-admin-order-create-seam

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Quote linked to a proposal whose status is `ordered` (order placed, quote inactive) | Not treated as locked for an active-cart mutation path — lock releases naturally with the quote's lifecycle; guard decision derives from proposal state, not mere linkage |
| Quote with null/unsaved ID passed to the guard | No lookup attempted against a null key; quote treated as mutable, no query wasted |
| Repository lookup fails with an infrastructure error (not `NoSuchEntityException`) | Exception chained and propagated (`throw new ... ($e)`) — never swallowed into a silent "mutable" answer |
| Same request touches two different quotes (e.g. merge source + target) | Request cache is keyed per quote ID; each quote gets at most one lookup, no cross-contamination |

## Out of Scope

- Plugin seams themselves (stories 002, 004, 005, 006)
- `salesproposal_modification_blocked` event dispatch and audit line (story 003)
- GraphQL cart mutations and Multishipping coverage (documented bypasses, extension path in ARCHITECTURE.md)
- Proposal state machine and repository implementation (unit 001)
- Frontend surfacing of the guard error message (unit 007)
