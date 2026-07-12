---
stage: model
bolt: 004-proposal-management-api
created: 2026-07-12T09:15:00Z
---

## Static Model: proposal-management-api — the application services (bolt 004)

First bolt of unit 002. Unit 001 built the aggregate, its persistence, and its lifecycle;
this bolt builds the **use cases** that drive them, and the **validation boundary** that
protects them. No REST routes yet (bolt 005) — everything here is reachable and testable
as plain PHP services, which is deliberate: the acceptance criteria demand that validation
live in the service layer, not at the API boundary, so the service must be complete and
correct *before* a route exists to call it.

### Prior decisions in force (decision index)

- **ADR-004** — REST bodies must never bind the aggregate. The client-settable surface is a
  dedicated request contract; `status`, `grand_total`, `created_by_*`, linkage and timestamp
  fields are derived server-side, never accepted. This bolt defines the request contracts
  that make that possible, even though the routes come next bolt.
- **ADR-008** — self-transitions throw. `open()` on an already-open proposal is an error,
  not a no-op; the service does not soften it.
- **ADR-009** — expiry is decided by the predicate. The state machine now enforces it for
  activation, so this service does not need to re-check it — but it must not *contradict* it.
- **ADR-007** — the state machine dispatches the event after commit. This service must not
  duplicate that dispatch for transitions.

### The gap this bolt closes (found while modeling)

`salesproposal_created` has a payload class and an audit-observer subscription — and
**nothing dispatches it.** The StateMachine only fires on *transitions*, and creation is not
a transition: `draft` is the initial state, not a target of a move. So a proposal could be
created today and leave no audit record at all — a hole in FR-15, which requires *every*
significant domain action to be recorded.

Creation is therefore an event the **creating service** owns. `ProposalManagement::create()`
persists the aggregate and then dispatches `salesproposal_created` — after the save, for the
same reason the state machine dispatches after commit (ADR-007): an observer must never hear
about a proposal it cannot load.

This is the one place a service dispatches directly. Every *other* event in the system comes
from the state machine, and this bolt must not add a second exception.

### Application Services

**`ProposalManagement`** — implements the Api contract; the use-case layer.

| Operation | What it does | What it must not do |
|---|---|---|
| `create(request, actor)` | validate → build aggregate in `draft` → snapshot `currency_code` → stamp `created_by` from the **actor**, never the request → persist → dispatch `salesproposal_created` | never accept `status`, `grand_total`, linkage, or `created_by_*` from the caller (ADR-004) |
| `addItems(id, items)` / `removeItem(id, itemId)` | assert `draft` → validate each item → mutate the aggregate → persist (totals recomputed by the repository) | never mutate outside `draft`; never trust a supplied `row_total` |
| `open(id, actor)` | delegate to `StateMachine::transition(…, open)` | never set the status field; never swallow `InvalidTransitionException` |
| `revoke(id, actor)` | delegate to `StateMachine::transition(…, revoked)` | as above |
| `enable(id, acceptTerms)` | **bolt 009** — not in this bolt | — |

The services are thin on purpose. Everything they do is *decide which domain operation
applies* and *hand it trustworthy inputs*. The moment one of them starts computing a total or
setting a status, an invariant has escaped its home.

### The trust boundary (this is the security model of the whole module)

Two facts must never come from the caller, and this service is where that is enforced:

1. **Who is acting.** `created_by_id`/`created_by_type`, and the `TransitionContext` actor,
   are derived from `UserContextInterface` — the authenticated identity behind the token —
   and never from a request field. `TransitionContext::admin()` is a plain factory: nothing
   *below* this layer stops a caller claiming to be `admin:1`, so the audit trail's `who` is
   exactly as trustworthy as this boundary and no more.
2. **What the money is.** Totals are recomputed by the repository (bolt 002) from qty ×
   negotiated price + fees. A client-supplied `grand_total` is not validated — it is ignored.

Everything else the client sends is *input to be validated*, not *state to be trusted*.

### Validation — the rules, and where they live

`CreateRequestValidator` and `ItemRequestValidator` are collaborators, not part of the
service: each is independently testable and each owns one payload shape.

| Rule | `error_code` | HTTP | Boundary |
|---|---|---|---|
| Customer must exist (and belong to the store's website) | `customer_not_found` | 400 | — |
| SKU must exist | `sku_not_found` | 400 | — |
| Product must be `simple` (v1) | `product_type_not_supported` | 400 | configurable/bundle/grouped/virtual/downloadable rejected |
| Qty must be > 0 | `qty_not_positive` | 400 | **qty = 0 rejected** |
| Negotiated price must be ≥ 0 | `price_negative` | 400 | **price = 0 allowed** — a 100% negotiated discount is legal |
| Fee amount must be ≥ 0 | `fee_negative` | 400 | **fee = 0 allowed** |
| `expires_at` must be in the future (UTC) | `expiry_in_past` | 400 | **exactly now = rejected** (strictly future) |
| Items may only change in `draft` | `proposal_not_draft` | **409** | a *conflict*, not bad input |

Two things the table is quietly saying:

- **Zero is a legal price.** A fully-discounted line is a normal outcome of a negotiation, and
  a validator that rejects it would be inventing a business rule nobody asked for. Only
  *negative* is nonsense.
- **`proposal_not_draft` is 409, not 400.** The request was well-formed; the *world* was in
  the wrong state. That distinction is what lets a client tell "you sent me nonsense" from
  "you were too late", and it is why the codes are stable strings rather than prose.

Validation is deterministic: rules are evaluated in a documented order and the **first**
violation is reported. A caller fixing errors one at a time must not see them reshuffle.

### Domain Concepts (additions)

- **Actor**: the authenticated identity behind a call — the only source of `who`.
- **Request contract**: the client-settable subset of a proposal. Not the aggregate (ADR-004).
- **Validation matrix**: the rule → `error_code` → HTTP mapping above; the module's public
  error vocabulary, documented in API_DOCUMENTATION.md and depended on by clients.

### Invariants added by this bolt

1. Creation dispatches `salesproposal_created` exactly once, **after** the aggregate is
   persisted — closing the FR-15 hole.
2. `created_by_*` and every `TransitionContext` actor originate from `UserContextInterface`,
   never from request data.
3. Items and fees change only while `draft`; the attempt is a 409 with `proposal_not_draft`.
4. Every rejection carries a stable `error_code`; no bare `\Exception` ever leaves the service.
5. This service never writes `status` and never computes a total — both belong to unit 001.

### Story Coverage

- ✅ 001-create-proposal-service: create/open/revoke, currency snapshot, actor stamping, the created-event
- ✅ 002-draft-item-management: add/update/remove items, draft-only enforcement
- ✅ 003-service-validation-errors: the validators, the code catalogue, 400 vs 409
