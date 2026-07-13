---
id: 005-login-merge-guard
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

# Story: 005-login-merge-guard

## User Story

**As a** customer who browsed as a guest and then logs in while my activated proposal cart is my active quote
**I want** the login-time guest-cart merge to be prevented from merging into my locked quote
**So that** guest-cart items and coupons cannot leak into the proposal cart and corrupt its negotiated composition through the merge bypass

## Acceptance Criteria

- [ ] **Given** a customer whose active quote is a materialized (locked) quote and a guest session with cart items, **When** the customer logs in, **Then** the guest cart is NOT merged into the locked quote — the locked quote's items, prices, and totals are byte-identical before and after login (per FR-7: "login with a guest cart does not merge into a locked quote")
- [ ] **Given** a materialized (locked) quote as the merge target, **When** `Quote::merge()` is invoked on it (any code path), **Then** the guard plugin blocks the merge before core merge logic runs
- [ ] **Given** the `load_customer_quote_before` event fires during login for a customer with a locked active quote, **When** the observer runs, **Then** the checkout-session merge path is prevented from mutating the locked quote — the plugin alone is not relied on for the login flow
- [ ] **Given** a customer with a normal (unlocked) active quote and a guest cart, **When** the customer logs in, **Then** the standard core merge behavior proceeds unchanged (integration test)
- [ ] **Given** a blocked merge attempt, **When** the guard blocks, **Then** the block is audited and `salesproposal_modification_blocked` is dispatched via the story 003 wiring

## Technical Notes

- Two coordinated interception points are required (per FR-7 and the unit brief) because the login merge flow can bypass a single seam: a ≤3-line before-plugin on `Magento\Quote\Model\Quote::merge()` (guards the target quote) AND an observer on `load_customer_quote_before` (intercepts the login-time customer-quote load that drives the merge)
- Both delegate the lock decision to `CartLockGuard::assertMutable()` — neither inlines lock logic; the observer's job is flow control at the event seam, the decision stays in the guard
- Plugin is stateless, never mutates `$subject`, does not plug a same-module class (`Quote` is core); before-plugin preferred
- `ProposalLockedException` extends the `LocalizedException` family for `@throws` compatibility on the plugged path
- Behavioral decision for the login flow: the customer must still be able to log in — the merge is prevented, not the login; exact disposition of the guest cart (kept separate/abandoned) follows core behavior when merge is skipped, pinned by the integration test
- This seam is behavior-pinned by integration tests (unit brief external-dependency risk: core merge flow internals may shift between 2.4.x patches)

## Dependencies

### Requires
- 001-cart-lock-guard-service (guard service + exception)
- 003-blocked-attempt-events-audit (block observability wiring, same bolt chain)

### Enables
- Unit 007 post-login locked-cart UX (customer lands on intact proposal cart)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Guest cart is empty at login while customer's active quote is locked | No merge content to protect against, but flow must not error — login succeeds, locked quote untouched |
| Customer's locked quote is inactive (they switched back to a regular cart) and a guest merges into the regular active quote | Merge proceeds normally — only a locked quote as merge target is protected |
| `Quote::merge()` called programmatically (custom code/import), outside the login flow, with a locked target | Plugin still blocks — the plugin covers all `merge()` callers, not just login |
| Locked quote is the merge SOURCE (locked quote merged into another quote) | Target-quote mutation guard applies as specified; the locked source is not mutated by core merge semantics — pinned by integration test rather than assumed |

## Out of Scope

- Guest proposal flows (registered customers only, per intent constraints)
- Active-cart switching / re-enable idempotency (FR-6, materialization unit)
- Item/coupon, address/shipping, and admin seams (stories 002, 004, 006)
- Frontend messaging explaining the skipped merge (unit 007)
- GraphQL customer/cart mutations and Multishipping (documented bypasses)
