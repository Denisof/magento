---
id: 004-idempotent-re-enable
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 008-checkout-materialization
implemented: true
depends_on: [001-materializer-quote-build]
---

# Story: 004-idempotent-re-enable

> **⚠️ Revision 2 (2026-07-13) — transition semantics superseded by story
> 006-re-enable-as-transition.** The lifecycle split (`activated` → `enabled` ⇄
> `accepted`) makes re-enable a REAL `accepted → enabled` state-machine transition with
> its own event and audit line; "no transition, no event" below described the old
> single-status model and no longer holds. The cart mechanics this story built —
> switch-back, vanished-cart re-materialization (ADR-013), byte-identical totals,
> single-active-cart determinism — remain the implementation core and stay in force.

## User Story

**As a** registered customer juggling multiple proposals and a regular cart
**I want** re-enabling an already-activated proposal to simply switch its existing materialized cart back to active
**So that** I can switch between quotes freely without ever producing duplicate carts or losing the negotiated quote state

## Acceptance Criteria

- [ ] **Given** a proposal in `activated` status with an existing `materialized_quote_id`, **When** the customer enables it again, **Then** the existing materialized quote is switched back to being the customer's active cart — no new quote is created
- [ ] **Given** a customer whose active cart is a regular cart or another proposal's materialized cart, **When** they re-enable an activated proposal, **Then** the currently active cart is deactivated (kept) and the proposal's existing materialized cart becomes active, deterministically (re-enable idempotency NFR)
- [ ] **Given** an already-activated proposal, **When** enable is called twice in succession (double-enable), **Then** no second quote exists for the proposal, `materialized_quote_id` is unchanged, and the outcome of the second call is identical to the first (integration-tested)
- [ ] **Given** a re-enable of an activated proposal, **When** the switch completes, **Then** the proposal status remains `activated` — no illegal `activated → activated` transition is attempted through the StateMachine and no duplicate activation event fires
- [ ] **Given** the re-enable path, **When** the existing materialized quote is re-activated, **Then** its items, custom prices, and fees are untouched (switch of active flag only — no rebuild, no re-collect drift)

## Acceptance Criteria (CORRECTED — ADR-013, 2026-07-12)

- [ ] **Given** an already-activated proposal whose materialized quote **still exists**, **When** the customer enables it again, **Then** that existing cart is switched back to active — no second quote
- [ ] **Given** an already-activated proposal whose materialized quote **has been deleted** (Magento's `CleanExpiredQuotes` cron removes old quotes on a schedule — "the cart is still there" is NOT an assumption this flow may make), **When** the customer enables it again, **Then** a fresh quote is **re-materialized** and `materialized_quote_id` is relinked. The original wording — "switches the already-materialized cart back to active" — assumed a cart that may no longer exist
- [ ] **Given** either path, **When** it completes, **Then** the proposal is still `activated` (no illegal self-transition — ADR-008) and the negotiated totals verify exactly as on first activation

## Technical Notes

- Branch inside the materializer/enable service: proposal `activated` + `materialized_quote_id` present → active-cart switch path; proposal `open` → full materialization path (story 001)
- Quote activation switch via `CartRepositoryInterface` (load existing quote by `materialized_quote_id`, set active; deactivate the customer's other active cart) — no direct SQL
- Deterministic: given the same proposal and customer state, repeated calls converge on the same single active quote; safe under repeated rapid calls
- Do not route the no-op status through the StateMachine as a transition — the state machine matrix (FR-3) has no `activated → activated` edge; re-enable is a cart-activation concern, not a lifecycle transition
- The existing quote remains under lock (unit 004 guard keys off `materialized_quote_id`); re-enable must not clear or rewrite the linkage
- Never re-implement pricing/totals on the switch path; the quote was verified at first materialization (story 003)

## Dependencies

### Requires
- 001-materializer-quote-build (an existing materialized quote and linkage must exist to switch back to)

### Enables
- 005-order-placed-observer (customer can return to the locked cart and place the order)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Re-enable when the materialized quote is already the active cart | Pure no-op success; no deactivation churn, no duplicate quote, identical result |
| Proposal `activated` but linked quote missing/deleted (data anomaly) | Domain-specific exception with actionable message; no silent re-materialization, no status change |
| Customer switches between two activated proposals repeatedly | Each enable deterministically activates that proposal's own materialized quote; exactly one active cart at any time; carts are kept, never duplicated |
| Re-enable of a proposal whose `expires_at` has since passed | Subject to the same read-time eligibility rules as enable (story 002); refused with actionable error |

## Out of Scope

- First-time materialization of an `open` proposal (story 001-materializer-quote-build)
- Mutation guarding of the re-activated locked cart (unit 004)
- Frontend switch UX / minicart badge (unit 007-proposal-frontend-hyva)
- REST enable endpoint plumbing (unit 002-proposal-management-api)
