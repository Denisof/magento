---
id: 007-disable-endpoint-and-terms-gating
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
story_type: api
status: complete
priority: must
created: '2026-07-13T15:03:02Z'
assigned_bolt: 020-proposal-management-api
implemented: true
depends_on:
  - 006-enable-endpoint-delegation
---

# Story: 007-disable-endpoint-and-terms-gating

> **Revision 2.** The customer plane gains the disable route (FR-17) and the enable
> route's terms contract becomes status-conditional (FR-6): `accept_terms` is a
> first-acceptance fact, not a switching toll.

## User Story

**As a** registered customer using the API (or the storefront that delegates to it)
**I want** a disable endpoint and an enable endpoint that only demands terms acceptance the first time
**So that** I can leave and re-enter my negotiated cart without re-signing what I already signed

## Acceptance Criteria

- [ ] **Given** `POST /V1/sales-proposals/mine/:id/disable` (customer token, `self` resource), **When** called on the caller's own `enabled` proposal, **Then** 200, the proposal reads `accepted`, and the response returns the updated proposal representation
- [ ] **Given** the disable route, **When** called on a proposal that is not `enabled`, **Then** 400 with `error_code: proposal_not_enabled`; **When** called on another customer's proposal, **Then** 403/404 with no data leak (existing `/mine` ownership semantics); **When** unauthenticated, **Then** 401
- [ ] **Given** `POST /mine/:id/enable` on an `open` proposal, **When** `accept_terms` is absent or false, **Then** 400 `terms_not_accepted` and the materializer is never invoked (unchanged)
- [ ] **Given** `POST /mine/:id/enable` on an `accepted` proposal, **When** called WITHOUT `accept_terms`, **Then** 200 — the proposal re-enables and `terms_accepted_at` in the response is the original acceptance moment
- [ ] **Given** the two routes, **When** rate limits are evaluated, **Then** disable participates in the module's Backpressure typeIds like every other module route (FR-13 extractor covers `ProposalManagementInterface::disable`)
- [ ] **Given** the API test suite, **When** it runs, **Then** the disable route is covered per project standard: happy path, 401, 403 cross-customer, 400 validation matrix, 429 with Retry-After

## Technical Notes

- `webapi.xml` + `acl.xml` (Api module, MSI precedent): disable under the `self` customer plane, mirroring the enable route's shape; ≤3-line controller/service delegation to `ProposalManagementInterface::disable` (unit 003 story 007)
- Enable route signature: keep `accept_terms` in the contract (webapi cannot vary body by state); the service applies the status-conditional gate (unit 003 story 006)
- `ErrorCode::PROPOSAL_NOT_ENABLED` added to the machine-readable vocabulary; API_DOCUMENTATION.md updated for both routes and the renamed status values in responses
- `RequestTypeExtractor` (unit 006) gains the `proposal-disable` typeId — coordinate the one-line addition here since unit 006 is complete (cross-unit ≤3-line change, noted for the bolt). **Both wiring points required** (expert finding 9): the extractor match table AND the `LimitConfigManager`/di.xml composite entry for `proposal-disable` — missing either leaves the route unlimited; the 429 API test is the proof
- API_DOCUMENTATION.md must state explicitly that `accept_terms` is ignored (200, no error) on an `accepted` proposal — clients might otherwise expect a rejection (expert finding 11)
- Cross-referenced FRs: FR-12, FR-17, FR-6, FR-13

## Dependencies

### Requires
- 006-enable-endpoint-delegation (route being amended); unit 003 stories 006/007 (services)

### Enables
- unit 007 story 007 (storefront controllers delegate to the same services)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Disable with a syntactically invalid id | 400 validation error, standard envelope |
| Enable with `accept_terms: true` on an `accepted` proposal | 200; flag ignored; `terms_accepted_at` unchanged (asserted) |
| Disable racing a second disable | One 200, one 400 `proposal_not_enabled` |
| Disable on `ordered` proposal | 400 `proposal_not_enabled` — an ordered proposal's lifecycle is finished |
