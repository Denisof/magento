---
id: 004-proposal-management-api
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 001-create-proposal-service
  - 002-draft-item-management
  - 003-service-validation-errors
created: '2026-07-11T20:45:00Z'
started: '2026-07-12T09:15:00Z'
completed: '2026-07-12T10:26:09Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T09:20:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-12T09:30:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-12T09:35:00Z'
    artifact: adr-010-the-actor-is-not-a-parameter.md, adr-011-error-codes-in-the-domain-http-status-at-the-edge.md
  - name: implement
    completed: '2026-07-12T10:15:00Z'
    artifact: ProposalManagement, ActorResolver, 2 validators, ErrorCode, request contracts, webapi error plugin (215 unit tests)
  - name: test
    completed: '2026-07-12T11:30:00Z'
    artifact: ddd-03-test-report.md (249 unit + 88 integration; 6 review findings + 1 self-inflicted regression fixed)
requires_bolts:
  - 003-proposal-domain
enables_bolts:
  - 005-proposal-management-api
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
      - id: 001-create-proposal-service
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 002-draft-item-management
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 003-service-validation-errors
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 004-proposal-management-api

## Overview

Management services: proposal creation with currency snapshot, draft-only item
management, and the service-layer validation matrix with machine-readable error codes.

## Objective

`ProposalManagement` create/addItems/open/revoke work end-to-end at the PHP service
level with all validation edges (unknown customer/SKU, qty ≤ 0, price < 0, past
expiry, negative fee, non-simple type) rejected with `error_code`.

## Stories Included

- **001-create-proposal-service**: create + open/revoke via StateMachine (Must)
- **002-draft-item-management**: Draft-only item mutations (Must)
- **003-service-validation-errors**: Validation matrix + error codes (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Service/ProposalManagement, Validator/
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 003-proposal-domain (state machine, repository, events)

### Enables
- 005-proposal-management-api (REST routes expose these services)

## Success Criteria

- [ ] Item mutation outside `draft` fails with `error_code` (legal + illegal paths
  unit-tested)
- [ ] Validation at service layer, not only webapi (security standard)
- [ ] `created_by_id`/`created_by_type` recorded; currency snapshot stored

## Notes

Simple products only (v1); registered customers only.
