---
id: 004-address-and-shipping-seams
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

# Story: 004-address-and-shipping-seams

## User Story

**As a** customer checking out an activated proposal cart
**I want** billing-address and shipping-information writes on the locked cart to be refused while payment operations pass untouched
**So that** the fixed address/shipping data behind the negotiated totals cannot be altered, yet I can still complete checkout and place the order

## Acceptance Criteria

- [ ] **Given** a materialized (locked) quote, **When** `BillingAddressManagementInterface::assign()` is called, **Then** `ProposalLockedException` is thrown before core code runs and the billing address is unchanged
- [ ] **Given** a materialized (locked) quote, **When** `ShippingInformationManagementInterface::saveAddressInformation()` is called, **Then** `ProposalLockedException` is thrown and shipping address/method remain unchanged
- [ ] **Given** a normal (unlocked) quote, **When** either plugged method is called, **Then** the operation completes exactly as core Magento would perform it (integration test per seam)
- [ ] **Given** a materialized (locked) quote proceeding through checkout, **When** payment-information and order-placement operations run, **Then** no guard interception occurs on the payment path — checkout completes (payment operations are NEVER intercepted, per FR-7)
- [ ] **Given** a blocked attempt on either seam, **When** the guard throws, **Then** the block is audited and `salesproposal_modification_blocked` is dispatched via the story 003 wiring

## SCOPE REVERSED (ADR-012, 2026-07-12) — these seams are ALLOWED, not blocked

The original scope blocked `ShippingInformationManagementInterface::saveAddressInformation` and
`BillingAddressManagementInterface::assign`. Those ARE the checkout: the first backs
`POST /V1/carts/mine/shipping-information` (shipping address + carrier), the second the payment step.
Blocking them means the customer accepts the offer and can never pay for it — FR-9 becomes
unachievable and the lock prevents the purchase it exists to enable.

**Immutability is about the offer, not the transaction.** This story's deliverable is therefore the
opposite of what it said:

- [ ] **Given** a materialized (locked) quote, **When** the customer saves shipping information, selects a carrier, assigns a billing address and places the order, **Then** every step SUCCEEDS — a checkout that cannot complete is a failure of FR-7, not a success
- [ ] **Given** those same operations, **When** they run, **Then** no negotiated price changes: `quote_item.base_price` is unchanged after each step (custom_price survives address and carrier selection)
- [ ] **Given** the guard, **When** its seam list is reviewed, **Then** it blocks only what changes the OFFER (items/qty, coupons, cart merge, admin item edits) — the address and payment seams are deliberately absent, and this story's tests are what stop them being "hardened" back in

## Technical Notes

- Each plugin is stateless, ≤3 lines, delegating to `CartLockGuard::assertMutable($quote, $operation)` with a seam-specific operation label — no inlined lock decision
- Before-plugins preferred: refuse before core mutates anything
- Plugin targets are the service contracts (`Magento\Quote\Api\BillingAddressManagementInterface`, `Magento\Checkout\Api\ShippingInformationManagementInterface`); plugins never mutate `$subject` and never plug same-module classes
- `ProposalLockedException` extends the `LocalizedException` family, satisfying the plugged methods' declared `@throws`
- Deliberate non-goal baked into the seam list: no plugin on `PaymentInformationManagementInterface` or any order-placement method — the lock must release naturally at order placement (FR-9), and blocking payment would deadlock checkout on the locked cart
- Checkout presents addresses/shipping from the fixed materialized data (FR-9); this story only enforces that writes to that data are refused
- GraphQL checkout mutations and Multishipping are documented out of scope (extension path in ARCHITECTURE.md)

## Dependencies

### Requires
- 001-cart-lock-guard-service (guard service + exception)
- 003-blocked-attempt-events-audit (block observability wiring, same bolt chain)

### Enables
- Unit 007 locked-cart checkout UX (fixed address/shipping presentation over enforced data)
- FR-9 checkout completion on a locked cart (payment path proven unblocked)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `saveAddressInformation()` re-submitting the exact address/method already on the locked quote | Still blocked — seams refuse any write attempt on a locked quote without diffing payloads |
| Payment step internally triggers a totals recollection on the locked quote | Not intercepted — the guard covers the declared mutation seams only; `collectTotals()` and payment operations pass |
| `assign()` called on a locked virtual-product quote (billing-only flow) | Blocked identically; seam behavior does not depend on quote shipping requirements |
| Locked quote hit via REST checkout endpoints vs. Luma/Hyvä frontend calling the same contracts | Both intercepted identically — plugins sit on the service contracts, not on controllers |

## Out of Scope

- Payment operation interception of any kind (explicitly forbidden — checkout must complete)
- Item/coupon seams (story 002); login merge (story 005); admin order create (story 006)
- Order placement transition `activated → ordered` (FR-9, other unit)
- GraphQL cart/checkout mutations and Multishipping (documented bypasses)
- Frontend rendering of fixed address/shipping steps (unit 007)
