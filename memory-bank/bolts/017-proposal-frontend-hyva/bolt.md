---
id: 017-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 006-cart-lock-status-and-configure-guard
created: '2026-07-13T16:40:00Z'
started: '2026-07-13T16:00:00Z'
completed: '2026-07-13T15:11:02Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T16:05:00Z'
    artifact: null
  - name: implement
    completed: '2026-07-13T17:10:00Z'
    artifact: null
requires_bolts:
  - 016-proposal-frontend-hyva
enables_bolts: []
requires_units: []
blocks: false
complexity:
  avg_complexity: 3
  avg_uncertainty: 3
  max_dependencies: 1
  testing_scope: 3
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 006-cart-lock-status-and-configure-guard
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 017-proposal-frontend-hyva

## Overview

An immediate, ad-hoc follow-up to bolt 016, opened live with the user directly against the running
DDEV environment rather than through the usual plan/implement/test stage gates: bolt 016 was marked
complete on the strength of unit tests and a partial live smoke test, but the user's real usage
("hyva minicart is still editable") proved the locked-cart UX did not actually render correctly. Root
cause was NOT in the drawer/banner templates bolt 016 wrote — it was that `CartLockStatus`, which every
one of those templates reads from, resolved the wrong quote depending on request ordering. Fixing that
surfaced three more real defects in the same live session (see story 006), all fixed and verified
against a real materialized proposal, not just unit tests.

## Objective

The locked-cart signal (`CartLockStatus`) is deterministic regardless of request ordering; every route
to the reconfigure page — UI link and direct URL alike — is blocked; the lock banner's icon renders
correctly; and all of this is confirmed by actually driving the browser against a real locked quote, not
inferred from unit tests alone.

## Stories Included

- [x] **006-cart-lock-status-and-configure-guard**: fix `CartLockStatus`'s quote resolution, neutralize
  the cart-page Edit anchor, add `GuardCartConfigure`, rebuild the Hyvä Tailwind CSS - Priority: Must

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [x] **1. Plan**: none written as a separate artifact — diagnosis happened live (curl-based
  section-order reproduction, DB inspection, template-hint/marker-string testing) and is narrated in
  story 006's Background/Defects-found sections instead of a separate `implementation-plan.md`
- [x] **2. Implement**: `CartLockStatus.php` fix, `cart/lock-banner.phtml` anchor-neutralizing addition,
  new `GuardCartConfigure` plugin + di.xml registration, `default.xml`'s `referenceBlock` switched to
  the `<action method="setTemplate">` form, Hyvä theme Tailwind CSS rebuilt
- [x] **3. Test**: unit tests (existing `CartLockStatusTest` rewritten to mock `getQuote()` not
  `getQuoteId()`; new `GuardCartConfigureTest`), phpcs, and live browser verification against a real
  materialized proposal — all green; closed out via `bolt-complete.cjs`

## Dependencies

### Requires
- **016-proposal-frontend-hyva** (Required): Completed — the bolt whose live verification surfaced
  these defects

### Enables
- None

## Success Criteria

- [x] `CartLockStatus` gives a consistent answer independent of customer-data section request order
- [x] Cart-page "Edit" link is non-navigable on a locked quote (verified live: click produces no
  navigation)
- [x] Cart-page qty input is genuinely non-editable on a locked quote (verified live: typed input is
  rejected)
- [x] Direct GET to `checkout/cart/configure` for a locked quote's item redirects to `checkout/cart`
  with the guard's message (verified live)
- [x] Minicart drawer shows the lock banner and hides Edit/Remove per item against a real materialized
  proposal (verified live, not just a normal-cart negative check)
- [x] Lock banner icon renders at its intended size after the Tailwind rebuild (verified live)
- [x] Normal (non-proposal) carts unaffected

## Notes

This bolt's Plan/Implement stages didn't produce separate `implementation-plan.md` /
`implementation-walkthrough.md` artifacts the way 013/014/016 did — the work happened in direct,
turn-by-turn live debugging with the user (curl experiments, DB queries, browser verification,
marker-string tests to pin down a layout-XML merge quirk) rather than a scoped agent delegation. The
full narrative is preserved in story 006 instead. Test evidence (unit test results, phpcs, and the live
browser verification steps) is recorded in this file's Success Criteria above and in the construction
log rather than a separate `test-walkthrough.md`, for the same reason.
