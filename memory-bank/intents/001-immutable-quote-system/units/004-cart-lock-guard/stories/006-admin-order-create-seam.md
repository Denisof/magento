---
id: 006-admin-order-create-seam
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 011-cart-lock-guard
implemented: true
depends_on: [001-cart-lock-guard-service]
---

# Story: 006-admin-order-create-seam

## User Story

**As a** store operator relying on negotiated proposal prices
**I want** the admin "Create New Order" path to be unable to mutate a customer's locked active quote
**So that** an admin user cannot — deliberately or accidentally — edit items, prices, or cart contents of a materialized proposal quote through the backoffice bypass

## Acceptance Criteria

- [ ] **Given** a customer whose active quote is a materialized (locked) quote, **When** an admin opens "Create New Order" for that customer and the `AdminOrder\Create` path attempts to mutate that locked active quote, **Then** the mutation is blocked with `ProposalLockedException` and the locked quote's items, prices, and totals are unchanged (unit brief success criterion: "Admin cannot mutate a customer's locked active quote via order create")
- [ ] **Given** a customer whose active quote is a normal (unlocked) quote, **When** an admin uses "Create New Order" for that customer, **Then** the standard admin order-create flow works unchanged (integration test)
- [ ] **Given** a blocked admin mutation attempt, **When** the guard blocks, **Then** the block is audited (who = admin actor id/type, what, when, IP, result) and `salesproposal_modification_blocked` is dispatched with `actor` identifying the admin user — via the story 003 wiring
- [ ] **Given** the admin seam plugin, **When** it intercepts the `AdminOrder\Create` mutation path, **Then** it is ≤3 lines and delegates the lock decision to `CartLockGuard::assertMutable()` — no admin-specific lock logic anywhere
- [ ] **Given** the `salesproposal_modification_blocked` event for the admin seam, **When** compared with customer-plane blocks, **Then** the same event and audit pipeline is used — no separate admin logging path

## Technical Notes

- Seam target is the `Magento\Sales\Model\AdminOrder\Create` path (per FR-7); the plugin intercepts the point where that flow would mutate the customer's existing active quote, with a before-plugin preferred so the locked quote is never touched
- Plugin is stateless, ≤3 lines, delegates to the guard, never mutates `$subject`, never plugs a same-module class; `ProposalLockedException` extends the `LocalizedException` family for `@throws` compatibility on the plugged method
- Scope is precisely "mutation of the customer's locked ACTIVE quote": creating an order for the customer on a fresh, separate quote is not this story's concern — only the path that loads/edits the customer's current active cart is guarded (do not over-block admin order creation)
- `actor` in the event payload and the audit "who" must carry the admin user identity (consistent with the polymorphic `created_by_type` convention) and the admin request IP
- Seam behavior pinned by integration tests (unit brief external-dependency risk: `AdminOrder\Create` internals are version-sensitive)
- Payment/order-placement operations remain never-intercepted, including in the admin flow

## Dependencies

### Requires
- 001-cart-lock-guard-service (guard service + exception)
- 003-blocked-attempt-events-audit (block observability wiring, same bolt chain)

### Enables
- Complete FR-7 seam coverage (last of the six seams)
- Unit 007 relies on server-side enforcement being airtight regardless of admin actions

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Admin creates a new order for the customer WITHOUT touching the locked active quote (fresh admin quote) | Not blocked — only mutation of the locked active quote is guarded, admin ordering for the customer remains possible |
| Admin order-create session initializes from the customer's locked active quote (e.g. "edit cart" style entry) | Blocked before the locked quote is loaded into a mutable admin session state |
| Customer's proposal transitions to `ordered` (quote inactive) before the admin acts | No lock applies — the quote is no longer the locked active cart; normal admin behavior |
| Admin blocked attempt from a CLI/integration-driven `AdminOrder\Create` usage with no session IP | Block still audited with all five fields; IP explicitly recorded as absent, actor from the acting context |

## Out of Scope

- Blocking admin order creation for the customer in general (only the locked active quote's mutation is blocked)
- Any admin UI (grids, buttons, messaging) — sales plane is API-only per intent assumptions; this is server-side enforcement only
- Admin quote-management features beyond the "Create New Order" mutation path
- Other seams (stories 002, 004, 005) and guard internals (story 001)
- GraphQL and Multishipping (documented bypasses)
