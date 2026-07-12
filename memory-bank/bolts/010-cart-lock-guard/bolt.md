---
id: 010-cart-lock-guard
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: in-progress
stories:
  - 001-cart-lock-guard-service
  - 002-cart-item-and-coupon-seams
  - 003-blocked-attempt-events-audit
created: 2026-07-11T20:45:00Z
started: 2026-07-12T23:00:00Z
completed: null
current_stage: domain-model
stages_completed: []

requires_bolts:
  - 003-proposal-domain
enables_bolts:
  - 011-cart-lock-guard
requires_units: []
blocks: true

complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 2
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 001-cart-lock-guard-service
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 2
    parallel: true
    stories:
      - id: 002-cart-item-and-coupon-seams
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 003-blocked-attempt-events-audit
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 010-cart-lock-guard

## Overview

The guard core: the single lock-decision service, its first two enforcement seams
(cart items/qty, coupons), and blocked-attempt observability.

## Objective

`CartLockGuard::assertMutable()` is the only lock decision point (request-cached,
≤1 query); item/qty/coupon mutations on a locked quote throw
`ProposalLockedException`; every block is audited and dispatches
`salesproposal_modification_blocked` exactly once.

## Stories Included

- **001-cart-lock-guard-service**: Guard service + exception + request cache (Must)
- **002-cart-item-and-coupon-seams**: CartItemRepository + CouponManagement plugins (Must)
- **003-blocked-attempt-events-audit**: Block event + audit integration (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Service/CartLockGuard, Plugin/
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 003-proposal-domain (getByQuoteId from bolt 002; event/audit infra from bolt 003)

### Enables
- 011-cart-lock-guard (remaining seams reuse the service)

## Success Criteria

- [ ] Item seam integration test: locked throws / normal passes — including the
  price-integrity case (qty update must not silently wipe custom_price)
- [ ] Coupon set/remove blocked on locked quote
- [ ] `ProposalLockedException` satisfies plugged methods' declared `@throws`

## Notes

Plugins stateless, ≤3 lines, delegate-only (project architecture rule).
