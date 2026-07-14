---
id: 024-cart-lock-guard
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 007-payment-retry-window
created: '2026-07-14T14:30:00Z'
started: '2026-07-14T14:40:00Z'
completed: '2026-07-14T00:09:33Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-14T14:45:00Z'
    artifact: none — the story's own technical notes served as the plan
  - name: implement
    completed: '2026-07-14T15:30:00Z'
    artifact: LOCKED_STATUSES + ordered, OrderRelinker, observer branch, Ui mirror, ADR-015 second amendment
  - name: test
    completed: '2026-07-14T15:50:00Z'
    artifact: fail-first PROVEN by stash A/B (pre-bolt code fails the E2E at the open retry window); 507+58 unit, 158/158 integration incl. PaymentRetryWindowTest, PHPCS clean
requires_bolts:
  - 008-checkout-materialization
  - 010-cart-lock-guard
  - 011-cart-lock-guard
enables_bolts: []
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 3
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 007-payment-retry-window
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 024-cart-lock-guard

## Overview

Closes confirmed defect **B-1** (the payment-retry window): core's
`Checkout\Session::restoreQuote()` reactivates a proposal's materialized quote
after a failed payment, but the guard locks only `enabled`/`accepted` — so during
the retry the negotiated composition is mutable, and the retried order is never
linked because the observer's `ordered → ordered` transition is refused and
swallowed.

Full defect chain, evidence, and the design decision trail:
`memory-bank/intents/001-immutable-quote-system/units/008-active-cart-resolution/design-comparison.md`
(unit 008 itself is **rejected** — do not implement anything from it; this bolt is
the orthogonal fix it recommended).

## Scope

Single story: `007-payment-retry-window` (unit 004). In brief:

1. `CartLockGuard` locked set gains `STATUS_ORDERED` (inert for consumed quotes by
   construction — operations only reach active carts).
2. A narrow, audited re-link path in/next to the state machine: an already-`ordered`
   proposal receiving a NEW order from its own materialized quote gets `order_id`
   re-stamped, one audit line, and a `salesproposal_ordered` re-dispatch; the SAME
   order id replayed is a silent idempotent no-op (removes today's spurious error
   log).
3. `SalesProposalUi` `CartLockStatus`/`IsCartLocked` must follow the guard's
   answer, not a duplicated status list.
4. Amend ADR-015's "the lock releases with the transaction" note.
5. End-to-end integration test of the chain: enable → place order →
   `restoreQuote()` → mutation blocked → checkout retry succeeds → new order
   re-linked. Must fail before the change, pass after.

## Constraints

- State machine stays the sole status writer — a re-link is not a transition.
- No `restore_quote` observer (considered and rejected: the status-derived lock
  makes the module independent of core's retry mechanics).
- No changes to routes, schema, statuses, or API contracts.
- ARCHITECTURE.md §4/§5/§8.10 and API_DOCUMENTATION.md already describe the
  post-fix behavior — this bolt makes the code match the published docs.
- Project standards apply in full: strict types, PSR-12, exception chaining,
  tests in the same commit, conventional commits on
  `feature/immutable-quote-system`.
