---
id: 004-sales-plane-rest-routes
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
story_type: api
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 005-proposal-management-api
implemented: true
depends_on:
  - 001-create-proposal-service
  - 002-draft-item-management
---

# Story: 004-sales-plane-rest-routes

## User Story

**As a** sales representative or back-office integration (admin token / OAuth)
**I want** a complete REST surface for creating, composing, opening, viewing, searching, and revoking proposals, protected by granular ACL resources
**So that** proposal management is fully API-first and each operation can be granted or withheld independently per role/integration

## Acceptance Criteria

- [ ] **Given** a token whose role has the matching ACL child, **When** each sales-plane route is called with valid input — `POST /V1/sales-proposals` (::create), `POST /V1/sales-proposals/:id/items` (::manage_items), `POST /V1/sales-proposals/:id/open` (::manage_items), `GET /V1/sales-proposals/:id` (::view_all), `GET /V1/sales-proposals?searchCriteria=` (::view_all), `GET /V1/customers/:customerId/sales-proposals` (::view_all), `DELETE /V1/sales-proposals/:id` (::revoke) — **Then** it returns 200 with the expected proposal payload (or list for the search/listing routes)
- [ ] **Given** no token, **When** any sales-plane route is called, **Then** the response is 401
- [ ] **Given** an admin token whose role lacks the specific ACL child for the route (even if it holds other children under the umbrella), **When** the route is called, **Then** the response is 403 — proving granularity, not just umbrella access
- [ ] **Given** invalid input per the story-003 matrix, **When** `POST /V1/sales-proposals` or `POST /V1/sales-proposals/:id/items` is called, **Then** the response is 400 (409 for non-draft item mutation) and the body carries the machine-readable `error_code`
- [ ] **Given** `GET /V1/sales-proposals?searchCriteria=` with filters (customer_id, status), pagination, and sorting, **When** called, **Then** results honor the SearchCriteria exactly (backed by unit-001 `getList`)
- [ ] **Given** `DELETE /V1/sales-proposals/:id` on a `draft`/`open` proposal, **When** called with ::revoke, **Then** the proposal is revoked via the service (story 001); on a non-revocable status the state-conflict `error_code` is returned (this endpoint's priority is Should per FR-12 — implement last within the story)

## Technical Notes

- `webapi.xml` and `acl.xml` both live in the **SalesProposalApi module** (MSI precedent; unit-brief constraint) — not in the domain module.
- ACL tree: umbrella `Vendor_SalesProposal::proposal` (declared by unit 001 as root anchor) with children `Vendor_SalesProposal::create`, `::manage_items`, `::revoke`, `::view_all`; one resource per operation per project security standard.
- Routes bind directly to `ProposalManagementInterface` / `ProposalRepositoryInterface` methods (`SalesProposalApi\Api`) — no webapi-specific controllers or logic; the webapi layer adds nothing beyond routing/auth because validation already lives in the services (stories 001–003).
- `GET /V1/customers/:customerId/sales-proposals` maps to a service method that applies a customer_id filter via the repository `getList` (no bespoke SQL).
- `DELETE /V1/sales-proposals/:id` maps to `revoke()` (soft lifecycle transition), not repository `delete()` — the aggregate is never hard-deleted through the sales plane.
- API tests in `Test/Api`, per endpoint: happy path, 401 (no token), 403 (missing ACL child), 400/409 validation matrix, correct status codes — per FR-12 and the project testing standard.

## Dependencies

### Requires
- 001-create-proposal-service (create/open/revoke service methods)
- 002-draft-item-management (item mutation service methods)
- 003-service-validation-errors (error_code surface asserted by API tests)
- Unit 001-proposal-domain (repository `getList`, ACL root resource)

### Enables
- Unit 006-api-rate-limiting (extractor matches these routes' service methods)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| GET /V1/sales-proposals/:id with a non-existent ID | 404 (NoSuchEntityException mapped), not 500 and not an empty 200 |
| searchCriteria with an unknown filter field | Handled per standard Magento getList behavior; never a 500 |
| Customer token used against a sales-plane route | 403 — customer tokens hold no admin ACL resources |
| :id path parameter non-numeric | 400 with validation error, not a PHP error |
| DELETE on an already-revoked proposal | 409/400 with state-conflict `error_code` (illegal transition), idempotency not silently faked |

## Out of Scope

- Customer-plane `/mine` routes and `self` resource (story 005)
- Enable endpoint (story 006)
- Rate limiting and Retry-After header (unit 006)
- Admin UI for these operations (documented assumption: sales plane is API-only)
- Service/business logic itself (stories 001–003; this story is wiring + API tests)
