---
id: 011-cart-lock-guard
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 004-address-and-shipping-seams
  - 005-login-merge-guard
  - 006-admin-order-create-seam
created: 2026-07-11T20:45:00Z
started: 2026-07-13T10:00:00Z
completed: 2026-07-13T12:35:00Z
current_stage: null
stages_completed:
  - domain-model
  - technical-design
  - implement
  - test

requires_bolts:
  - 010-cart-lock-guard
enables_bolts:
  - 014-proposal-frontend-hyva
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
      - id: 004-address-and-shipping-seams
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 005-login-merge-guard
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 006-admin-order-create-seam
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 011-cart-lock-guard

## Overview

The remaining enforcement seams: billing/shipping assignment, the login-time
guest-cart merge bypass, and the admin Create-New-Order path.

## Objective

All six FR-7 seams covered; a guest cart never merges into a locked quote at login;
admins cannot mutate a customer's locked active quote; payment operations remain
untouched.

## Stories Included

- **004-address-and-shipping-seams**: Billing/ShippingInformation plugins (Must)
- **005-login-merge-guard**: Quote::merge + load_customer_quote_before (Must)
- **006-admin-order-create-seam**: AdminOrder\Create locked-quote block (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [x] **1. Domain Model**: Complete → ddd-01-domain-model.md
- [x] **2. Technical Design**: Complete → ddd-02-technical-design.md
- [x] **3. ADR Analysis** (optional): Skipped — the bolt derives wholly from ADR-012/ADR-015; no new decision rose to ADR weight
- [x] **4. Implement**: Complete → Plugin/Quote/GuardCartMerge, Plugin/AdminOrder/GuardCustomerCart, Observer/SkipMergeIntoLockedQuote, etc/frontend/events.xml
- [x] **5. Test**: Complete → ddd-03-test-report.md

## Dependencies

### Requires
- 010-cart-lock-guard (guard service + observability)

### Enables
- 014-proposal-frontend-hyva (locked-cart UX surfaces these guard errors)

## Success Criteria

- [x] Per-seam integration tests: locked throws / normal passes
- [x] Login-merge test: guest cart + locked customer quote → no merge, audited block
- [x] Checkout completes on a locked quote (payment path never intercepted)

## Notes

GraphQL and Multishipping bypasses documented out of scope with extension paths in
ARCHITECTURE.md. Unit 004 complete after this bolt.
