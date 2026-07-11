---
id: 002-proposal-domain
unit: 001-proposal-domain
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 003-proposal-db-schema
  - 004-proposal-models-and-resources
  - 005-proposal-repository
created: '2026-07-11T20:45:00Z'
started: '2026-07-11T22:25:00Z'
completed: '2026-07-11T23:05:48Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-11T22:30:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-11T22:40:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-11T22:45:00Z'
    artifact: adr-005-request-scope-identity-map-no-app-cache.md, adr-006-getlist-does-not-hydrate-items.md
  - name: implement
    completed: '2026-07-12T00:05:00Z'
    artifact: app/code/Vendor/SalesProposal (schema, models, repository, 27 unit tests)
  - name: test
    completed: '2026-07-12T01:00:00Z'
    artifact: ddd-03-test-report.md (30 unit + 22 integration tests; 3 defects found and fixed)
requires_bolts:
  - 001-proposal-domain
enables_bolts:
  - 003-proposal-domain
  - 006-pricing-extensions
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 1
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 003-proposal-db-schema
        story_type: model
        agent: magento-model-developer
        domain_context: null
  - group: 2
    parallel: false
    stories:
      - id: 004-proposal-models-and-resources
        story_type: model
        agent: magento-model-developer
        domain_context: null
  - group: 3
    parallel: false
    stories:
      - id: 005-proposal-repository
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 002-proposal-domain

## Overview

Persistence core of the Sales Proposal aggregate: 2-table declarative schema, data
and resource models, and the full repository contract.

## Objective

`sales_proposal` + `sales_proposal_item` exist with all indexes; repository
implements get/getList(SearchCriteria)/save/delete/deleteById with a request-scope
identity map and the shared `getByQuoteId()` linkage lookup.

## Stories Included

- **003-proposal-db-schema**: Declarative schema, 2 tables + indexes (Must)
- **004-proposal-models-and-resources**: Entities, resource models, collections (Must)
- **005-proposal-repository**: Repository + identity map + getByQuoteId (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Model/, ResourceModel/, Api/Data impl
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 001-proposal-domain (skeletons + DI preferences)

### Enables
- 003-proposal-domain (state machine persists via repository)
- 006-pricing-extensions (fee data + linkage lookup)

## Success Criteria

- [ ] Integration tests: CRUD + getList with filters (customer_id, status),
  pagination, sorting
- [ ] Repeat `get()`/`getByQuoteId()` within one request issues no additional query
- [ ] Proposal load ≤ 2 queries (aggregate + items)
- [ ] No FKs into core tables

## Notes

The `getByQuoteId()` lookup added here is the single source of truth consumed by
units 003/004/005 (specialist-flagged shared dependency).
