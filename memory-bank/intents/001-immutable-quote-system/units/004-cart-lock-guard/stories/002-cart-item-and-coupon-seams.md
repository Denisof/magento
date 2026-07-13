---
id: 002-cart-item-and-coupon-seams
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 010-cart-lock-guard
implemented: true
depends_on: [001-cart-lock-guard-service]
---

# Story: 002-cart-item-and-coupon-seams

## User Story

**As a** customer with an activated proposal cart
**I want** item, quantity, and coupon changes on the locked cart to be refused
**So that** the negotiated prices cannot be altered — directly, or indirectly via core `Quote\Item\Updater` silently wiping `custom_price` on a qty update

## Acceptance Criteria

- [ ] **Given** a materialized (locked) quote, **When** `CartItemRepositoryInterface::save()` is called to add or update an item/qty, **Then** `ProposalLockedException` is thrown before the core method runs and the item is unchanged
- [ ] **Given** a materialized (locked) quote, **When** `CartItemRepositoryInterface::deleteById()` is called, **Then** `ProposalLockedException` is thrown and the item remains in the cart
- [ ] **Given** a materialized (locked) quote, **When** `CouponManagementInterface::set()` or `remove()` is called, **Then** `ProposalLockedException` is thrown and no coupon state changes
- [ ] **Given** a normal (unlocked) quote, **When** any of the four plugged methods is called, **Then** the operation completes exactly as core Magento would perform it (integration test per seam)
- [ ] **Given** a blocked attempt on any of these seams, **When** the guard throws, **Then** the block is audited and `salesproposal_modification_blocked` is dispatched via the story 003 wiring (per FR-7 acceptance criteria)
- [ ] **(Added at the bolt-010 design gate — the seam FR-7 forgot.)** **Given** a materialized (locked) quote, **When** the STOREFRONT cart page mutates items — `Checkout\Model\Cart::addProduct/addProductsByIds/updateItems/updateItem/removeItem`, or the `Checkout\Controller\Cart\UpdateItemQty` controller that sets qty on the session quote item directly — **Then** `ProposalLockedException` is thrown before the mutation. The storefront plane bypasses `CartItemRepositoryInterface` entirely; without these seams any logged-in customer could change qty from the cart page and `Quote\Item\Updater` would wipe the negotiated `custom_price` (FR-16: enforcement is server-side)
- [ ] **Given** an ordinary (unlocked) cart on the storefront, **When** the same storefront paths run, **Then** behavior is exactly core's (the plugins add one cached lookup and step aside)

## Technical Notes

- Each plugin is stateless, ≤3 lines, delegating: resolve the quote ID, call `CartLockGuard::assertMutable($quoteId, $operation)` with a seam-specific operation label, done — no inlined lock logic (cross-cutting decision lives in the guard only). The guard takes the ID, not a loaded `CartInterface`: the coupon and delete seams only receive `$cartId`, and loading a full quote just to read its id back would cost an extra query per guarded call (amended at the bolt-010 design gate; the `@api` interface had no consumers yet)
- Before-plugins preferred: the mutation must be refused before core code runs
- Plugins never mutate `$subject`, never plug classes of the module itself, and target the service contracts (`Magento\Quote\Api\CartItemRepositoryInterface`, `Magento\Quote\Api\CouponManagementInterface`) so REST and internal callers are both covered
- The item seam is load-bearing for price integrity beyond immutability: core `Magento\Quote\Model\Quote\Item\Updater` silently wipes `custom_price` on qty updates, so an uncovered qty change would destroy the negotiated price even if nothing else broke
- `ProposalLockedException` extends the `LocalizedException` family, keeping the plugged methods' declared `@throws` contracts intact
- Payment operations are never intercepted — checkout on the locked cart must complete
- GraphQL cart mutations and Multishipping are documented out of scope (extension path in ARCHITECTURE.md)

## Dependencies

### Requires
- 001-cart-lock-guard-service (guard service + exception)

### Enables
- 003-blocked-attempt-events-audit (first seams whose blocks are observed)
- Unit 007 locked-cart UX (guard errors surfaced on these operations)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `CartItemRepositoryInterface::save()` on a locked quote with unchanged qty (no-op update) | Still blocked — the seam does not inspect payload deltas; any write attempt on a locked quote throws |
| `CouponManagementInterface::remove()` on a locked quote that has no coupon | Blocked with `ProposalLockedException` before core evaluates coupon state — the lock decision precedes core validation |
| `deleteById()` with a cart ID that does not exist | Core's own `NoSuchEntityException` behavior preserved for unlocked flow; the plugin must not mask core errors for normal quotes |
| Locked quote mutated via REST vs. internal PHP call to the same contract | Both paths intercepted identically — plugins sit on the service contract interface, not on a controller |

## Out of Scope

- Guard decision logic and exception class (story 001)
- Event dispatch / audit-line implementation (story 003 — this story only requires blocks to flow through it)
- Address and shipping seams (story 004); login merge (story 005); admin order create (story 006)
- GraphQL cart mutations and Multishipping (documented bypasses)
- SalesRule / cart price rule exclusion (FR-8, other unit)
