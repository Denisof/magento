---
id: 007-payment-retry-window
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-14T14:00:00Z'
assigned_bolt: 024-cart-lock-guard
implemented: true
depends_on:
  - 001-cart-lock-guard-service
  - 003-blocked-attempt-events-audit
---

# Story: 007-payment-retry-window

## Context: the confirmed defect this story fixes (B-1)

Verified chain (see `units/008-active-cart-resolution/design-comparison.md`):

1. An order is placed from the proposal cart. `checkout_submit_all_after` fires,
   `OrderPlacedObserver` transitions `enabled → ordered` (terminal) and stamps
   `order_id`.
2. Payment then fails or the customer cancels at a redirect gateway. Core's
   `Checkout\Session::restoreQuote()` reactivates the materialized quote
   (`setIsActive(1)`) so the customer can retry — standard Magento behavior the
   module must coexist with, not fight.
3. The negotiated cart is the active cart again, but `CartLockGuard` locks only
   `enabled` and `accepted` (`Model/CartLockGuard.php:72`) — the proposal is
   `ordered`, so the composition is fully mutable during the retry window
   (a storefront qty change also wipes `custom_price`, corrupting the negotiated
   money).
4. On the retried placement, the observer's `ordered → ordered` transition is
   refused by the state machine and swallowed (correctly — it must never throw
   over a successful purchase), so the second, real order is never linked:
   `order_id` keeps pointing at the dead first order and the audit trail is wrong.

The module handles neither `restore_quote` nor order cancellation; nothing
compensates.

## User Story

**As a** customer whose payment failed on a proposal order
**I want** to retry checkout on the same cart with the negotiated composition still fixed, and the proposal to end up linked to the order that actually succeeded
**So that** price integrity and the audit trail survive the payment-retry flow

## Acceptance Criteria

- [ ] **Given** an `ordered` proposal whose materialized quote has been reactivated by `restoreQuote()`, **When** any guarded operation (item add/remove, qty change, coupon, merge, admin sidebar) targets that quote, **Then** it is refused with `ProposalLockedException`, audited as a blocked action, and the message does not mislead (retrying checkout is presented as the way forward)
- [ ] **Given** the same restored cart, **When** the customer walks checkout again (shipping information, payment information, place order), **Then** every step succeeds — checkout operations remain un-intercepted — and the negotiated line prices survive to the new order unchanged
- [ ] **Given** the retried placement succeeds with a new order id, **When** `OrderPlacedObserver` processes it, **Then** the proposal's `order_id` is re-linked to the new order, an audit line records the re-link (who/what/when/old order id/new order id), and `salesproposal_ordered` is dispatched again with the new order id in the payload
- [ ] **Given** an at-least-once event replay delivering the SAME order id for an already-`ordered` proposal, **When** the observer processes it, **Then** it is a silent idempotent no-op — no error log (today it logs an error), no second audit line, no second event
- [ ] **Given** a normally completed proposal order (quote consumed, never restored), **When** no operation ever targets the inactive quote, **Then** nothing observable changes — the lock-set extension is inert for the common case
- [ ] **Given** the storefront on a restored-`ordered` cart, **When** the cart page renders, **Then** the locked-cart UX (banner, disabled controls, minicart badge) treats it as locked exactly like an `enabled` cart (`SalesProposalUi` `CartLockStatus`/`IsCartLocked` follow the guard's answer, not their own status list)
- [ ] **Given** the full defect chain as an integration test (enable → place order → `restoreQuote()` → attempt mutation → retry checkout → assert re-link), **When** the suite runs, **Then** it passes against the real quote engine and would have failed before this story

## Technical Notes

- **Guard**: extend the locked set in `Model/CartLockGuard.php` from
  `[STATUS_ENABLED, STATUS_ACCEPTED]` to include `STATUS_ORDERED`. No
  quote-activeness condition is needed: the guard only runs when an operation
  targets the quote, and operations only reach active carts — for the common
  consumed-quote case the extension is dead code by construction, which is the
  safety argument. Document this reasoning at the constant, and amend ADR-015's
  "the lock releases with the transaction" claim (it releases only when the quote
  is never restored).
- **Message**: the `match` in `CartLockGuard::message()` may reuse the existing
  operation phrasing; if a distinct `ordered` variant is added, keep the
  actionable structure (what happened, what to do next: complete the retry or
  contact the sales representative).
- **Observer re-link path**: keep the state machine the sole status writer — a
  re-link is NOT a transition. Add a narrow, dedicated path (either
  `StateMachine::restampOrder(ProposalInterface, int $orderId, TransitionContext)`
  or a small `OrderRelink` service the observer calls when
  `getStatus() === ordered`): validate the order's `quote_id` equals
  `materialized_quote_id`, no-op on identical order id, otherwise persist the new
  `order_id`, write the audit record, dispatch `salesproposal_ordered` with the
  new payload. Cause-chain everything; never throw out of the observer.
- **No `restore_quote` observer**: deliberately not needed once the lock is
  status-derived and covers `ordered` — the module keeps zero knowledge of core's
  retry mechanics. Record this as the considered-and-rejected alternative.
- **Frontend**: verify `SalesProposalUi/Model/CartLockStatus` derives "locked"
  from the guard/linkage rather than a hardcoded status list; fix it if it
  duplicates the status set (cross-cutting decision must stay in ONE service —
  project standard).
- **Out-of-scope, documented**: order *cancellation* does not reopen the proposal
  (`ordered` stays terminal; a cancelled proposal order requires a new proposal).
  Goes to ARCHITECTURE.md §8 as a known limitation.

## Dependencies

### Requires
- 001-cart-lock-guard-service (the guard and its decision table)
- 003-blocked-attempt-events-audit (audit path for blocked actions)

### Enables
- Nothing downstream; closes defect B-1.

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Multishipping retry producing several orders from one quote | Observer loop re-links to each in event order; last one wins; every re-link audited |
| Replayed `checkout_submit_all_after` with the same order id | Silent idempotent no-op (see AC); today's error log for this case is removed |
| Restored cart then abandoned (no retry) | Cart stays locked indefinitely; cron may eventually delete the inactive-again quote — same lifecycle as any consumed quote |
| Order from a quote belonging to no proposal | Untouched fast path — negative identity-map lookup, exactly as today |
| Retry attempted after the proposal's `expires_at` passed | Retry still completes: expiry gates *enabling*, never an already-placed order's payment retry (ADR-012 boundary) |

## Out of Scope

- Order-cancellation lifecycle (documented limitation)
- Any change to routes, schema, statuses, or API contracts
- Unit 008's read-interception refactor (rejected — see design-comparison.md)
