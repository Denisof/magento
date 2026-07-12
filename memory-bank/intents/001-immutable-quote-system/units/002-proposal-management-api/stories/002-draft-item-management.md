---
id: 002-draft-item-management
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

# Story: 002-draft-item-management

## User Story

**As a** sales representative (sales plane)
**I want** to add, update, and remove proposal items by SKU with quantity, negotiated unit price, and sort order — only while the proposal is in draft
**So that** I can compose the negotiated line items freely during drafting, while the proposal contents become untouchable once it is opened to the customer

## Acceptance Criteria

- [ ] **Given** a proposal in `draft` status and a valid simple-product SKU with qty > 0, negotiated base price ≥ 0, and a sort order, **When** the item add/update operation is called, **Then** the item is persisted on the proposal with the negotiated unit price stored in the website base currency and the response returns the updated proposal (200 at the API layer)
- [ ] **Given** a proposal in `draft` status with an existing item, **When** the item is updated (qty/price/sort order) or removed, **Then** the change is persisted and reflected in the returned proposal
- [ ] **Given** a proposal in any non-`draft` status (`open`, `activated`, `ordered`, `revoked`, `expired`), **When** any item add/update/remove operation is attempted, **Then** the service throws a domain exception mapped to 409/400 carrying a machine-readable `error_code` (e.g. `proposal_not_draft`) and the proposal is unchanged
- [ ] **Given** an item payload referencing a non-simple product type (configurable, bundle, grouped, virtual, downloadable), **When** the operation is called, **Then** it is rejected with an explicit message and `error_code` stating that v1 supports simple products only
- [ ] **Given** an item payload with an unknown SKU, qty ≤ 0, or price < 0, **When** the operation is called, **Then** a service-layer validation exception with the corresponding `error_code` is thrown (matrix in story 003) and nothing is persisted

## Acceptance Criteria (added — ADR-004, security review of bolt 001)

- [ ] **Given** an item payload that also carries `row_total` or `proposal_id`, **When** the item is added, **Then** both are ignored: `row_total` is recomputed as `qty × negotiated_price` server-side and `proposal_id` comes from the route, so an item can never be grafted onto another proposal's aggregate — asserted by an API test with a hostile body
- [ ] **Given** the route binding, **When** reviewed, **Then** it uses `ProposalItemRequestInterface` (sku, qty, negotiated_price, sort_order only), never `ProposalItemInterface`

## Technical Notes

- Item operations live on `ProposalManagementInterface` (`SalesProposalApi\Api`); items are part of the proposal aggregate — persist via unit-001 `ProposalRepositoryInterface` saving the aggregate, no separate item table access from this service.
- The draft-only guard is asserted in the service layer against the loaded proposal's status — never rely on the webapi layer or the caller to enforce it. Status is read, never written, here.
- Negotiated unit price is defined in the **website base currency** (intent constraint); no currency conversion happens at item-management time — conversion is materialization's concern (unit 003).
- SKU resolution and product-type check via `ProductRepositoryInterface::get($sku)` — batch-load SKUs when multiple items are submitted in one call (no N+1 lookups per item).
- Update semantics: an add call for a SKU already on the proposal updates that line (qty/price/sort order) rather than duplicating it.
- Unit tests in `Test/Unit` cover legal draft mutations plus every rejection path (each non-draft status, non-simple type, invalid payload); ≥80% coverage.

## Dependencies

### Requires
- Unit 001-proposal-domain: proposal aggregate with item collection, `ProposalRepositoryInterface`

### Enables
- 004-sales-plane-rest-routes (`POST /V1/sales-proposals/:id/items` binds to these operations)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Same SKU submitted twice in one request | Single line results (last wins or merged) — no duplicate rows; behavior deterministic and tested |
| Remove of a SKU not present on the proposal | Validation error with `error_code`; proposal unchanged |
| SKU exists but product is disabled | Treated per validation matrix (story 003) as not addable; explicit `error_code`, nothing persisted |
| Sort order collision between two items | Both persist; ties broken deterministically (secondary sort by item ID) |
| Batch request where one of several items is invalid | Whole operation rejected atomically — no partial item writes |

## Out of Scope

- Validation matrix implementation and error-code catalogue (story 003 — this story consumes it)
- REST route and ACL wiring (story 004)
- Salability/stock checks — deferred to materialization pre-flight (unit 003, FR-6)
- Price conversion to display currency (unit 003)
- Configurable/bundle/grouped product support (explicitly v1-excluded)
