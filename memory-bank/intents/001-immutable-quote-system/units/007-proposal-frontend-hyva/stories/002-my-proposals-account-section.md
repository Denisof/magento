---
id: 002-my-proposals-account-section
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: should
created: 2026-07-11T20:40:00Z
assigned_bolt: 013-proposal-frontend-hyva
implemented: true
depends_on: [001-hyva-module-skeleton]
---

# Story: 002-my-proposals-account-section

## User Story

**As a** registered customer
**I want** a "My Proposals" section in my account showing my proposals with their statuses and a detail view
**So that** I can review the negotiated quotes prepared for me and understand which are locked, active, or expired

## Acceptance Criteria

- [ ] **Given** a logged-in customer with proposals in different states, **When** they open the "My Proposals" list page, **Then** only their own proposals render, each with a status badge, and the section renders correctly for both open and non-open (e.g. activated/expired) states
- [ ] **Given** a customer viewing the list, **When** they open a proposal's detail view, **Then** items with negotiated prices, fees, totals, and expiry render, with locked indicators marking that the proposal content cannot be modified
- [ ] **Given** a logged-in customer anywhere in the account area, **When** the account navigation renders, **Then** a "My Proposals" link appears via layout XML and routes to the list page
- [ ] **Given** a customer with no proposals, **When** they open the list page, **Then** an escaped empty-state message renders instead of the table
- [ ] **Given** any template in this story, **When** output is rendered, **Then** every dynamic value goes through `$escaper` and no template contains business logic — all data comes from the `ProposalList` / `ProposalView` ViewModels
- [ ] **Given** a strict CSP (no `unsafe-inline`, Magento 2.4.4+), **When** the pages render, **Then** no inline script/style violates the policy (Alpine.js directives per Hyvä's CSP-compatible pattern)

## Technical Notes

- Hyvä conventions: Tailwind utility classes + Alpine.js for interactivity; ViewModels over blocks — templates receive data exclusively from `ProposalList` and `ProposalView` ViewModels injected via layout XML `arguments`
- ViewModels read through the shared service contracts / `mine` read path from unit 002 (customer session → own proposals only); ownership is validated server-side in the service layer — the ViewModel never widens access
- Layout XML: `customer_account` handle for the navigation link (`Magento\Customer\Block\Account\SortLinkInterface` pattern), plus list and detail page handles under the module's frontend route
- Status badges are presentational mappings of the stored status (plus read-time-derived expiry from FR-10) — no state computation in the frontend
- Detail view's locked indicators are purely visual; enforcement remains `CartLockGuard` server-side (FR-7)
- PHP per project standards: strict types, PSR-12, constructor injection, PHPDoc

## Dependencies

### Requires
- 001-hyva-module-skeleton (module + Tailwind registration)

### Enables
- 003-enable-controller (detail view hosts the enable button/form)
- 004-locked-cart-ux (lock banner links back to this detail view)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Proposal whose `expires_at` passed but cron has not run yet | Read-time expiry derivation shows an "Expired" badge; no enable affordance presented |
| Customer manipulates the detail-view URL to another customer's proposal ID | Service-layer ownership check denies; page renders not-found/denied without leaking data |
| Proposal with zero items or only fees | Detail view renders totals/fees section without errors; empty items area handled gracefully |
| Very long proposal name or customer PO reference | Escaped and truncated/wrapped via Tailwind classes; no layout breakage or XSS |

## Out of Scope

- Enable action itself (story 003) and locked-cart UX (story 004)
- Luma fallback theme, admin UI, guest access
- Any lifecycle/business logic — statuses come from the server (units 002/003/004)
- Pagination/filtering beyond a simple list (not required by FR-16)
