---
stage: implement
bolt: 016-proposal-frontend-hyva
created: 2026-07-13T15:45:00Z
---

## Implementation Walkthrough: proposal-frontend-hyva

### Summary

Closed the three locked-cart UX gaps from story 005: the minicart drawer is now lock-aware (the actual
route the reported bug traveled through), the standalone `/checkout` page's coupon control is disabled
under lock, and a customer can once again enable an `activated` proposal to switch their active cart
back to it. No backend/enforcement code was touched — `CartLockGuard`, its plugins, and the `Enable`
controller are all unchanged and were confirmed sufficient during planning.

### Structure Overview

The minicart fix follows this module's existing override pattern: rather than editing Hyvä's vendored
theme template, a copy lives inside `Vendor_SalesProposalHyva` and a layout `referenceBlock` points the
existing `cart-drawer` block at it. The checkout-page fix is a new, separate surface — that page runs on
the Luma/Knockout fallback theme, not Hyvä, so it gets its own server-rendered banner block plus a small
RequireJS module rather than reusing the Alpine techniques used elsewhere in this module. The re-enable
fix is confined to the existing `ProposalView` ViewModel and its template, following the project's
ViewModel-over-blocks convention.

### Completed Work

- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/templates/html/cart/cart-drawer.phtml` — lock-aware
  copy of the vendor minicart drawer template: reads the `salesproposal-lock` customer section on the
  same private-content-loaded event that already feeds the cart, hides each item's Edit and Remove
  controls when locked, and shows a banner linking to the proposal
- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/layout/default.xml` — added a `referenceBlock`
  pointing the vendor `cart-drawer` block at the override above (existing lock-badge block left
  untouched)
- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/layout/checkout_index_index.xml` — new layout,
  mounts a lock banner block into the static `content` container ahead of the Knockout checkout app
- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/templates/checkout/lock-banner.phtml` — new
  server-rendered banner (reuses the existing `IsCartLocked` ViewModel, no new class needed); boots the
  coupon-disabler module only when locked
- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/web/js/checkout-lock.js` — new RequireJS module;
  `MutationObserver`-based disabler for the asynchronously-rendered `#discount-form` (Knockout coupon
  component), re-disables across coupon apply/cancel re-renders
- [x] `app/code/Vendor/SalesProposalHyva/ViewModel/ProposalView.php` — `canEnable()` now also allows
  effective status `activated` when a `materialized_quote_id` is present; added `isReEnable()` and
  copy-getters (`getEnableHeading()`, `getEnableDescription()`, `getEnableSubmitLabel()`) so the template
  stays free of branching logic
- [x] `app/code/Vendor/SalesProposalHyva/view/frontend/templates/proposal/enable-form.phtml` — heading,
  description, and submit label now sourced from the ViewModel, differing between first-time accept and
  re-enable

### Key Decisions

- **Override, don't edit vendor**: the minicart drawer template is copied into this module and pointed
  at via layout `referenceBlock`, per this project's no-vendor-edits rule — same pattern already used
  implicitly by the module's existing account-section/cart-page templates
- **Checkout page treated as a genuinely separate surface**, not squeezed into the Hyvä/Alpine pattern —
  it runs on the installed Luma/Knockout checkout fallback, confirmed during planning, so it gets its own
  server-rendered block and a plain-JS `MutationObserver` disabler instead of Alpine/section-data
- **`data-mage-init` over an inline `<script>`** for the checkout disabler: this project's CSP-friendly
  inline-script mechanism (`HyvaCsp`) isn't available on the Luma checkout page, and there's no
  `csp_whitelist.xml` in this module; a `data-mage-init`-booted RequireJS module needs neither
- **Re-enable gated on `materialized_quote_id` presence**, not status alone — avoids showing a working-
  looking button for an `activated` proposal whose quote no longer exists

### Deviations from Plan

- Checkout disabler implemented as `data-mage-init` + external RequireJS module rather than an inline
  `<script>` block, for the CSP reason above
- Drawer banner text omits the proposal name (the `salesproposal-lock` section doesn't carry one); the
  checkout-page banner keeps the full name-bearing copy since it's server-rendered from `IsCartLocked`
- Drawer lock banner inlined into the copied drawer template rather than injected as a separate block
  into the `cart-drawer.top` container, to keep the lock state in one Alpine scope

### Dependencies Added

None — no new Composer/RequireJS third-party packages.

### Developer Notes

- Two things are flagged for a live/browser check in Stage 3 rather than assumed correct from static
  reading: Alpine reactivity timing in the drawer (does `isLocked` visibly toggle once the section
  arrives, on first paint and on reopen), and the coupon disabler's behavior across an actual
  apply→cancel round trip on the checkout page
- The re-enable form still asks for terms re-acceptance on an already-accepted proposal (the checkbox is
  unconditional) — left as-is since re-deciding that is a product/business call, not an unstated part of
  this story; flagging here rather than silently changing behavior
- Cart page (`checkout/cart`) and its `lock-banner.phtml` were intentionally left untouched — confirmed
  during planning as not proven broken; Stage 3 verifies rather than re-implements it
