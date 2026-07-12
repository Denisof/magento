---
id: 005-customer-mine-endpoints
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
story_type: api
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 005-proposal-management-api
implemented: true
depends_on: []
---

# Story: 005-customer-mine-endpoints

## User Story

**As a** registered customer authenticated with a customer token
**I want** to list my own proposals and view an individual one via `/mine` endpoints
**So that** I can review the quotes prepared for me — and only mine — before deciding to activate one

## Acceptance Criteria

- [ ] **Given** a valid customer token, **When** `GET /V1/sales-proposals/mine` is called, **Then** it returns 200 with only proposals whose customer_id matches the token's customer — the customer ID comes from the token context, never from request input
- [ ] **Given** a valid customer token owning proposal :id, **When** `GET /V1/sales-proposals/mine/:id` is called, **Then** it returns 200 with the full proposal payload (items, fees, status, expiry)
- [ ] **Given** a valid customer token and a proposal :id owned by a **different** customer, **When** `GET /V1/sales-proposals/mine/:id` is called, **Then** the response is 403/404 with no proposal data in the body — indistinguishable from a non-existent ID, so existence of other customers' proposals cannot be probed
- [ ] **Given** no token or an anonymous/guest request, **When** either `/mine` route is called, **Then** the response is 401 (guests are out of scope per FR-5)
- [ ] **Given** the ownership check were removed from the webapi layer only, **When** the service method is invoked directly with a foreign proposal ID + customer ID, **Then** the service itself still denies access — an API test plus a unit test prove the validation lives in the service layer, not only in webapi `self` routing

## Acceptance Criteria (added — ADR-004, security review of bolt 001)

- [ ] **Given** the `/mine/:id` route, **When** its wiring is reviewed, **Then** it does NOT bind directly to `ProposalRepositoryInterface::get()` — `self` proves only that *some* customer is authenticated, not ownership of that ID. It goes through a customer-scoped service method asserting `proposal.getCustomerId() === userContext.getUserId()`
- [ ] **Given** an authenticated customer requesting another customer's proposal ID, **When** `/mine/:id` is called, **Then** the response is `404 NoSuchEntityException` — deliberately not 403, which would confirm the ID exists and enable enumeration of the negotiated prices and PO references of other customers

## Technical Notes

- `webapi.xml` entries in the SalesProposalApi module use resource `self`; the bound service methods take `$customerId` resolved by the webapi framework from the token (`%customer_id%` force-default parameter) — the client can never supply it.
- Defense in depth: `self` restricts the plane, but per the NFR Security table ownership must additionally be validated in the service layer. Implement the unit-brief `OwnershipValidator` (proposalId + customerId → assert) as the ONE cross-cutting access-decision service; the `/mine` service methods delegate to it in ≤3 lines per the project standard — never inline the comparison.
- On ownership failure throw `NoSuchEntityException` (renders as 404) rather than an authorization exception that confirms existence — no data leak, matching FR-5's "403/404 (no data leak)".
- `mine` list = repository `getList` with a customer_id filter built server-side; optionally merged with caller-supplied SearchCriteria but the customer_id filter is always forced and cannot be overridden.
- Listing must be index-backed (`customer_id + status` index from unit 001) with no N+1 across the page (unit success criterion); load items via the aggregate, not per-row lookups.
- Read-time expiry derivation (FR-10) applies: an `open` proposal past `expires_at` renders as `expired` in `/mine` responses even before the cron ran.
- API tests in `Test/Api`: happy list/view, 401 (no token), cross-customer denial (mandatory per unit constraint), and a list-scoping test seeding proposals for two customers.

## Dependencies

### Requires
- Unit 001-proposal-domain (repository `getList` with customer_id/status filters and index)

### Enables
- 006-enable-endpoint-delegation (reuses `OwnershipValidator` and the `/mine` route family)
- Unit 007-proposal-frontend-hyva (account section consumes the same services)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `/mine/:id` with a non-existent proposal ID | 404, byte-for-byte the same error shape as the foreign-owner case |
| Customer has zero proposals | 200 with an empty list and total_count 0, not an error |
| Proposal owned by the caller but `revoked`/`expired` | Still visible in list and detail with its status — visibility is ownership-based, not status-based |
| Admin token used against `/mine` routes | No customer context → 401/403 per Magento `self` semantics; never returns another plane's data |
| SearchCriteria on `/mine` attempting `customer_id eq <other>` | Forced owner filter wins; response still contains only the caller's proposals |

## Out of Scope

- Enable/activation endpoint (story 006)
- Sales-plane routes and granular ACL children (story 004)
- Guest access (explicitly excluded by FR-5)
- Frontend rendering of the list/detail (unit 007)
- Rate limiting (unit 006)
