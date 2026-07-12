---
id: 005-proposal-management-api
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 004-sales-plane-rest-routes
  - 005-customer-mine-endpoints
created: '2026-07-11T20:45:00Z'
started: '2026-07-12T11:45:00Z'
completed: '2026-07-12T16:21:48Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-12T11:50:00Z'
    artifact: implementation-plan.md
  - name: implement
    completed: '2026-07-12T13:30:00Z'
    artifact: webapi.xml (10 routes), acl.xml (4 children), ProposalQuery, OwnershipValidator, EffectiveStatusProjector (269 unit tests)
requires_bolts:
  - 004-proposal-management-api
enables_bolts:
  - 009-proposal-management-api
  - 012-api-rate-limiting
  - 013-proposal-frontend-hyva
requires_units: []
blocks: true
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 1
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: true
    stories:
      - id: 004-sales-plane-rest-routes
        story_type: api
        agent: magento-api-developer
        domain_context: null
      - id: 005-customer-mine-endpoints
        story_type: api
        agent: magento-api-developer
        domain_context: null
---

# Bolt: 005-proposal-management-api

## Overview

The REST surface for both auth planes: sales-plane routes with granular ACL and
customer `/mine` routes with ownership validation.

## Objective

All FR-12 routes live (webapi.xml + acl.xml in the Api module), with per-endpoint
API tests: happy path, 401, 403 (ACL + cross-customer), 400 validation matrix.

## Stories Included

- **004-sales-plane-rest-routes**: Sales plane webapi.xml + acl.xml (Must; DELETE
  revoke route: Should)
- **005-customer-mine-endpoints**: /mine list/view + ownership validation (Must)

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan**: Pending → implementation-plan.md
- [ ] **2. Implement**: Pending → SalesProposalApi/etc/webapi.xml, acl.xml
- [ ] **3. Test**: Pending → Test/Api per endpoint

## Dependencies

### Requires
- 004-proposal-management-api (services behind the routes)

### Enables
- 009-proposal-management-api (enable route joins this surface)
- 012-api-rate-limiting (extractor matches these routes)
- 013-proposal-frontend-hyva (frontend reads /mine data)

## Success Criteria

- [ ] Cross-customer access denied without data leak (403/404) — API-tested
- [ ] Granular ACL: umbrella + ::create/::manage_items/::revoke/::view_all children
- [ ] Errors carry HTTP-correct status + machine-readable error_code

## Notes

`webapi.xml`/`acl.xml` in the Api module per MSI precedent (CP1 decision).
