---
id: 007-checkout-materialization
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 001-materializer-quote-build
  - 002-activation-preflight-checks
  - 003-total-verification-rollback
created: 2026-07-11T20:45:00Z
started: 2026-07-12T23:00:00Z
completed: 2026-07-13T07:50:00Z
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T23:40:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-12T23:55:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-13T00:10:00Z'
    artifact: ADR-007 amendment (bounded dispatch-before-outer-commit) recorded at the design gate; no new ADR needed
  - name: implement
    completed: '2026-07-13T01:30:00Z'
    artifact: Model/Materializer/{ProposalMaterializer,ActivationPreflight,QuoteBuilder,TotalVerifier} + di.xml preference + ErrorCode additions
  - name: test
    completed: '2026-07-13T07:50:00Z'
    artifact: ddd-03-test-report.md (424 unit / 133 integration green; verification list fully mapped)

requires_bolts:
  - 003-proposal-domain
  - 006-pricing-extensions
enables_bolts:
  - 008-checkout-materialization
requires_units: []
blocks: true

complexity:
  avg_complexity: 3
  avg_uncertainty: 2
  max_dependencies: 2
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: true
    stories:
      - id: 001-materializer-quote-build
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
      - id: 002-activation-preflight-checks
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
  - group: 2
    parallel: false
    stories:
      - id: 003-total-verification-rollback
        story_type: orders
        agent: magento-module-developer
        domain_context: magento-order-analyst
---

# Bolt: 007-checkout-materialization

## Overview

The materialization core: proposal → native quote with converted custom prices,
gated by pre-flight checks and verified atomically post-collect.

## Objective

`ProposalMaterializer::materialize()` builds a verified locked cart or leaves zero
trace: currency/salability gates refuse cleanly, and any total mismatch rolls the
whole operation back with no status change.

## Stories Included

- **001-materializer-quote-build**: Quote build with converted custom prices (Must)
- **002-activation-preflight-checks**: Currency + salability gates (Must)
- **003-total-verification-rollback**: base_grand_total check + atomic rollback (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [x] **1. Domain Model**: Complete → ddd-01-domain-model.md
- [x] **2. Technical Design**: Complete → ddd-02-technical-design.md
- [x] **3. ADR Analysis** (optional): Complete → ADR-007 amendment recorded at the design gate
- [x] **4. Implement**: Complete → Model/Materializer/* (coordinator + three collaborators)
- [x] **5. Test**: Complete → ddd-03-test-report.md

## Dependencies

### Requires
- 003-proposal-domain (StateMachine open→activated, linkage)
- 006-pricing-extensions (fee collector in totals pipeline for verification)

### Enables
- 008-checkout-materialization (idempotency + order conversion build on this)

## Success Criteria

- [x] Integration test with differing display currency: `quote_item.base_price` =
  negotiated base price; `base_grand_total` = proposal total after collectTotals()
- [x] Out-of-stock SKU blocks activation (audited + event, never silent qty change)
- [x] Mismatch → full rollback, no half-materialized quote

## Notes

Highest-complexity bolt of the intent; the FR-6 currency conversion behavior was
expert-verified at CP1 (custom_price is display-currency).
