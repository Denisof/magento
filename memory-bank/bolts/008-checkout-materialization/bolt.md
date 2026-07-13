---
id: 008-checkout-materialization
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 004-idempotent-re-enable
  - 005-order-placed-observer
created: 2026-07-11T20:45:00Z
started: 2026-07-13T08:00:00Z
completed: 2026-07-13T09:40:00Z
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-13T08:10:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-13T08:20:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-13T08:20:00Z'
    artifact: no new ADR — ADR-008/-009/-013 already decide this bolt; decisions restated in ddd-01
  - name: implement
    completed: '2026-07-13T09:10:00Z'
    artifact: materializer re-enable branch + CartSwitcher + assertCanRematerialize + Observer/OrderPlacedObserver + events.xml (+ fix: persist verified totals)
  - name: test
    completed: '2026-07-13T09:40:00Z'
    artifact: ddd-03-test-report.md (461 unit / 15+6 integration green in the touched suites)

requires_bolts:
  - 007-checkout-materialization
enables_bolts:
  - 009-proposal-management-api
requires_units: []
blocks: true

complexity:
  avg_complexity: 2
  avg_uncertainty: 2
  max_dependencies: 2
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: true
    stories:
      - id: 004-idempotent-re-enable
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
      - id: 005-order-placed-observer
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
---

# Bolt: 008-checkout-materialization

## Overview

Lifecycle completion: idempotent re-enable (cart switching, no duplicate quotes) and
the order-placed observer that closes the proposal (`activated → ordered`).

## Objective

Double-enable is safe and deterministic; placing an order from a materialized quote
records `order_id`, transitions to `ordered`, dispatches `salesproposal_ordered`,
and releases the lock naturally.

## Stories Included

- **004-idempotent-re-enable**: Re-enable switches existing cart (Must)
- **005-order-placed-observer**: activated → ordered + order_id (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [x] **1. Domain Model**: Complete → ddd-01-domain-model.md
- [x] **2. Technical Design**: Complete → ddd-02-technical-design.md
- [x] **3. ADR Analysis** (optional): Complete → no new ADR; ADR-008/-009/-013 already decide this bolt
- [x] **4. Implement**: Complete → re-enable branch + CartSwitcher + Observer/OrderPlacedObserver
- [x] **5. Test**: Complete → ddd-03-test-report.md

## Dependencies

### Requires
- 007-checkout-materialization (materializer core)

### Enables
- 009-proposal-management-api (enable endpoint now fully backed; frontend enable
  flow follows transitively)

## Success Criteria

- [x] Double-enable creates no second quote; deterministic active-cart switch
- [x] Integration: order placed from materialized quote → totals match proposal,
  status `ordered`, `order_id` set, event dispatched

## Notes

Unit 003 complete after this bolt; `MaterializerInterface` contract fully honored.
