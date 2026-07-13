---
id: 006-cart-lock-status-and-configure-guard
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: must
created: 2026-07-13T16:40:00Z
assigned_bolt: 017-proposal-frontend-hyva
implemented: true
depends_on: [005-locked-cart-ux-defects]
---

# Story: 006-cart-lock-status-and-configure-guard

## User Story

**As a** registered customer with an activated proposal cart
**I want** the lock signal itself to be reliable, and every way of reaching the reconfigure page — the
UI link included — to be genuinely blocked
**So that** bolt 016's locked-cart UX actually renders as designed instead of silently failing to
detect the lock

## Background

Live verification of bolt 016 (with the user, against a real materialized quote) found that its fixes
did not visibly work — not because the drawer/banner code was wrong, but because the thing they all
read from, `CartLockStatus`, was itself broken, plus two more defects surfaced during the same
investigation. None of this is new scope: all four items are defects in already-"complete" work
(bolts 014 and 016), found by actually exercising it rather than static review.

## Defects found and fixed

1. **`CartLockStatus::resolve()` read `CheckoutSession::getQuoteId()` directly** — the raw session
   value, which is `0`/stale until something else in the request has resolved a quote first. Every
   consumer (minicart drawer, minicart badge, cart-page banner, checkout-page banner — all four route
   through this one class) inherited an answer that depended on which customer-data section happened
   to run first in a batched request. Fixed to call `CheckoutSession::getQuote()->getId()`, the same
   call core's own `Magento\Checkout\CustomerData\Cart` section makes, which lazily resolves (and
   caches) deterministically. The original doc comment's claim ("without loading a quote") was the
   wrong tradeoff — a wrong answer is worse than resolving lazily like core already does.
2. **The cart page's "Edit" link is never disabled by the fieldset-disable trick.** It renders as an
   `<a>` (Hyvä's `php-cart/item/renderer/actions/edit.phtml`); a disabled `<fieldset>` only reaches
   native form controls, never anchors. `cart/lock-banner.phtml`'s `x-init` now also neutralizes any
   `a[href*="checkout/cart/configure"]` inside the fieldset directly (removes `href`, marks
   `aria-disabled`, dims it) instead of relying on the fieldset alone.
3. **The reconfigure page itself was never guarded server-side.** Its submit side
   (`UpdateItemOptions` → `Cart::updateItem`) was already refused by `GuardStorefrontCart`, but nothing
   stopped the VIEW from rendering — a bookmarked or hand-typed `checkout/cart/configure` URL opened
   the edit form for an immutable item. New plugin `Vendor\SalesProposal\Plugin\Checkout\GuardCartConfigure`
   (unit 004 territory, added here per story 005's anticipated "if not, it needs its own guarded seam")
   wraps `Configure::execute()` and redirects to `checkout/cart` with the guard's message instead of
   rendering, when the quote is locked.
4. **The Hyvä theme's Tailwind CSS had never been rebuilt after this module's templates were added.**
   `bin/magento hyva:config:generate` only updates `app/etc/hyva-themes.json` (module registration);
   the actual CSS compile (`npm run build` in the theme's `web/tailwind/` directory) is a separate,
   manual step that had apparently never been run successfully in this environment (its own dependency,
   `@parcel/watcher`, was missing a prebuilt binary for the container's platform). Concretely, `.w-5`
   and `.h-5` were absent from the compiled `styles.css`, so the lock banner's SVG icon rendered at an
   unconstrained native size instead of small — a real, user-visible bug, not a purge/scanning issue in
   our module's classes.
5. **(Build-tooling finding, not a code defect)** `<referenceBlock name="cart-drawer"
   template="...">` (the inline-attribute shorthand) silently did not apply to this specific
   vendor-declared block (it has `ifconfig` on its original declaration) in this Magento/Hyvä version —
   confirmed with a literal marker-string test. The equivalent `<action method="setTemplate">` form
   works. `default.xml` now uses that form with a comment warning against "simplifying" it back.

## Acceptance Criteria

- [x] `CartLockStatus::isLocked()`/`getLockingProposal()` give the same, correct answer regardless of
  which customer-data sections are requested alongside `salesproposal-lock` or in what order
- [x] Cart page "Edit" link is non-navigable (no `href`) on a locked quote; confirmed live by clicking
  it and observing no navigation
- [x] Cart page qty input is genuinely non-editable on a locked quote; confirmed live by attempting to
  type into it
- [x] Directly requesting `checkout/cart/configure` for an item on a locked quote redirects to
  `checkout/cart` with the guard's actionable message; confirmed live
- [x] Minicart drawer hides Edit/Remove per item and shows the lock banner on a locked quote; confirmed
  live against a real materialized proposal
- [x] Lock icon (cart page banner) renders at its intended small size, not an unconstrained native SVG
  size; confirmed live after the Tailwind rebuild
- [x] A normal (non-proposal) cart/checkout is unaffected: no lock UI, full-size icons, all controls
  functional

## Technical Notes

- `CartLockStatus`'s request-scope cache (`$this->lockingProposal`) is unchanged — only the quote-id
  source changed
- `GuardCartConfigure` is an around-plugin (not before), since refusing the request means returning a
  different `ResultInterface` (a redirect), which a before-plugin cannot do
- The Tailwind rebuild is an environment/build-tooling fix, not an application code change — nothing in
  `vendor/` was edited; only the (gitignored) compiled output and the (gitignored) generated
  `hyva-source.css` changed. Whoever provisions this environment needs to run `npm install` +
  `npm run build` in `vendor/hyva-themes/magento2-default-theme/web/tailwind/` after any Hyvä module is
  added or changed — this was apparently never done for this environment. Worth a documented setup step
  or DDEV hook so it doesn't silently regress again.

## Dependencies

### Requires
- 005-locked-cart-ux-defects (the bolt whose live verification surfaced these)
- `CartLockGuardInterface` (unit 004, unchanged — `GuardCartConfigure` is a new consumer, not a new
  decision point)

### Enables
- None (terminal presentation/reliability story)

## Out of Scope

- Any change to the lock DECISION itself (`CartLockGuard::assertMutable`) — only a new caller was added
- The order-dependence risk on the AJAX-only `customer/section/load` path was tested and found resolved
  by the `getQuote()` fix in the scenarios exercised; a fully isolated add-to-cart-without-reload
  regression pass is not part of this story
- Re-running the Hyvä Tailwind build automatically on every deploy (documented as a manual/ops gap, not
  solved here)
