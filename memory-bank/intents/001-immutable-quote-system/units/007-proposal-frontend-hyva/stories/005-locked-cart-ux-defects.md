---
id: 005-locked-cart-ux-defects
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: must
created: '2026-07-13T00:00:00Z'
assigned_bolt: 016-proposal-frontend-hyva
implemented: true
depends_on:
  - 003-enable-controller
  - 004-locked-cart-ux
---

# Story: 005-locked-cart-ux-defects

## User Story

**As a** registered customer with an activated proposal cart
**I want** every surface that could mutate my locked cart to actually show it as locked, and a working
way back to a proposal I previously activated
**So that** the presentation matches what the server already enforces, and I am never stuck looking at
an "activated" proposal I cannot get back into as my active cart

## Background

Story `004-locked-cart-ux` was marked complete and its ACs were met against the classic cart page
only. Manual verification post-release (2026-07-13) found three gaps between what was shipped and what
FR-7 / story 004 / the unit-brief's "Frontend switch UX" note actually promise. None of these are new
requirements — they are defects against already-approved acceptance criteria. `CartLockGuard` and its
plugins (unit 004) are not affected and remain the sole enforcement point; every fix here is
presentational or view-model gating only.

## Acceptance Criteria

- [ ] **Given** a locked (materialized) quote on the cart page, **When** the page renders in the actual
  Hyvä theme (not Luma), **Then** qty inputs and remove/update controls render disabled. `cart/lock-banner.phtml`'s
  `x-init` targets Luma-era ids (`#shopping-cart-table`, `#form-validate .actions-toolbar`,
  `#discount-coupon-form`) that do not exist in Hyvä's cart markup, so today the fieldset switch is a
  no-op and every control stays live. Fix must target Hyvä's actual cart-item markup (or drive
  disabling from the `IsCartLocked` ViewModel server-side rather than a DOM-id guess).
- [ ] **Given** a locked quote, **When** the customer opens a cart item's "Edit" link/route from the
  minicart (the product-configure path, e.g. `checkout/cart/configure` → its update controller), **Then**
  the control is not offered (or is disabled) the same as the cart page controls. Confirm whether this
  path is already covered by an existing `CartLockGuard` seam (unit 004) — if not, it needs its own
  guarded seam, not just a UI hide, since it is a live mutation route.
- [ ] **Given** a proposal already in `activated` status with an existing `materialized_quote_id`,
  **When** the customer views that proposal's detail page, **Then** an "Enable" affordance is shown that
  re-triggers `ProposalManagementInterface::enable()`, allowing the customer to switch their active cart
  back to this proposal per story `004-idempotent-re-enable`'s already-built re-enable path.
  `ProposalView::canEnable()` (`app/code/Vendor/SalesProposalHyva/ViewModel/ProposalView.php:180-185`)
  currently gates strictly on `STATUS_OPEN`, permanently hiding this control once a proposal activates —
  even though the backend switch-back behavior is implemented and tested. The label/copy should make
  clear this re-activates rather than re-negotiates the offer, and terms re-acceptance should follow
  whatever the enable service already requires (no new business rule to invent here — confirm with the
  materializer's existing contract).
- [ ] **Given** the standalone multi-step checkout page (`/checkout`, layout handle
  `checkout_index_index`) with a locked quote active, **When** the page renders, **Then** the
  coupon/discount control is disabled or hidden and a locked-cart indicator is shown, consistent with
  the cart page. No layout file for `checkout_index_index` exists in `SalesProposalHyva` today — this
  page has zero lock-UX coverage. `GuardCoupons` (unit 004) still refuses the mutation server-side
  either way; this AC is presentation-only, to stop showing an interactive control that can never
  succeed.
- [ ] **Given** any of the above surfaces on a normal (non-proposal) cart/checkout, **When** they render,
  **Then** no lock UI appears and all controls behave exactly as core Magento / Hyvä Checkout would.

## Technical Notes

- Presentational only, per story 004's own constraint: zero lock decisions in JS/templates; the lock
  state comes from `IsCartLocked` (or equivalent) resolved server-side. Do not touch `CartLockGuard` or
  its plugins (unit 004) except to add a net-new seam if the minicart edit/configure route turns out to
  be genuinely uncovered (AC 2) — that would be a unit 004 fix, not a unit 007 one; flag it back to
  inception/unit 004 rather than smuggling enforcement logic into a template.
- Prefer resolving lock state and disabled-control markup server-side (ViewModel + template
  conditionals) over reproducing Luma's DOM-id-guessing approach against Hyvä's markup — the fragility
  that caused AC 1 is exactly that guessing.
- `checkout_index_index.xml` is a new layout file for this module; confirm the correct container/block
  name for Hyvä Checkout's discount component before wiring a disable hook or replacement block.

## Dependencies

### Requires
- 003-enable-controller (enable action + service contract this re-uses)
- 004-locked-cart-ux (the story whose ACs these defects were found against)
- `CartLockGuard` enforcement (unit 004) — external to this unit; AC 2 may require a new seam there

### Enables
- None (terminal presentation story)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Customer has two activated proposals and toggles "Enable" on each in turn | Each enable deterministically switches the active cart to that proposal's own materialized quote, per story 004-idempotent-re-enable — this story only has to expose the control, not change that behavior |
| Minicart "Edit" route turns out already guarded by an existing unit-004 seam | AC 2 becomes UI-only (hide/disable); no new backend seam needed — verify before assuming a gap |
| Checkout page coupon field bypassed via hand-crafted POST | `GuardCoupons` already refuses it (unit 004, unchanged) — this story only removes the misleading enabled control |

## Out of Scope

- Any new or changed lock decision logic in `CartLockGuard` (unit 004) unless AC 2's investigation
  proves the minicart edit/configure route is genuinely unguarded, in which case only that one seam is
  added
- Re-litigating idempotent re-enable semantics (unit 003 story 004) — this story only surfaces the
  existing control
- Luma fallback theme, admin UI, guest access, GraphQL/Multishipping (standing out-of-scope items)
