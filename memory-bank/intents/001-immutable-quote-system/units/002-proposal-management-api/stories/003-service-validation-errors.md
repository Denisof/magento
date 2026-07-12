---
id: 003-service-validation-errors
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

# Story: 003-service-validation-errors

## User Story

**As an** API integrator (sales-plane or customer-plane client)
**I want** every invalid input rejected at the service layer with an HTTP-correct status and a machine-readable `error_code`
**So that** client applications can branch on stable codes instead of parsing translated human-readable messages

## Acceptance Criteria

- [ ] **Given** a create or item payload violating any rule in the validation matrix — unknown customer, unknown SKU, qty ≤ 0, negotiated price < 0, `expires_at` in the past, negative fee amount, non-simple product type — **When** the service method is called, **Then** a validation exception is thrown carrying a distinct, documented `error_code` per rule and nothing is persisted
- [ ] **Given** a validation failure surfaces through a REST route, **When** the client receives the response, **Then** the HTTP status is 400 (409 for state-conflict codes such as `proposal_not_draft`) and the response body exposes the `error_code` (e.g. via the webapi error parameters), matching FR-1/FR-2 acceptance criteria
- [ ] **Given** the same invalid input is submitted directly to the service (bypassing webapi, e.g. from the future frontend controller), **When** the service method is called, **Then** the identical exception and `error_code` result — proving validation lives in the service layer, not only at the API boundary
- [ ] **Given** a payload with multiple violations, **When** validated, **Then** the failure is deterministic and reports at least the first violated rule's `error_code` (documented ordering), never a bare `\Exception`
- [ ] **Given** the full validation matrix, **When** the unit test suite runs, **Then** every rule has at least one failing-path test and boundary values (qty = 0, price = 0 allowed, fee = 0 allowed, `expires_at` = now) are covered

## Technical Notes

- Implement `error_code` via `LocalizedException` subclasses carrying a code payload (unit-brief technology note): a domain validation exception in the `SalesProposal` module exposing `getErrorCode(): string`, with the code also placed in the exception's webapi-visible parameters so REST responses carry it without a custom error renderer.
- Never throw bare `\Exception`; always domain-specific types, chaining any underlying cause (`$e` passed as `$cause`) per project standard.
- Proposed code catalogue (stable strings, documented in API_DOCUMENTATION.md): `customer_not_found`, `sku_not_found`, `qty_not_positive`, `price_negative`, `expiry_in_past`, `fee_negative`, `product_type_not_supported`, `proposal_not_draft`.
- `expires_at` comparison in UTC (FR-10 convention); "in past" means strictly before now at validation time.
- Validators are collaborators of `ProposalManagement` (single responsibility): e.g. a create-input validator and an item-payload validator, each independently unit-testable; customer existence via `CustomerRepositoryInterface`, SKU/type via `ProductRepositoryInterface` with batch lookup.
- HTTP mapping: pure input errors → `\Magento\Framework\Webapi\Exception::HTTP_BAD_REQUEST` (400); status-conflict (`proposal_not_draft`) → 409-mapped exception, consistent with story 002.

## Dependencies

### Requires
- None within this unit (built alongside 001/002 in bolt 004; unit 001 provides the aggregate the validators inspect)

### Enables
- 001-create-proposal-service (consumes create-input validation)
- 002-draft-item-management (consumes item-payload validation)
- 004-sales-plane-rest-routes (400/409 matrix asserted by API tests)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `expires_at` exactly equal to current time | Rejected as in-past (strict "future" requirement); boundary unit-tested |
| Fee amount exactly 0 | Allowed (only negative fees rejected) |
| Negotiated price exactly 0 | Allowed (only price < 0 rejected) — a 100% negotiated discount is legal |
| Non-numeric / malformed qty or price reaching the service | Rejected with the corresponding `error_code`, never a PHP TypeError leaking as 500 |
| Customer ID exists but belongs to a different website than the target store | Rejected as unknown/invalid customer for that scope with `error_code` |

## Out of Scope

- Ownership validation for the customer plane (story 005 — separate cross-cutting service)
- Rate-limit (429) responses (unit 006)
- Materialization pre-flight validation: salability, currency drift (unit 003, FR-6)
- Rendering `error_code` in frontend messages (unit 007)
