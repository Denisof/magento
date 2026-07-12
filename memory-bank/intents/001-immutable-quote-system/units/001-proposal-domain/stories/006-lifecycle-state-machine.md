---
id: 006-lifecycle-state-machine
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 003-proposal-domain
implemented: true
depends_on:
  - 004-proposal-models-and-resources
---

# Story: 006-lifecycle-state-machine

## User Story

**As a** developer
**I want** a single `StateMachine` service that is the sole writer of the proposal status field, enforcing the legal transition matrix
**So that** the proposal lifecycle is provably correct and no code path can put a proposal into an illegal state (FR-3)

## Acceptance Criteria

- [ ] **Given** a proposal in a source status, **When** `StateMachine::transition()` is called for each legal move — `draft→open`, `open→activated`, `activated→ordered`, `draft→revoked`, `open→revoked`, `open→expired` — **Then** the new status is persisted via the repository and the call succeeds
- [ ] **Given** a proposal in any status, **When** a transition outside the legal matrix is attempted (e.g. `draft→activated`, `ordered→revoked`, `expired→open`, `revoked→open`, same-state `open→open`), **Then** `InvalidTransitionException` (domain exception extending `LocalizedException`) is thrown with an actionable message naming both states, and the stored status is unchanged
- [ ] **Given** the unit test suite, **When** run, **Then** the FULL 6×6 matrix (every source × target pair) is asserted — each pair either succeeds or throws `InvalidTransitionException`; no pair is untested
- [ ] **Given** the module codebase, **When** searched for status writes, **Then** `StateMachine` is the only class invoking the status setter for business transitions (data-layer hydration excepted) — verified by a documented convention and code review checklist in the class PHPDoc
- [ ] **Given** a successful transition, **When** persistence fails inside the repository save, **Then** the exception is chained and re-thrown as a domain exception, no event is dispatched, and the in-memory model is not left claiming the new status as persisted

## Technical Notes

- Transition matrix as a private constant map `[from => [allowed targets]]`: `draft => [open, revoked]`, `open => [activated, revoked, expired]`, `activated => [ordered]`, terminal: `ordered`, `revoked`, `expired`
- `InvalidTransitionException` lives in the Api module (part of the public contract, referenceable in `@throws` by unit 002 services); extends `Magento\Framework\Exception\LocalizedException`; always constructed with `__()` phrase — and when wrapping a lower-level failure, chain the original exception as `$cause`
- `transition(ProposalInterface $proposal, string $targetStatus, TransitionContext $context)` — context carries actor (`created_by_type`/id or customer id) and metadata needed by events (story 007) and audit (story 008); event dispatch is integrated in story 007, so design the seam now (single post-persist hook point)
- Status value constants on `ProposalInterface` (`STATUS_DRAFT` … `STATUS_EXPIRED`) — no magic strings
- Persist via `ProposalRepositoryInterface` (story 005), not resource models directly; identity map stays consistent automatically
- Cyclomatic complexity guard: matrix lookup keeps `transition()` trivially simple — no per-transition if/else ladders
- Unit tests in `Test/Unit` with mocked repository covering the full matrix (legal + illegal) in the same commit; this is a named success criterion of the unit

## Dependencies

### Requires
- 004-proposal-models-and-resources

### Enables
- 007-domain-events (dispatch hooked into the post-transition seam)
- 009-expiration-cron (uses `StateMachine` for `open→expired`; never sets status itself)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Transition to the current status (e.g. `open→open`) | `InvalidTransitionException` — self-transitions are not in the matrix; idempotency concerns (re-enable) are handled at the service layer, not by silent no-op transitions |
| Unknown/garbage target status string | `InvalidTransitionException` (or dedicated validation) — never persisted |
| Proposal loaded with an unknown stored status (corrupt data) | Any transition attempt throws `InvalidTransitionException`; proposal is never "repaired" silently |
| Two transitions on the same instance in one request (`draft→open`, then `open→revoked`) | Both succeed sequentially — matrix is evaluated against the current (updated) status |

## Out of Scope

- Event payloads and dispatch content (story 007 fills the seam)
- Audit logging (story 008)
- Read-time expiry derivation and the cron sweep (story 009) — this story only provides the `open→expired` transition they invoke
- Who is ALLOWED to trigger a transition (authorization is unit 002's service layer)
