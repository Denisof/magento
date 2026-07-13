---
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
created: 2026-07-13T15:10:00Z
last_updated: 2026-07-13T17:15:00Z
---

# Construction Log: proposal-frontend-hyva

## Original Plan

**From Inception**: 2 bolts planned
**Planned Date**: 2026-07-11

| Bolt ID | Stories | Type |
|---------|---------|------|
| 013-proposal-frontend-hyva | 001-hyva-module-skeleton, 002-my-proposals-account-section | simple-construction-bolt |
| 014-proposal-frontend-hyva | 003-enable-controller, 004-locked-cart-ux | simple-construction-bolt |

## Replanning History

| Date | Action | Change | Reason | Approved |
|------|--------|--------|--------|----------|
| 2026-07-13 | append | Added bolt 016-proposal-frontend-hyva (story 005-locked-cart-ux-defects) | Manual post-release verification found 3 gaps against already-approved story 004-locked-cart-ux ACs: Hyvä cart-page control disabling is a no-op (Luma DOM ids), `/checkout` page has zero lock coverage, and `ProposalView::canEnable()` hides re-enable once a proposal is `activated` despite the backend already supporting switch-back | Yes (user) |
| 2026-07-13 | append | Added bolt 017-proposal-frontend-hyva (story 006-cart-lock-status-and-configure-guard) | Live verification of bolt 016 against a real materialized proposal found the underlying `CartLockStatus` resolved the wrong quote depending on customer-data section request order, poisoning every consumer (drawer, badge, both banners); fixing it surfaced 3 more real defects (Edit-link anchor immune to fieldset-disable, reconfigure page unguarded server-side, Hyvä Tailwind CSS never rebuilt for this module) — all found and fixed in the same live debugging session, not new scope | Yes (user) |

## Current Bolt Structure

| Bolt ID | Stories | Status | Changed |
|---------|---------|--------|---------|
| 013-proposal-frontend-hyva | 001, 002 | ✅ completed | - |
| 014-proposal-frontend-hyva | 003, 004 | ✅ completed | - |
| 016-proposal-frontend-hyva | 005 | ✅ completed | Appended (replan) |
| 017-proposal-frontend-hyva | 006 | ✅ completed | Appended (replan) |

## Execution History

| Date | Bolt | Event | Details |
|------|------|-------|---------|
| 2026-07-13T15:10:00Z | 016-proposal-frontend-hyva | started | Stage 1: plan |
| 2026-07-13T15:30:00Z | 016-proposal-frontend-hyva | stage-complete | plan → implement |
| 2026-07-13T16:00:00Z | 016-proposal-frontend-hyva | stage-complete | implement → test |
| 2026-07-13T16:30:00Z | 016-proposal-frontend-hyva | completed | All 3 stages done |
| 2026-07-13T16:00:00Z | 017-proposal-frontend-hyva | started | Live debugging session (no formal Stage 1 artifact) |
| 2026-07-13T17:15:00Z | 017-proposal-frontend-hyva | completed | All 3 stages done |

## Execution Summary

| Metric | Value |
|--------|-------|
| Original bolts planned | 2 |
| Current bolt count | 4 |
| Bolts completed | 4 |
| Bolts in progress | 0 |
| Bolts remaining | 0 |
| Replanning events | 2 |

## Notes

Bolt 016 is a defect-fix bolt against already-shipped, already-"complete" work — not new scope. See
`memory-bank/intents/001-immutable-quote-system/inception-log.md` Scope Changes for the inception-side
record of the same event.

Bolt 016 completed 2026-07-13. Unit tests (18/18) and phpcs pass; a live DDEV smoke test confirmed no
regression to normal (non-proposal) carts/minicart. Two items were flagged open for follow-up at the
time — both resolved by bolt 017 below:
- The locked-state UI needed verification against a real materialized proposal, not just unit tests —
  done in bolt 017, using a throwaway test customer + proposal created via the sales-plane REST API.
- `/checkout`'s stuck-loading issue is confirmed pre-existing/environmental (unrelated to this module),
  still unresolved as an environment issue, but no longer blocking verification of the OTHER three
  surfaces (drawer, cart page, direct configure-URL guard), all of which were fully verified live in
  bolt 017.

Bolt 017 completed 2026-07-13, opened directly from the user's real-world report ("hyva minicart is
still editable") after bolt 016 shipped. Root cause: `CartLockStatus` read `getQuoteId()` instead of
`getQuote()->getId()`, so its answer depended on which customer-data section resolved first in a
batched request — poisoning every one of bolt 014/016's presentation surfaces at once. Fixing it and
then verifying live surfaced three more real defects, all fixed and verified against a real
materialized proposal: the cart-page Edit `<a>` link was never actually disabled (fieldset-disable
doesn't reach anchors — new direct neutralization added), the reconfigure page itself was never
server-side guarded (new `GuardCartConfigure` plugin, unit 004), and this environment's Hyvä Tailwind
CSS had never been rebuilt after this module's templates were added (`.w-5`/`.h-5` were missing from
the compiled output, causing the lock icon to render at an unconstrained native size — fixed by
installing the container's missing `@parcel/watcher` binary and running the theme's `npm run build`).
Also found and fixed: `<referenceBlock template="...">` silently doesn't apply to the vendor
`cart-drawer` block in this Magento/Hyvä version (confirmed via a literal marker-string test); the
`<action method="setTemplate">` form works and is now used, with a comment warning against reverting it.

- **2026-07-13T21:15:00Z**: 021-proposal-frontend-hyva implement complete — final split-lifecycle
  storefront: enabled proposals show a "Resume normal shopping" card (new CSRF Disable controller,
  ≤3-line delegation), accepted proposals show the switch form with "Terms accepted on {date}"
  instead of a checkbox, both lock banners (cart + standalone checkout) gained the resume button,
  sections.xml invalidates cart/lock on disable, sky badge classes safelisted and CSS rebuilt.
  Regression gates: 58/58 + 501/501 unit, PHPCS clean.
- **2026-07-13T21:20:00Z**: ⚠️ TEST STAGE SKIPPED BY USER DECISION ("go on with bolts without
  tests, log that is skipped to get back later"). Debt in
  memory-bank/bolts/021-proposal-frontend-hyva/test-report.md — most important: LIVE BROWSER
  verification (bolt-017 lesson) and Disable controller integration tests.

- **2026-07-13T21:55:00Z**: LIVE-TESTING DEFECT (user, paying down bolt-021 skipped verification):
  after placing an order from a locked proposal cart, the salesproposal-lock customer-data
  section was never invalidated — sections only refresh on their listed actions, and order
  placement never passes through this module's controllers, so the stale lock badge survived
  in localStorage. Fixed in sections.xml by mirroring core Magento_Checkout's order-place
  actions (rest carts/guest-carts payment-information + legacy onepage saveOrder) for the
  salesproposal-lock section. Remaining bolt-021 verification debt unchanged (test-report.md).
- **2026-07-13T22:20:00Z**: LIVE-TESTING DEFECT #2 (user, bolt-021 verification debt): the cart
  totals showed no fee line — the collector folds the fee into base_grand_total and its fetch()
  publishes the segment, but Hyvä renders totals from per-segment-code child templates and an
  unknown code renders NOTHING, so the grand total carried money no visible row explained. Fixed:
  new php-cart/totals/proposal-fee.phtml (x-if on salesproposal_fee, per-fee breakdown when >1),
  registered as a checkout.cart.totals child in checkout_cart_index.xml, display position pinned
  via sales/totals_sort/salesproposal_fee = 25 (after subtotal, before shipping/tax) in
  SalesProposal etc/config.xml. CSS rebuilt, cache flushed.
- **2026-07-13T22:50:00Z**: LIVE-TESTING DEFECT #3 (user, paying down skipped verification):
  the fee never rendered on ORDER, INVOICE or CREDIT MEMO totals — the money rides inside
  base_grand_total with no column (ADR-012/013) and sales.xml deliberately declares no
  order_invoice/creditmemo collectors, but the promised "fee LINE rendered from the proposal via
  the order linkage" was never actually built (gap spans units 005/003 display duty). Fixed with
  the core Weee/FPT display pattern: SalesProposal Block\Sales\Order\FeeTotal (initTotals child,
  getByOrderId linkage, order-rate conversion, full fee on invoice/creditmemo — partial-invoice
  proration documented as a non-goal) wired via 10 layout files (frontend + adminhtml: order view,
  invoice new/view/updateqty, creditmemo new/view/updateqty). DEBT: no unit test for the block;
  email order/invoice totals and guest print pages not wired (add with the test-debt paydown).
- **2026-07-14T00:20:00Z**: LIVE-TESTING DEFECT #4 (user: "no label, only amount"): two stacked
  bugs in ProposalFee — fetch() depended on collect-time Total data that the storefront read path
  (CartTotalRepository rebuilds the Total from address data) never carries, so the segment
  vanished; and the title was a plain string, which TotalsConverter silently drops (Phrase-only).
  Fixed: self-sufficient fetch (recompute from the aggregate, identity-map cached; billing guard
  via the explicit collected zero) + Phrase title. Empirically verified against live cart 43:
  segment present, title 'Setup fee', value 50. Suites updated to pin both facts (501 unit /
  124 Model integration green). Recorded as story 008 addendum — found after bolt 022 closed.
