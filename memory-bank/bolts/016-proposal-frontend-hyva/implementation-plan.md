---
stage: plan
bolt: 016-proposal-frontend-hyva
created: 2026-07-13T15:20:00Z
---

## Implementation Plan: proposal-frontend-hyva

### Objective

Close the three locked-cart UX gaps found post-release against story 004-locked-cart-ux, and expose the
already-built backend re-enable/switch-back path for `activated` proposals — story 005-locked-cart-ux-defects.

### Research Correction (read this before Deliverables)

Static investigation of the actually-vendored theme (`vendor/hyva-themes/magento2-default-theme` +
`vendor/hyva-themes/magento2-luma-checkout`) corrects two assumptions from scoping:

1. **The cart PAGE's control-disabling in `lock-banner.phtml` is not a Luma-id mismatch.** The vendored
   Hyvä default theme's cart page (`Magento_Checkout::php-cart/form.phtml`) genuinely renders
   `#shopping-cart-table`, `#form-validate`, and `#discount-coupon-form` — these ids exist in this
   theme. Disabling the fieldset does natively disable every descendant input/button, including the
   Alpine `@click.prevent="removeItem"` remove buttons (a disabled `<button>` never fires its click
   handler). This appears to work as designed on static reading. **Not re-implementing this — Stage 3
   will add a real (non-static) verification to be sure, since AJAX re-render timing wasn't checkable
   statically.**
2. **The actual uncovered surface is the minicart DRAWER, not a Luma/Hyvä markup mismatch.** The minicart
   drawer (`Magento_Theme::html/cart/cart-drawer.phtml`, mounted globally via `default.xml`, entirely
   separate from `lock-banner.phtml` which only mounts on the cart page) renders each item's "Edit" link
   unconditionally — there is no lock-awareness there at all. That is the concrete route the bug report
   described: minicart → Edit → product configure page → submit.
3. **The submit path is already guarded server-side — no new backend seam needed.** Edit's target
   (`checkout/cart/configure` → `Magento\Checkout\Controller\Cart\UpdateItemOptions::execute()`) calls
   `Magento\Checkout\Model\Cart::updateItem()` directly, which `GuardStorefrontCart::beforeUpdateItem`
   already plugs (confirmed in `di.xml`). A customer who pushes through the flow gets refused with the
   guard's actionable message. The defect is purely that the minicart never told them the cart is locked
   or hid the control — a UX gap, not a security gap.
4. **The checkout page is genuinely uncovered, and it's Luma/Knockout, not Hyvä/Alpine.** This project
   has `hyva-themes/magento2-luma-checkout` installed with fallback enabled for `checkout/index`, so
   `/checkout` renders core Magento/Luma KO checkout. The coupon component is
   `Magento_SalesRule/js/view/payment/discount` (`checkout.steps.billing-step.payment.afterMethods.discount`,
   template `discount.html`, `#discount-form`). This is async-rendered by Knockout, so the fix cannot
   reuse the Alpine `x-init` technique from `lock-banner.phtml` — it needs a plain-JS approach that waits
   for the component to exist in the DOM (the same problem `header/lock-badge.phtml` already solved for
   FPC-cached content, just with polling/MutationObserver instead of a private-content-loaded event,
   since this isn't customer-section data).

### Deliverables

1. **Minicart lock awareness** (new — the real fix for the reported bug):
   - Add a small Alpine/vanilla addition to the minicart drawer surfacing lock state per item (badge or
     disabled/hidden "Edit" link) driven by the same `salesproposal-lock` customer-section data already
     declared for `header/lock-badge.phtml` (`sections.xml`) — no new section needed, reuse it.
   - Since the whole cart is locked (not per-item), this is a single drawer-level indicator: hide/disable
     every item's Edit and Remove control when `is_locked` is true, plus a short banner line in the
     drawer, consistent with the cart page's banner copy.
   - Requires overriding/extending `Magento_Theme::html/cart/cart-drawer.phtml` (or adding a thin
     `after`/wrapping script block via layout) — final approach decided during Implement, whichever is
     the smaller diff against the vendored theme file.

2. **Checkout page (`/checkout`) coupon lock coverage** (new layout, new template):
   - `app/code/Vendor/SalesProposalHyva/view/frontend/layout/checkout_index_index.xml` — add a banner
     block (reusing `IsCartLocked` ViewModel) into a static layout container plus a plain-JS snippet that
     polls/observes for `#discount-form` and disables its input + apply/cancel buttons once rendered,
     matching the cart page's "disable, don't hide — banner explains why" pattern.
   - Banner copy reused verbatim from `cart/lock-banner.phtml` (do not re-word `ProposalLockedException`
     messaging — same rule as story 004).

3. **Re-enable affordance for `activated` proposals** (ViewModel + template change):
   - `ProposalView::canEnable()` (`app/code/Vendor/SalesProposalHyva/ViewModel/ProposalView.php:180-185`):
     change the gate to also allow effective status `activated` when the proposal has a
     `materialized_quote_id` (not expired). Do not touch the `open`-path branch.
   - `proposal/enable-form.phtml`: adjust the visible copy for the `activated` case (e.g. "Switch your
     active cart back to this proposal" vs. "Accept and enable this proposal") so the customer
     understands this re-activates rather than re-negotiates. Terms re-acceptance behavior follows
     whatever the enable service already requires — not deciding new business logic here.
   - No controller change expected: `Enable::execute()` already delegates unconditionally to
     `ProposalManagementInterface::enable()`, which (per story 004-idempotent-re-enable, unit 003,
     already implemented) branches internally on proposal status.

4. **Minicart edit/configure route**: no guard/plugin change — confirmed already covered by
   `GuardStorefrontCart::beforeUpdateItem`. Documented as verified-safe in the test-walkthrough rather
   than re-implemented.

### Dependencies

- `IsCartLocked` ViewModel (existing, unit 007 bolt 014) — reused for both new surfaces, no new class
  needed unless the minicart drawer needs a template-scoped variant of the same data
- `sections.xml`'s `salesproposal-lock` customer section (existing) — reused for minicart drawer, no new
  section
- `GuardStorefrontCart` (unit 004, existing) — read-only dependency, confirmed sufficient, not modified

### Technical Approach

- Cart page (`lock-banner.phtml`): **no change** — static analysis found it correctly targets real DOM;
  Stage 3 adds an actual functional check to close out any doubt rather than editing code that isn't
  proven broken.
- Minicart drawer: extend with lock-aware markup, sourced from existing `salesproposal-lock` section
  data (same Alpine pattern as `header/lock-badge.phtml`), so no new server round-trip.
- Checkout page: new layout XML + template, Luma/KO-aware plain JS (polling or `MutationObserver` on
  `#discount-form`), banner reuses `IsCartLocked` + escaped strings.
- `ProposalView::canEnable()`: widen the status check from `=== STATUS_OPEN` to
  `in [STATUS_OPEN, STATUS_ACTIVATED]` (exact constant names to confirm against `ProposalInterface` at
  implement time), keep the expiry check unchanged.

### Acceptance Criteria (from story 005, restated against the corrected diagnosis)

- [ ] Minicart drawer shows a locked indicator and disables/hides Edit + Remove controls per item on a
  locked quote
- [ ] Minicart edit/configure route confirmed already refused server-side (no code change; documented)
- [ ] `/checkout` page: coupon control disabled with a locked-cart indicator, consistent with cart page
  wording
- [ ] Proposal detail view offers a working re-enable control once status is `activated` with an
  existing `materialized_quote_id`, and using it switches the active cart per the existing materializer
  path
- [ ] Cart page (`checkout/cart`) control-disabling verified functionally correct (regression check, not
  a rewrite)
- [ ] Normal (non-proposal) carts/checkout/minicart render with no lock UI and unchanged behavior
