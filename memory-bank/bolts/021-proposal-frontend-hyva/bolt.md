---
id: 021-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 007-status-labels-and-switch-ux
created: '2026-07-13T15:03:02Z'
started: '2026-07-13T20:55:00Z'
completed: '2026-07-13T21:07:15Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T20:58:00Z'
    artifact: none — one-story bolt executed from the story + bolt-019 design; no separate plan file
  - name: implement
    completed: '2026-07-13T21:15:00Z'
    artifact: Disable controller, ProposalView final gating + terms date, enable-form variants, banner resume buttons, sections.xml, Tailwind safelist + CSS rebuild
test_debt: TEST STAGE SKIPPED BY USER 2026-07-13 — live browser verification + Disable controller tests owed; see test-report.md
requires_bolts:
  - 020-proposal-management-api
  - 017-proposal-frontend-hyva
enables_bolts: []
requires_units:
  - 003-checkout-materialization
blocks: false
complexity:
  avg_complexity: 3
  avg_uncertainty: 2
  max_dependencies: 3
  testing_scope: 3
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 007-status-labels-and-switch-ux
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 021-proposal-frontend-hyva

## Overview

Revision 2, storefront face — the bolt that visibly answers the user-reported defects: `enabled`
renders as a unique "In your cart" badge while other accepted proposals read "Accepted"; the
already-accepted proposal's form drops the T&C checkbox for "Terms accepted on {date}" + "Switch to
this proposal"; and the locked-cart banner and enabled proposal's detail page gain "Resume normal
shopping" (disable controller, form_key/CSRF, ≤3-line delegation).

## Objective

The customer can always tell which single proposal is in their cart, switch to another without
re-signing terms, and leave the locked cart entirely — with sections data refreshing, actionable
error surfacing, escaped output, CSP compliance, and the Hyvä Tailwind CSS rebuilt. Live-verify in
the browser against a real materialized proposal (bolt-017 lesson: unit tests alone did not catch
rendering defects).

## Stories Included

- [ ] **007-status-labels-and-switch-ux**: StatusPresenter/ProposalView revisions, Disable
  controller, form variants, banner button, sections invalidation - Priority: Must

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan** (`implementation-plan.md`)
- [ ] **2. Implement**: view-models, controller, templates, sections.xml, Tailwind rebuild — with
  tests in the same commits
- [ ] **3. Test** (`test-report.md`): unit tests + live browser verification of list badges, both form
  variants, disable round-trip from cart page and detail page, minicart refresh

## Success Criteria

- Exactly one "In your cart" badge per customer, ever; accepted proposals show "Accepted"
- Re-enable form: no checkbox, acceptance date shown, switch works without `accept_terms`
- "Resume normal shopping" restores the prior cart and refreshes minicart/lock state
- Live-verified against a real locked quote; PHPUnit + PHPCS green
