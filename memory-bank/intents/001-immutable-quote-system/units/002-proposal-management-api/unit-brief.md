---
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
unit_type: api
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-13T15:03:02Z'
---

# Unit Brief: Proposal Management API

> **Revision 2 (CP2 approved 2026-07-13).** Story 007 (bolt 020) adds
> `POST /V1/sales-proposals/mine/:id/disable` (FR-17) and makes `accept_terms`
> status-conditional on the enable route: required for `open → enabled` only, ignored
> on re-enable of an `accepted` proposal. New error code `proposal_not_enabled`;
> Backpressure typeId `proposal-disable`.

## Purpose

The complete two-plane REST surface and its management services: proposal creation,
draft-only item management, service-layer validation with machine-readable error
codes, sales-plane routes with granular ACL, customer `/mine` routes with ownership
validation, and the enable endpoint as a ≤3-line delegation to `MaterializerInterface`.

## Scope

### In Scope
- `ProposalManagementInterface` impl: create (FR-1), item add/update/remove in draft
  only (FR-2), open, revoke
- Service-layer validation: unknown customer/SKU, qty ≤ 0, price < 0, expiry in past,
  negative fee, non-simple product type — 400 with `error_code`
- `webapi.xml` + `acl.xml` (both in Api module, MSI precedent): umbrella
  `Vendor_SalesProposal::proposal` with `::create`, `::manage_items`, `::revoke`,
  `::view_all` children; full route list per FR-12
- Customer plane: `/mine` list (customer_id-filtered), `/mine/:id` view, ownership
  asserted in service layer (never webapi-only)
- `POST /mine/:id/enable`: ownership check + `MaterializerInterface::materialize()`
  delegation (≤3 lines, project standard)

### Out of Scope
- Materializer implementation (unit 003); rate limiting (unit 006); frontend (007)
- Repository/state machine internals (unit 001)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-1 | Create proposal (sales plane) | Must |
| FR-2 | Draft-only item management, simple SKUs | Must |
| FR-5 | Customer listing/viewing, ownership validated | Must |
| FR-12 | Full REST surface, 2 auth planes, granular ACL (DELETE revoke: Should) | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| ProposalManagement | Application service | create/addItems/open/revoke/enable |
| OwnershipValidator | Customer-plane access decision | proposalId + customerId → assert |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| create | New draft proposal | customer, store, name, fees, expiry | Proposal (draft) |
| addItems / removeItem | Draft-only item mutation | proposalId, items | Proposal |
| open | draft → open (via StateMachine) | proposalId | Proposal |
| enable | Ownership + materializer delegation | proposalId, customerId | Proposal (activated) |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 6 |
| Must Have | 6 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-create-proposal-service | ProposalManagement::create + open/revoke | module | Must | Planned |
| 002-draft-item-management | Item add/update/remove, draft-only | module | Must | Planned |
| 003-service-validation-errors | Validation matrix + error_code responses | module | Must | Planned |
| 004-sales-plane-rest-routes | webapi.xml + acl.xml sales plane | api | Must | Planned |
| 005-customer-mine-endpoints | /mine list/view + ownership validation | api | Must | Planned |
| 006-enable-endpoint-delegation | POST /mine/:id/enable → materializer | api | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-proposal-domain | Repository, state machine, contracts, ACL root |
| 003-checkout-materialization | Enable bolt only — concrete materializer (cross-unit bolt gate; compiles against `MaterializerInterface` from Api module) |

### Depended By
| Unit | Reason |
|------|--------|
| 006-api-rate-limiting | Extractor matches these service methods |
| 007-proposal-frontend-hyva | Frontend delegates to same services |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Magento Webapi | Routing, auth planes | Low |

---

## Technical Context

### Suggested Technology
Service contracts in `SalesProposalApi\Api`; `self` resource for customer plane;
`error_code` via `LocalizedException` subclasses carrying code payload.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| Sales plane | API | REST, admin/OAuth token |
| Customer plane | API | REST, customer token (`self`) |

### Data Storage
None owned — persists via unit 001 repository.

---

## Constraints

- Input validation at service layer, not only webapi (project standard)
- Customer must never access another customer's data — API test mandatory
- `webapi.xml`/`acl.xml` live in Api module; controllers/plugins never inline
  cross-cutting checks (≤3-line delegation)

---

## Success Criteria

### Functional
- [ ] Per endpoint API tests: happy path, 401, 403 (ACL + cross-customer), 400 matrix
- [ ] Item mutation fails outside draft with `error_code` (409/400)
- [ ] Enable delegates and returns activated proposal; cross-customer enable denied

### Non-Functional
- [ ] `/mine` listing index-backed, no N+1 across page

### Quality
- [ ] ≥80% unit coverage on services; PHPUnit green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 004-proposal-management-api | ddd | 001, 002, 003 | Management services + validation |
| 005-proposal-management-api | simple | 004, 005 | REST surface, both planes |
| 009-proposal-management-api | simple | 006 | Enable endpoint (gated on unit 003) |

---

## Notes

Enable-endpoint circularity resolved per specialist review: route stays here for
single-module webapi/ACL consolidation; only bolt 009 is gated on unit 003.
