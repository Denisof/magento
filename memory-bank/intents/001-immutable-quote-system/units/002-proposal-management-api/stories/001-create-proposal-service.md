---
id: 001-create-proposal-service
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 004-proposal-management-api
implemented: true
depends_on: []
---

# Story: 001-create-proposal-service

## User Story

**As a** sales representative (sales plane: admin token / OAuth integration)
**I want** to create a draft proposal for a registered customer and later open or revoke it
**So that** I can compose a negotiated quote and control its lifecycle before the customer sees it

## Acceptance Criteria

- [ ] **Given** a valid registered customer ID, store ID, name, optional customer PO reference, optional future `expires_at`, non-negative custom fees, **When** `ProposalManagementInterface::create()` is called, **Then** a proposal is persisted in `draft` status with `created_by_id`/`created_by_type` recorded and a `currency_code` snapshot of the website base currency at creation time
- [ ] **Given** a proposal in `draft` status, **When** `open()` is called, **Then** the transition is executed via the unit-001 `StateMachine` (never by setting the status field directly) and the persisted proposal returns status `open`
- [ ] **Given** a proposal in `draft` or `open` status, **When** `revoke()` is called, **Then** the proposal transitions to `revoked` via the `StateMachine`
- [ ] **Given** a proposal in a status where the transition is illegal (e.g. revoke on `ordered`, open on `revoked`), **When** `open()` or `revoke()` is called, **Then** the `StateMachine`'s `InvalidTransitionException` propagates as a 409-mapped domain exception with a machine-readable `error_code` and no status change is persisted
- [ ] **Given** create input with an unknown customer, expiry in the past, or a negative fee, **When** `create()` is called, **Then** a validation exception carrying the corresponding `error_code` is thrown at the service layer and nothing is persisted (detailed matrix in story 003)

## Acceptance Criteria (added — ADR-004, security review of bolt 001)

- [ ] **Given** a create request whose body also carries `status`, `grand_total`, `materialized_quote_id`, `order_id`, `terms_accepted_at`, `activated_at`, `created_by_id`, `created_by_type`, or `entity_id`, **When** the proposal is created, **Then** every one of those values is ignored: status is `draft` (set only via the StateMachine), `grand_total` is recomputed server-side, `created_by_*` is derived from `UserContextInterface`, and the linkage/timestamp fields are null — asserted by an API test that POSTs a hostile body
- [ ] **Given** the service signature, **When** reviewed, **Then** the webapi route binds `ProposalCreateRequestInterface` (client-settable fields only: name, customer_id, store_id, customer_reference, expires_at, fees) — never `ProposalInterface`, whose setters would otherwise be mass-assignable by `ServiceInputProcessor`

## Acceptance Criteria (added — Stage 5 security review of bolt 003: actor spoofing)

- [ ] **Given** any service method that builds a `TransitionContext`, **When** reviewed, **Then** the actor id comes ONLY from a trusted source — `Magento\Authorization\Model\UserContextInterface` / the webapi token for customers, the admin auth session for admins — and NEVER from a request body, query parameter, or any caller-supplied field. `TransitionContext::admin()/customer()/integration()` are plain factories: nothing in the domain layer stops a caller claiming to be `admin:1`, so the trust boundary is here
- [ ] **Given** a customer-plane request, **When** it drives any transition, **Then** an API test proves it cannot produce an admin-typed or system-typed audit record (the audit trail's `who` is only as trustworthy as this)

## Technical Notes

- Implement against `ProposalManagementInterface` declared in the `SalesProposalApi\Api` namespace; concrete class in the `SalesProposal` domain module wired via di.xml preference. Constructor injection only.
- Persistence exclusively through unit-001 `ProposalRepositoryInterface`; status transitions exclusively through unit-001 `StateMachine` — this service never writes the status field (project architecture rule: single dedicated state class).
- `currency_code` is an integrity snapshot only, not a pricing input: read the website base currency for the given store at creation time (via `StoreManagerInterface` / store resolution from the store-scoped input).
- `created_by` is the polymorphic pair `created_by_id` + `created_by_type` (admin / integration); resolve the actor from the request context in the webapi layer and pass it into the service explicitly.
- Input validation happens in this service (not only in webapi routing) per the project standard; validation rules and error codes are specified in story 003 and reused here.
- Domain events (`salesproposal_created`, `salesproposal_opened`, `salesproposal_revoked`) and audit records are dispatched by the unit-001 state machine / event layer — do not duplicate dispatching here.
- Unit tests in `Test/Unit` covering legal create/open/revoke paths and illegal transitions; ≥80% coverage of the service.

## Dependencies

### Requires
- Unit 001-proposal-domain: `ProposalRepositoryInterface`, `StateMachine`, data contracts (cross-unit dependency; no story in this unit)

### Enables
- 004-sales-plane-rest-routes (routes bind to these service methods)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `expires_at` omitted | Proposal created with no expiry; valid indefinitely until revoked/ordered |
| Create with zero fees / empty fee list | Valid; proposal created with no custom fees |
| `open()` called twice on the same proposal | Second call rejected as illegal transition (`open → open` not in matrix), no event double-dispatch |
| Customer exists but store ID is invalid/mismatched | Service-layer validation error with `error_code`, nothing persisted |

## Out of Scope

- REST route and ACL wiring (story 004)
- Validation matrix implementation details and full error-code catalogue (story 003)
- Item management (story 002)
- State machine internals, repository, events/audit emission (unit 001)
- Rate limiting (unit 006)
