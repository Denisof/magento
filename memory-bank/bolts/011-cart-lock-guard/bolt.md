---
id: 011-cart-lock-guard
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: planned
stories:
  - 004-address-and-shipping-seams
  - 005-login-merge-guard
  - 006-admin-order-create-seam
created: 2026-07-11T20:45:00Z
started: null
completed: null
current_stage: null
stages_completed: []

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

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Plugin/, Observer/LoadCustomerQuote
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 010-cart-lock-guard (guard service + observability)

### Enables
- 014-proposal-frontend-hyva (locked-cart UX surfaces these guard errors)

## Success Criteria

- [ ] Per-seam integration tests: locked throws / normal passes
- [ ] Login-merge test: guest cart + locked customer quote → no merge, audited block
- [ ] Checkout completes on a locked quote (payment path never intercepted)

## Notes

GraphQL and Multishipping bypasses documented out of scope with extension paths in
ARCHITECTURE.md. Unit 004 complete after this bolt.
