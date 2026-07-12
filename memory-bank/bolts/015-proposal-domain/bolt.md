---
id: 015-proposal-domain
unit: 001-proposal-domain
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 010-linkage-integrity
created: '2026-07-12T17:15:00Z'
started: '2026-07-12T17:15:00Z'
completed: '2026-07-12T19:25:05Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T17:00:00Z'
    artifact: ../006-pricing-extensions/adr-013-linkage-integrity.md
  - name: technical-design
    completed: '2026-07-12T17:00:00Z'
    artifact: ../006-pricing-extensions/adr-013-linkage-integrity.md
  - name: adr-analysis
    completed: '2026-07-12T17:00:00Z'
    artifact: adr-013-linkage-integrity.md (authored in bolt 006, where the defects were found)
requires_bolts:
  - 002-proposal-domain
enables_bolts:
  - 008-checkout-materialization
  - 010-cart-lock-guard
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 2
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 010-linkage-integrity
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 015-proposal-domain

## Overview

A replan bolt (appended after unit 001 was complete). Bolt 006's design surfaced three defects in the
aggregate's linkage that unit 001 owns, so the work is executed here rather than smuggled into a
pricing bolt whose stories do not cover it.

## Objective

The proposal's links to the quote and the order are complete, indexed, and unbreakable by deletion:
an `order_id` index, a request-cached `getByOrderId()`, a conditional delete that refuses an ordered
proposal and cascades the cart otherwise, and an order that can name the offer it came from — with no
column on any core table and no foreign key into one.

## Stories Included

- **010-linkage-integrity**: index, reverse lookup, delete rules + quote cascade, order extension
  attributes (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

Stages 1–3 were performed inside bolt 006, where the defects were found; their artifact is
**ADR-013**, which is the domain model, the technical design and the decision record in one. Executing
them again here would be ceremony, not work.

## Stages

- ✅ **1. Domain Model**: ADR-013 (linkage semantics, lifetimes, the invariant)
- ✅ **2. Technical Design**: ADR-013 (index, identity map, cascade, extension attributes)
- ✅ **3. ADR Analysis**: ADR-013
- ⏳ **4. Implement**: schema + repository + plugin
- [ ] **5. Test**: unit + integration (the delete guard is a security rule and is proven against a real DB)

## Dependencies

### Requires
- 002-proposal-domain (the repository and identity map this extends)

### Enables
- 008-checkout-materialization (the observer sets `order_id`, then consumes `getByOrderId`)
- 010-cart-lock-guard (the guard whose lock decision the cascade protects)

## Success Criteria

- [ ] `SALES_PROPOSAL_ORDER_ID` index live; **still no FK into any core table**
- [ ] Deleting an ordered proposal is refused; deleting an unordered one takes its cart with it
- [ ] An order names its proposal via extension attributes; 50 orders cost ONE proposal query
- [ ] No column added to `sales_order` or any other core table

## Notes

Why this is a separate bolt and not an amendment to bolt 002: bolt 002 is complete and its story's
acceptance criteria were met by what it shipped. Quietly growing a completed story's criteria would
make "complete" mean nothing. The defects are new work, so they get a new story and a new bolt — which
is what `bolt-replan` is for.
