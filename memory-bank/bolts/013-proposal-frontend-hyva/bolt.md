---
id: 013-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 001-hyva-module-skeleton
  - 002-my-proposals-account-section
created: 2026-07-11T20:45:00Z
started: 2026-07-12T23:00:00Z
completed: 2026-07-13T10:45:00Z
current_stage: null
stages_completed: [plan, implement, test]

requires_bolts:
  - 005-proposal-management-api
enables_bolts:
  - 014-proposal-frontend-hyva
requires_units:
  - 002-proposal-management-api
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
      - id: 001-hyva-module-skeleton
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
  - group: 2
    parallel: false
    stories:
      - id: 002-my-proposals-account-section
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 013-proposal-frontend-hyva

## Overview

Frontend foundation: `Vendor_SalesProposalHyva` skeleton with Hyvä Tailwind
registration, and the "My Proposals" customer account section.

## Objective

Customer sees a "My Proposals" account section with a status-badged list and a
detail view with locked indicators — ViewModels only, escaped output, CSP-compliant.

## Stories Included

- **001-hyva-module-skeleton**: Skeleton + Tailwind registration (Should)
- **002-my-proposals-account-section**: List + detail + nav + ViewModels (Should)

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [x] **1. Plan**: Complete → implementation-plan.md
- [x] **2. Implement**: Complete → app/code/Vendor/SalesProposalHyva
- [x] **3. Test**: Complete → test-report.md (28 unit / 6 integration, phpcs clean)

## Dependencies

### Requires
- 005-proposal-management-api (proposal read services)

### Enables
- 014-proposal-frontend-hyva (enable flow + locked-cart UX)

## Success Criteria

- [x] Tailwind classes compile (tailwind-source.css + hyva_config_generate_before
  observer registered — mandatory for frontend-hyva stories)
- [x] Account section renders both proposal states; all output via $escaper

## Notes

FR-16 is Should priority (80/20 split) — the intent is submittable without this
unit; sequenced last with unit 006.
