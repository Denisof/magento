---
id: 004-locked-cart-ux
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: should
created: 2026-07-11T20:40:00Z
assigned_bolt: 014-proposal-frontend-hyva
implemented: true
depends_on: [003-enable-controller]
---

# Story: 004-locked-cart-ux

## User Story

**As a** registered customer
**I want** my activated proposal cart to clearly show that it is locked — with disabled edit controls, an explanatory banner, and a minicart indicator
**So that** I understand why I cannot change quantities or remove items and can still complete checkout confidently

## Acceptance Criteria

- [ ] **Given** a customer whose active cart is a materialized proposal, **When** the cart page renders, **Then** qty inputs and remove/update controls render disabled (per the `IsCartLocked` ViewModel) and a lock banner explains the cart is a locked proposal, linking back to the proposal detail view
- [ ] **Given** the same customer, **When** the minicart renders on any page, **Then** a locked badge/indicator appears, driven by customer-section data declared in `sections.xml` and invalidated on enable
- [ ] **Given** a customer with a regular (non-proposal) cart, **When** the cart page and minicart render, **Then** no lock UI appears and all controls behave normally
- [ ] **Given** a customer who bypasses the disabled UI (e.g. hand-crafted POST to a cart update endpoint), **When** the server-side `CartLockGuard` blocks the operation, **Then** the guard's actionable message surfaces — `messageManager` message block for page requests, JSON with `error_code` for AJAX
- [ ] **Given** a locked proposal cart, **When** the customer proceeds to checkout, **Then** checkout is not blocked by the lock UX and completes normally

## Technical Notes

- Presentational only: the server (`CartLockGuard`, unit 004) remains the sole enforcement point; disabling controls is UX courtesy, never security. Zero lock decisions in JS/templates — the lock state comes from the `IsCartLocked` ViewModel (server-computed from current quote → `materialized_quote_id` lookup)
- Hyvä conventions: Tailwind for disabled/banner styling, Alpine.js for minicart badge rendering from section data; ViewModels over blocks; CSP-compliant (no `unsafe-inline`), all output via `$escaper`
- `sections.xml`: declare a proposal-lock customer section (or extend cart section data) and invalidate on the enable action route (story 003) so the minicart badge appears without a full reload
- Banner links to the originating proposal detail view (story 002) using the proposal ID resolved server-side by the ViewModel
- Guard error surfacing reuses the exact actionable message from `ProposalLockedException` (FR-7) — do not re-word it client-side; AJAX handlers pass through `message` + `error_code`
- Payment/checkout flows are never intercepted (FR-7): the lock UX must not add any obstacle to completing checkout

## Dependencies

### Requires
- 003-enable-controller (produces the locked active cart and the section invalidation)
- 002-my-proposals-account-section (banner link target)
- CartLockGuard enforcement (unit 004) — external to this unit

### Enables
- None (terminal presentation story)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Customer disables JS / edits DOM to re-enable qty controls and submits | Server-side guard throws `ProposalLockedException`; the actionable message renders via message block (page) or JSON + `error_code` (AJAX); cart unchanged |
| Stale section data (badge shown after order placed and lock released) | Section invalidation on order placement/cart change refreshes the badge; on next section load no lock indicator renders |
| AJAX vs page request on a blocked cart operation | Same guard message either way: JSON `{message, error_code}` for AJAX, `messageManager` block for page requests |
| Proposal transitions to `ordered` mid-session (checkout completed in another tab) | Cart becomes inactive naturally; lock UI disappears with the next cart/section refresh; no client-side state machine needed |

## Out of Scope

- Any enforcement logic (unit 004 `CartLockGuard` — this story is presentational only)
- Guard seam coverage, SalesRule exclusion, order conversion (units 003/004)
- Hyvä Checkout customization beyond the standard flow
- Luma fallback theme, admin UI, guest access
