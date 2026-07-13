---
id: 016-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 005-locked-cart-ux-defects
created: '2026-07-13T00:00:00Z'
started: '2026-07-13T15:10:00Z'
completed: '2026-07-13T12:49:31Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T15:30:00Z'
    artifact: implementation-plan.md
  - name: implement
    completed: '2026-07-13T16:00:00Z'
    artifact: implementation-walkthrough.md
requires_bolts:
  - 013-proposal-frontend-hyva
  - 014-proposal-frontend-hyva
enables_bolts: []
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 2
  max_dependencies: 1
  testing_scope: 3
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 005-locked-cart-ux-defects
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 016-proposal-frontend-hyva

## Overview

A replan bolt (appended after unit 007 was complete). Manual verification of the shipped
locked-cart UX (bolt 014) found three surfaces where the presentation does not match already-approved
acceptance criteria: the Hyvä cart page's control-disabling script targets Luma DOM ids and is a no-op,
the standalone checkout page has no lock coverage at all, and the proposal detail view permanently
hides the "Enable" control once a proposal activates — even though the backend's re-enable/switch-back
path (unit 003 story 004-idempotent-re-enable) is already built and tested. `CartLockGuard` and its
seams (unit 004) are not implicated except as a possible follow-up if the minicart edit/configure route
turns out to be genuinely unguarded.

## Objective

Every surface that can mutate a locked cart actually presents as locked in the real Hyvä theme (not a
Luma-shaped guess), the checkout page gets the same lock coverage as the cart page, and a customer can
navigate back to any of their own already-activated proposals to switch their active cart to it.

## Stories Included

- [ ] **005-locked-cart-ux-defects**: fix Hyvä cart-page control disabling, add
  `checkout_index_index` lock coverage, expose re-enable for `activated` proposals - Priority: Must

## Bolt Type

**Type**: Simple Construction Bolt (matches unit 007's `default_bolt_type` — presentational, no domain
model change)
**Definition**: `.specsmd/aidlc/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan**: confirm Hyvä cart-item markup/ids to target; confirm whether the minicart
  edit/configure route is already guarded by an existing unit-004 seam; confirm
  `checkout_index_index`'s discount component block name
- [ ] **2. Implement**: fix `cart/lock-banner.phtml` targeting; add `checkout_index_index.xml` +
  disable/indicator for the checkout coupon control; change `ProposalView::canEnable()` (and the
  enable-form template if needed) to allow re-enable for `activated` proposals with an existing
  `materialized_quote_id`
- [ ] **3. Test**: integration/functional coverage proving controls are actually disabled against real
  Hyvä markup (not asserting on Luma ids), checkout-page coupon control is inert, and re-enabling an
  `activated` proposal switches the active cart per story 004-idempotent-re-enable

## Dependencies

### Requires
- **013-proposal-frontend-hyva** (Required): Completed — account section this extends
- **014-proposal-frontend-hyva** (Required): Completed — the story whose ACs these defects were found
  against

### Enables
- None

## Success Criteria

- [ ] Hyvä cart page: qty/remove/update controls actually render disabled on a locked quote (verified
  against Hyvä markup, not Luma ids)
- [ ] Minicart edit/configure route on a locked quote: control hidden/disabled, and confirmed either
  already guarded server-side or a new seam added if it was not
- [ ] `/checkout` page: coupon control disabled/hidden with a locked-cart indicator on a locked quote
- [ ] Proposal detail view offers a working re-enable/switch-back control once status is `activated`,
  and using it switches the active cart to that proposal per the existing materializer re-enable path
- [ ] Normal (non-proposal) carts/checkout render with no lock UI and unchanged behavior

## Notes

Why this is a separate bolt and not a reopening of bolt 014: bolt 014 is complete and its story's
acceptance criteria, as written, were met by what it shipped against the surfaces it actually tested.
The gaps found are new information (defects discovered after the fact, plus one edge case — the
already-activated re-enable path — the frontend never surfaced), so per the project's `bolt-replan`
convention they get a new story and a new bolt rather than quietly reopening a completed one.
