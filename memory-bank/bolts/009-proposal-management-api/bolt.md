---
id: 009-proposal-management-api
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: planned
stories:
  - 006-enable-endpoint-delegation
created: 2026-07-11T20:45:00Z
started: null
completed: null
current_stage: null
stages_completed: []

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

- [ ] **1. Plan**: Pending → implementation-plan.md
- [ ] **2. Implement**: Pending → enable service method + webapi route
- [ ] **3. Test**: Pending → Test/Api enable coverage

## Dependencies

### Requires
- 005-proposal-management-api (route surface + ownership validator)
- 008-checkout-materialization (concrete materializer — the cross-unit gate that
  resolved the enable-endpoint circularity)

### Enables
- 014-proposal-frontend-hyva (frontend enable controller delegates to same service)

## Success Criteria

- [ ] Enable returns activated proposal; cart is active and locked
- [ ] Cross-customer enable → 403/404, no data leak
- [ ] Expired/revoked/draft proposal enable → 400/409 with error_code

## Notes

Deliberately a one-story bolt (specialist recommendation): small by design, it is
the only piece of unit 002 gated on unit 003.
