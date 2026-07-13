---
id: 014-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 003-enable-controller
  - 004-locked-cart-ux
created: 2026-07-11T20:45:00Z
started: 2026-07-13T10:50:00Z
completed: 2026-07-13T13:45:00Z
current_stage: null
stages_completed: [plan, implement, test]

requires_bolts:
  - 013-proposal-frontend-hyva
  - 009-proposal-management-api
  - 011-cart-lock-guard
enables_bolts: []
requires_units:
  - 003-checkout-materialization
  - 004-cart-lock-guard
blocks: true

complexity:
  avg_complexity: 2
  avg_uncertainty: 2
  max_dependencies: 2
  testing_scope: 3

stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 003-enable-controller
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
  - group: 2
    parallel: false
    stories:
      - id: 004-locked-cart-ux
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 014-proposal-frontend-hyva

## Overview

The interactive frontend: CSRF-protected enable flow and the locked-cart experience
(disabled controls, lock banner, minicart badge).

## Objective

Customer can activate a proposal from the storefront and is guided — not surprised —
by the locked cart: controls disabled, banner links back to the proposal, guard
errors surface as actionable messages.

## Stories Included

- **003-enable-controller**: CSRF POST enable + redirect (Should)
- **004-locked-cart-ux**: Disabled controls, banner, minicart badge (Should)

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [x] **1. Plan**: Complete → implementation-plan.md
- [x] **2. Implement**: Complete → Controller/, Model/CartLockStatus, ViewModel/IsCartLocked,
  CustomerData/, sections.xml, layouts, templates
- [x] **3. Test**: Complete → test-report.md (49 unit / 14 integration, phpcs clean; the enable
  outcome and terms gate run against the real bolt-009 service, not a double; the rendered
  click-path is the only item left on the manual checklist)

## Dependencies

### Requires
- 013-proposal-frontend-hyva (skeleton + account section)
- 009-proposal-management-api (shared enable service)
- 011-cart-lock-guard (guard errors to surface)

### Enables
- None (final bolt of the intent)

## Success Criteria

- [x] Enable flow activates cart and redirects to cart/checkout (form_key +
  CsrfAwareActionInterface) — proven through real dispatch against the real, materializer-backed
  bolt-009 service: the proposal really transitions to `activated` with a real
  `materialized_quote_id` (see test-report.md deviation 1)
- [x] Locked cart renders disabled qty/remove + explanatory banner + minicart badge
  (customer-section data invalidated on enable)
- [ ] Checkout completes (Hyvä Checkout or Luma fallback) — the domain behavior is proven in
  PHPUnit (this bolt's real `enable()` + cart-lock-guard bolt 011's
  `LockedCheckoutCompletionTest`, which places a real order on a locked/materialized quote with
  the negotiated price intact); the rendered browser click-path remains manual E2E
  (test-report.md manual checklist)

## Notes

Presentational only — server-side enforcement already complete by this point.
Completes the intent.
