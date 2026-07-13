---
id: 007-status-labels-and-switch-ux
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: must
created: '2026-07-13T15:03:02Z'
assigned_bolt: 021-proposal-frontend-hyva
implemented: true
depends_on:
  - 005-locked-cart-ux-defects
  - 006-cart-lock-status-and-configure-guard
---

# Story: 007-status-labels-and-switch-ux

> **Revision 2 — the storefront face of the lifecycle split.** This is the story that
> answers the user-reported UX defects directly: two proposals both reading
> "Activated", an activate-styled button with a T&C checkbox on an already-accepted
> proposal, and no way to leave a locked cart.

## User Story

**As a** customer browsing My Proposals
**I want** honest labels ("In your cart" vs "Accepted"), a switch button that doesn't re-ask for terms, and a "Resume normal shopping" exit from the locked cart
**So that** I always know which offer I'm checking out and can move between it and ordinary shopping freely

## Acceptance Criteria

- [ ] **Given** the proposals list and detail pages, **When** statuses render, **Then** `enabled` shows the **"In your cart"** badge (distinct style), `accepted` shows **"Accepted"**, and remaining statuses render their existing labels under the renamed vocabulary — at most one proposal ever shows "In your cart"
- [ ] **Given** an `open` proposal's detail page, **When** the enable form renders, **Then** it shows the T&C checkbox and "Accept and enable" (first-acceptance variant, as today)
- [ ] **Given** an `accepted` proposal's detail page, **When** the form renders, **Then** there is **no** T&C checkbox; the line "Terms accepted on {date}" (store timezone) appears instead, with a **"Switch to this proposal"** button that POSTs without `accept_terms`
- [ ] **Given** an `enabled` proposal's detail page AND the locked-cart banner (cart page, checkout page, drawer), **When** they render, **Then** both offer **"Resume normal shopping"** — a form_key POST to a `CsrfAwareActionInterface` disable controller delegating to `ProposalManagementInterface::disable` in ≤3 lines
- [ ] **Given** a disable submit, **When** it succeeds, **Then** the customer lands on the cart page with their restored (or fresh) cart, a success message, and customer-section data (minicart badge, lock state) refreshed; **When** it fails, **Then** the actionable `error_code` message surfaces (JSON for AJAX, message block otherwise)
- [ ] **Given** an `ordered`/`revoked`/`expired` proposal, **When** its detail page renders, **Then** neither enable nor disable controls appear (`canEnable()`/`canDisable()` gating; server re-decides on submit as always)
- [ ] **Given** all changed templates, **When** reviewed, **Then** output is `$escaper`-escaped and CSP-compliant, and the Hyvä Tailwind CSS is rebuilt for any new classes

## Technical Notes

- `StatusPresenter`: label + badge maps for `enabled`/`accepted` (unique badge treatment for "In your cart"); effective-status projection unchanged (expiry applies to `open` only)
- `ProposalView`: `isReEnable()` keys off `accepted`; `canEnable()` = `open` (not expired) or `accepted`; new `canDisable()` = `enabled`; new `getTermsAcceptedDate()` formatted via store timezone; heading/description/submit-label variants updated to the approved copy; drop the re-enable `materialized_quote_id !== null` dead-button gate (an accepted proposal with a vanished cart re-materializes — ADR-013)
- New `Controller/Proposal/Disable` mirroring `Enable` (form_key, CSRF, POST-only, customer-session auth, ≤3-line delegation); `enable-form.phtml` split or branched into accept vs switch variants; new disable button partial shared by banner + detail page
- `CartLockStatus` / customer-section data: ensure sections invalidate on disable (add the disable action to the sections.xml action list)
- Cross-referenced FRs: FR-16, FR-17
- Copy (approved at CP1 rev2): badges "In your cart" / "Accepted"; buttons "Accept and enable" / "Switch to this proposal" / "Resume normal shopping"

## Dependencies

### Requires
- unit 003 stories 006/007 (services), unit 002 story 007 (routes) — and stories 005/006 of this unit (the templates being amended)

### Enables
- Revision-2 completion; final CP4 handoff

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Customer opens two tabs, disables in one, submits switch in the other | Server-side re-decision returns the actionable error; page reflects true state after reload |
| Accepted proposal whose kept cart was deleted by cron | "Switch to this proposal" still shown; backend re-materializes (ADR-013); no dead-end button |
| Enabled proposal viewed while its cart is somehow not the active cart (drift) | Badge derives from status (stored truth); drift is a backend bug surfaced by tests, not padded over in the ViewModel |
| Locale/timezone for "Terms accepted on" | Store timezone, locale-formatted date (matches expiry rendering) |
