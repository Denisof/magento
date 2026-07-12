---
id: 006-pricing-extensions
unit: 005-pricing-extensions
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 001-custom-fee-totals-collector
  - 002-fee-tax-integration
  - 003-salesrule-exclusion
created: '2026-07-11T20:45:00Z'
started: '2026-07-12T15:15:00Z'
completed: '2026-07-12T20:28:37Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T15:50:00Z'
    artifact: ddd-01-domain-model.md (+ ADR-012, which corrected FR-6/FR-7/FR-9)
  - name: technical-design
    completed: '2026-07-12T16:00:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-12T18:40:00Z'
    artifact: adr-012 (offer vs transaction), adr-013 (linkage integrity) — both authored here; no further ADR needed
  - name: implement
    completed: '2026-07-12T19:15:00Z'
    artifact: sales.xml, Model/Total/Quote/ProposalFee, Plugin/SalesRule/ExcludeMaterializedQuotes (310 unit tests)
requires_bolts:
  - 002-proposal-domain
enables_bolts:
  - 007-checkout-materialization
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
      - id: 001-custom-fee-totals-collector
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
      - id: 003-salesrule-exclusion
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
  - group: 2
    parallel: false
    stories:
      - id: 002-fee-tax-integration
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
---

# Bolt: 006-pricing-extensions

## Overview

Both quote-totals extension points: the pre-tax fee collector with WEEE-style
associated taxables, and the SalesRule exclusion for materialized quotes.

## Objective

Taxable fees appear correctly on quote AND order totals per the fee's tax class;
automatic cart rules never discount a materialized quote while regular carts stay
unaffected.

## Stories Included

- **001-custom-fee-totals-collector**: Pre-tax fee collector + order persistence (Must)
- **002-fee-tax-integration**: Associated taxables (WEEE-style) (Must)
- **003-salesrule-exclusion**: Exclude materialized quotes from cart rules (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Model/Total/, Plugin/SalesRule, etc/sales.xml
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 002-proposal-domain (fee data on aggregate, getByQuoteId)

### Enables
- 007-checkout-materialization (fee-inclusive base_grand_total verification needs
  the collector in the totals pipeline)

## Success Criteria

- [ ] Integration: taxable fee → quote and order show fee + correct tax
- [ ] Integration: active site-wide rule → materialized quote total = proposal total,
  regular cart discounted
- [ ] Collector idempotent across repeated collectTotals()

## Notes

Deliberately sequenced BEFORE materialization bolts (specialist-confirmed ordering).
