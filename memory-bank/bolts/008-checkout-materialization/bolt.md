---
id: 008-checkout-materialization
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: planned
stories:
  - 004-idempotent-re-enable
  - 005-order-placed-observer
created: 2026-07-11T20:45:00Z
started: null
completed: null
current_stage: null
stages_completed: []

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

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → re-enable path + Observer/OrderPlaced
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 007-checkout-materialization (materializer core)

### Enables
- 009-proposal-management-api (enable endpoint now fully backed; frontend enable
  flow follows transitively)

## Success Criteria

- [ ] Double-enable creates no second quote; deterministic active-cart switch
- [ ] Integration: order placed from materialized quote → totals match proposal,
  status `ordered`, `order_id` set, event dispatched

## Notes

Unit 003 complete after this bolt; `MaterializerInterface` contract fully honored.
