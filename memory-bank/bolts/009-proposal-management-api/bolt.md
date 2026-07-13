---
id: 009-proposal-management-api
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 006-enable-endpoint-delegation
created: 2026-07-11T20:45:00Z
started: 2026-07-13T09:45:00Z
completed: 2026-07-13T10:45:00Z
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T09:55:00Z'
    artifact: implementation-plan.md
  - name: implement
    completed: '2026-07-13T10:15:00Z'
    artifact: webapi.xml enable route + ProposalManagement::enable (ownership, terms gate, delegation) + ErrorCode::TERMS_NOT_ACCEPTED + backpressure registration (proposal-enable)
  - name: test
    completed: '2026-07-13T10:45:00Z'
    artifact: ddd-03-test-report.md (EnableEndpointTest 7/7 over real HTTP; unit enable coverage; PSR-12 clean)

requires_bolts:
  - 005-proposal-management-api
  - 008-checkout-materialization
enables_bolts:
  - 014-proposal-frontend-hyva
requires_units:
  - 003-checkout-materialization
blocks: true

complexity:
  avg_complexity: 1
  avg_uncertainty: 1
  max_dependencies: 2
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 006-enable-endpoint-delegation
        story_type: api
        agent: magento-api-developer
        domain_context: null
---

# Bolt: 009-proposal-management-api

## Overview

The enable endpoint: `POST /V1/sales-proposals/mine/:id/enable` — ownership check
plus ≤3-line delegation to the now-concrete `MaterializerInterface`.

## Objective

Customer-plane activation works end-to-end over REST with full API test coverage
(happy path, cross-customer denial, ineligible-status errors).

## Stories Included

- **006-enable-endpoint-delegation**: Enable route → materializer (Must)

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [x] **1. Plan**: Complete → implementation-plan.md
- [x] **2. Implement**: Complete → enable service method + webapi route + rate-limit registration
- [x] **3. Test**: Complete → Test/Api/EnableEndpointTest (+ ddd-03-test-report.md)

## Dependencies

### Requires
- 005-proposal-management-api (route surface + ownership validator)
- 008-checkout-materialization (concrete materializer — the cross-unit gate that
  resolved the enable-endpoint circularity)

### Enables
- 014-proposal-frontend-hyva (frontend enable controller delegates to same service)

## Success Criteria

- [x] Enable returns activated proposal; cart is active and locked
- [x] Cross-customer enable → 403/404, no data leak (404, byte-identical to a genuine miss)
- [x] Expired/revoked/draft proposal enable → 400/409 with error_code

## Notes

Deliberately a one-story bolt (specialist recommendation): small by design, it is
the only piece of unit 002 gated on unit 003.
