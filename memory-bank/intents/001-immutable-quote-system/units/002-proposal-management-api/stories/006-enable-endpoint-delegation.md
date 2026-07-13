---
id: 006-enable-endpoint-delegation
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
story_type: api
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 009-proposal-management-api
implemented: true
depends_on: []
---

# Story: 006-enable-endpoint-delegation

## User Story

**As a** registered customer authenticated with a customer token
**I want** to enable one of my open proposals via `POST /V1/sales-proposals/mine/:id/enable`
**So that** the negotiated quote is materialized into my active cart and I can proceed to checkout

## Acceptance Criteria

- [ ] **Given** a valid customer token owning an `open`, non-expired proposal, **When** `POST /V1/sales-proposals/mine/:id/enable` is called with body `accept_terms: true`, **Then** it returns 200 with the proposal in `activated` status, `terms_accepted_at` recorded (UTC) before materialization, and materialization performed by `MaterializerInterface::materialize()`
- [ ] **Given** an enable request without `accept_terms: true` (absent or false), **When** the service method runs, **Then** the response is 400 with `error_code: terms_not_accepted`, the materializer is never invoked, and no timestamp or status change is persisted
- [ ] **Given** a valid customer token and a proposal owned by another customer, **When** enable is called, **Then** the response is 403/404 with no data leak, the materializer is **never invoked**, and no status change occurs
- [ ] **Given** no token, **When** enable is called, **Then** the response is 401
- [ ] **Given** a proposal not in an enableable state (draft, revoked, ordered, or `expires_at` in the past even before the expiry cron ran), **When** enable is called, **Then** the error raised by the materializer/state machine propagates with HTTP-correct status and machine-readable `error_code`; the enable service adds no state logic of its own
- [ ] **Given** the enable service method implementation, **When** reviewed, **Then** its body is an ownership assertion plus delegation to `MaterializerInterface` in ≤3 lines — no inlined checks, no materialization logic

## Technical Notes

- `MaterializerInterface` is declared in the `SalesProposalApi\Api` namespace (contract lives in the Api module); the concrete `ProposalMaterializer` comes from unit 003-checkout-materialization. This story compiles and unit-tests against the interface with a mock — bolt 009 is gated on unit 003 only for the end-to-end/API-test pass (unit-brief note: route stays in this unit for single-module webapi/ACL consolidation).
- `webapi.xml` entry in the SalesProposalApi module, resource `self`, `%customer_id%` force-default from the token — same pattern as story 005.
- Method shape (project ≤3-line delegation standard for cross-cutting checks):
  1. `$this->ownershipValidator->assert($proposalId, $customerId);`
  2. `$this->termsAcceptance->record($proposalId, $acceptTerms);` — validates the explicit flag (throws `ProposalValidationException` with `terms_not_accepted` if not true) and stamps `terms_accepted_at`
  3. `return $this->materializer->materialize($proposalId);`
  Reuse the story-005 `OwnershipValidator` — do not implement a second ownership decision point. Enabling constitutes T&C acceptance (FR-6 / APPROACH §3); the acceptance is audited via the domain event flow.
- All enable-time business rules (open-status requirement, read-time expiry, currency-drift refusal, salability pre-flight, total verification, idempotent re-enable) belong to the materializer per FR-6 — this endpoint must not duplicate or pre-empt them; it only guarantees the caller owns the proposal.
- Exceptions from the materializer are chained/propagated, never swallowed or re-wrapped without `$cause` (project exception standard).
- Tests: unit test with a mocked `MaterializerInterface` proving ownership-denied never reaches the materializer and success returns its result; API tests (once unit 003 lands): happy path, 401, cross-customer 403/404, non-enableable-state error path, and double-enable returning 200 idempotently without a second quote (FR-6).

## Dependencies

### Requires
- 005-customer-mine-endpoints (`OwnershipValidator`, `/mine` route family and `self` wiring pattern)
- Unit 003-checkout-materialization (concrete `MaterializerInterface` implementation — bolt gate for integration/API test execution; interface-only for compilation)

### Enables
- Unit 007-proposal-frontend-hyva (frontend enable controller delegates to the same service path)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Enable called twice for the same proposal | Second call is idempotent per FR-6 (materializer switches the existing materialized cart active); endpoint adds no dedup logic of its own |
| Materializer throws (stock, currency drift, total mismatch) | Error propagates with its `error_code` and correct status; proposal untouched (rollback is the materializer's contract), attempt audited by domain layer |
| Enable on an expired-but-not-yet-cron-flipped proposal | Rejected via read-time expiry inside the materializer path with actionable error (FR-10) |
| Enable ID exists but belongs to another store/website than the token's context | Ownership/scope assertion fails → 403/404, materializer not invoked |

## Out of Scope

- Materializer implementation: quote creation, price conversion, fees, pre/post-flight checks, rollback, idempotency mechanics (unit 003)
- Cart lock enforcement after activation (unit 004 guard scope / FR-7)
- Frontend enable button and CSRF form-key flow (unit 007)
- Rate limiting on this route (unit 006)
