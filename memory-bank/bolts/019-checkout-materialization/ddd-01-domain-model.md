---
stage: model
bolt: 019-checkout-materialization
created: 2026-07-13T18:20:00Z
---

## Static Model: checkout-materialization (revision 2 — cart-focus operations)

Bolt 018 gave the aggregate the split lifecycle and the legal edges. This bolt models the
three CUSTOMER OPERATIONS that walk those edges, each an atomic, audited unit of work:

```text
enable(open proposal)      : demote-other? → materialize → verify → open→enabled
enable(accepted proposal)  : demote-other? → switch-back | re-materialize → accepted→enabled
disable(enabled proposal)  : enabled→accepted → park cart → restore ordinary cart
```

### Domain Operations

- **Enable — first time** (`open → enabled`): unchanged bolt-007 sequence (preflight
  gates outside the transaction; deactivate-kept, build, link, verify inside) with TWO
  revision-2 additions inside the same transaction, in order: (1) the customer's other
  `enabled` proposal, if any, transitions `enabled → accepted` FIRST (auto-demotion:
  `salesproposal_disabled`, `auto_demoted=true`, superseded-by = this proposal); (2) the
  enabling transition dispatches `salesproposal_enabled` with `source_status=open`.
  Terms: `accept_terms=true` required, `terms_accepted_at` recorded once — unchanged.

- **Enable — re-enable** (`accepted → enabled`): the bolt-008 convergence (switch-back
  when the kept cart exists; re-materialize when Magento's cleanup deleted it — ADR-013)
  STOPS being status-silent: both paths end in the real `accepted → enabled` transition
  (`salesproposal_enabled`, `source_status=accepted`) inside the same transaction as the
  cart move, preceded by the same auto-demotion step. Terms: NOT required, NOT re-recorded
  — `accept_terms` is ignored on this path; `terms_accepted_at` and `enabled_at` are never
  touched (bolt-018 machine guarantees the stamps).

- **Enable — already enabled**: service-level idempotent no-op (ADR-008 unchanged): no
  transition, no event, no cart churn; the answer is the current materialized cart.

- **Disable** (`enabled → accepted`, NEW — FR-17): one transaction:
  (1) `enabled → accepted` through the StateMachine (`salesproposal_disabled`,
  `auto_demoted=false`); (2) the materialized cart is deactivated and KEPT — linkage
  untouched, still locked by ADR-015-as-amended; (3) the customer's **most recent ordinary
  kept cart** is re-activated, or a fresh empty cart is created when none survives.
  Disable NEVER implicitly re-enables another proposal. Refusal: a proposal not in
  `enabled` → domain validation error `proposal_not_enabled` (400 at the edge, ADR-011),
  no state change, audited as a blocked action.

### Invariants (operation-level; aggregate invariants are bolt 018's)

1. **Single-enabled**: after ANY of the three operations commits, the customer has at most
   one `enabled` proposal — enforced by demote-then-enable inside one transaction, with a
   row-level lock on the customer's proposals (`SELECT … FOR UPDATE` in the resource
   layer) so two concurrent enables serialize: one wins, the loser sees the new state.
2. **Never cartless**: every failure path leaves the customer with the active cart they
   started with (rollback restores demotion, deactivation, and linkage — bolt-007's
   `onRollback` identity-map hygiene extends to the demoted proposal).
3. **Exactly one active cart**: the cart moves are `is_active` flips through
   `CartRepositoryInterface` inside the operation's transaction; no path creates a second
   active quote (Magento's one-active-per-customer semantics preserved by
   deactivate-before-activate ordering).
4. **The offer never changes**: no operation touches items, prices, or fees; disable and
   switch-back are focus moves only; re-materialization re-verifies byte-identity
   (bolt-007/008 machinery, unchanged).

### Value Objects / Concepts

- **Ordinary kept cart**: the latest inactive quote of the customer for which the
  repository's `getByQuoteId()` answers null — i.e. NOT any proposal's materialized cart
  (not just this one's). Decided by the linkage lookup (single source of lock truth),
  never by a status heuristic. Selection: newest by `updated_at`; TOCTOU-guarded — the
  candidate is re-checked inside the transaction (CleanExpiredQuotes may delete it
  between lookup and activation; fall through to the fresh-cart path).
- **Demotion context**: `TransitionContext` metadata (`auto_demoted`,
  `superseded_by_proposal_id`) — built by the materializer, consumed by the machine's
  payload factory (bolt 018).

### Domain Services (who owns what)

- **ProposalManagementInterface** (contract, `SalesProposalApi`): gains
  `disable(int $proposalId): ProposalInterface`. Ownership validation in the service
  layer (customer plane), actor resolved internally (ADR-010 — no actor parameter).
- **ProposalMaterializer**: still owns ORDER and TRANSACTION for all enable paths; gains
  the demotion pre-step and the closing transition on the re-enable paths.
- **CartSwitcher**: gains the inverse move — `resumeOrdinaryCart(customerId)`: find
  ordinary kept cart → reactivate via repository save (totals re-collect), else
  `createEmptyCartForCustomer`. Stays the single home of "which cart is active".
- **StateMachine**: untouched — bolt 018 delivered every edge and payload this bolt needs.

### Domain Events (choreography per operation)

| Operation | Events, in dispatch order |
|---|---|
| enable(open), other enabled exists | `salesproposal_disabled` (auto) → `salesproposal_enabled` (source=open) |
| enable(accepted), other enabled exists | `salesproposal_disabled` (auto) → `salesproposal_enabled` (source=accepted) |
| enable(enabled) | none (no-op) |
| disable(enabled) | `salesproposal_disabled` (explicit) |
| disable(non-enabled) | none; blocked action audited via the audit logger (not an event — nothing transitioned) |

All dispatches remain inside the operation's outer transaction — the bounded ADR-007
deviation (bolt-007 design gate) now covers up to two events per operation; the exposure
window is still only the final commit.

### Ubiquitous Language (additions)

- **Resume normal shopping**: the customer-facing name of disable.
- **Switch to this proposal**: the customer-facing name of re-enable.
- **Ordinary cart**: any quote that is no proposal's materialized cart.

### Story Coverage

- **006-re-enable-as-transition**: enable paths, demotion, terms gating, no-op, invariant 1.
- **007-disable-resume-shopping**: disable path, ordinary-kept-cart rule, invariants 2–3,
  `proposal_not_enabled` refusal.
