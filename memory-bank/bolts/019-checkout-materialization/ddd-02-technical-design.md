---
stage: design
bolt: 019-checkout-materialization
created: 2026-07-13T18:25:00Z
---

## Technical Design: checkout-materialization (revision 2 — cart-focus operations)

### Architecture Pattern

Same coordinator-plus-collaborators shape bolt 007 established. One new coordinator joins:
disable is NOT materialization, so it does not live in `ProposalMaterializer` — a small
`ProposalDisabler` owns the disable ORDER and TRANSACTION, mirroring the materializer's
posture, and both compose the same `CartSwitcher`/`StateMachine` collaborators.

```text
Presentation   (bolt 020: REST route · bolt 021: controllers)
Application    ProposalManagement.enable — terms gate becomes status-conditional
               ProposalManagement.disable (NEW) — ownership + delegation
Domain         ProposalMaterializer (demotion pre-step, closing transition on re-enable)
               ProposalDisabler (NEW coordinator)
               CartSwitcher (+ resumeOrdinaryCart)     StateMachine (untouched, bolt 018)
Infrastructure ProposalResource (+ row-lock lookup)    ErrorCode (+ PROPOSAL_NOT_ENABLED)
```

### Contracts (`SalesProposalApi`)

1. `ProposalManagementInterface::disable(int $proposalId): ProposalInterface` — returns
   the updated proposal (the REST response body, bolt 020). No actor parameter (ADR-010);
   customer ownership validated inside, exactly as `enable()` does it. `@throws`
   `NoSuchEntityException` (missing/foreign — indistinguishable), `ProposalValidationException`.
2. `enable(int $proposalId, bool $acceptTerms)` — signature unchanged (webapi cannot vary
   the body by state); the gate moves into the implementation.

### Component Design

**`ProposalManagement`**
- `enable()`: `recordTermsAcceptance()` is called ONLY when the proposal's status is
  `open`; on `accepted`/`enabled` the flag is ignored entirely (no read, no write, no
  refusal). The existing "terms required" refusal (`terms_not_accepted`) therefore fires
  only on the first-enable path.
- `disable()`: resolve actor (ADR-010) → ownership check (same mechanism as the `/mine`
  read path) → status gate: not `enabled` ⇒ throw `ProposalValidationException` with NEW
  `ErrorCode::PROPOSAL_NOT_ENABLED`, audited as a refused action through the same
  refusal-audit pattern the service's other validation errors use; no state change →
  otherwise delegate to `ProposalDisabler::disable($proposal)` in ≤3 lines.
  HTTP status for the new code: map it exactly the way the existing wrong-state code on
  enable ("not open") maps today — consistency with the deployed mapper wins; the FR text
  says 400, and if the mapper says otherwise the API doc (bolt 020) states the deployed
  truth. Resolved at implement by reading the mapper, not guessed here.

**`ProposalMaterializer`** — `materialize()` becomes three explicit paths:
- `enabled`: idempotent no-op convergence, NO transition (unchanged behavior: switch-back
  if somehow inactive, re-materialize if the cart vanished — both without events).
- `accepted`: inside ONE transaction: `demoteCurrentlyEnabled()` → switch-back OR
  re-materialize (existing collaborators) → `stateMachine->transition($proposal,
  ENABLED, $context)`. The bolt-018 interim membership branch is deleted.
- `open`: inside the existing transaction: `demoteCurrentlyEnabled()` first, then the
  unchanged build-link-verify-transition sequence.
- `demoteCurrentlyEnabled(int $customerId, int $supersededBy)`: resource-level
  `getEnabledIdForUpdate($customerId)` (below); when found (and ≠ the proposal being
  enabled — impossible by construction, asserted anyway): load via repository,
  `transition(…, ACCEPTED, context with META_AUTO_DEMOTED + META_SUPERSEDED_BY…)`.
- Rollback: `onRollback` additionally invalidates the demoted proposal in the identity
  map (ADR-005 — the DB rollback restored `enabled`, the map must not say `accepted`).

**`ProposalDisabler`** (NEW, `Model/CartFocus/ProposalDisabler`)
```
disable(ProposalInterface $proposal): ProposalInterface
  connection.begin
    saved = stateMachine.transition(proposal, ACCEPTED, context /*explicit: no demotion metadata*/)
    parkMaterializedCart(proposal)        // load by linkage; if alive && active: is_active=0, repo save
    cartSwitcher.resumeOrdinaryCart(customerId)
  commit
  return saved
  // any throw: rollback + identity-map invalidation (same hygiene as materializer) + rethrow as domain exception
```
- A dead materialized link (cleanup ate the cart) is NOT an error on disable: nothing to
  park; the restore still runs (ADR-013 posture — never assume the cart exists).

**`CartSwitcher::resumeOrdinaryCart(int $customerId): CartInterface`**
- Candidate query: quote collection — `customer_id = :id AND is_active = 0`, newest
  `updated_at` first, LIMIT 10 (bounded scan; a customer's kept carts are few).
- Ordinary test per candidate: `proposalRepository->getByQuoteId(id) === null` (identity
  map caches the negatives — ADR-005; no N+1 concern at LIMIT 10).
- Reactivate: reload via `cartRepository->get()` inside the transaction (TOCTOU — the
  cron may have deleted it between query and now; on `NoSuchEntityException` try the next
  candidate), `setIsActive(true)`, `cartRepository->save()` — repository save recollects
  totals; never raw SQL.
- No candidate survives: `cartManagement->createEmptyCartForCustomer($customerId)` and
  return that cart.
- `switchTo()` (existing) is untouched; both moves stay in the one class that owns
  "which cart is active".

**`ProposalResource::getEnabledIdForUpdate(int $customerId): ?int`**
- Direct SQL in the resource model (justified comment — project standard):
  `SELECT entity_id FROM sales_proposal WHERE customer_id = :c AND status = 'enabled'
  FOR UPDATE` — covered by the existing `customer_id+status` index; the row lock is what
  serializes two concurrent enables (domain-model invariant 1). Locking reads belong to
  the resource layer, not the repository contract (no API change).

**`ErrorCode`** — add `PROPOSAL_NOT_ENABLED = 'proposal_not_enabled'` (additive, public
API vocabulary per ADR-011).

### Transaction & Event Summary

One `ResourceConnection` transaction per operation; events dispatch inside it via the
StateMachine (bounded ADR-007 deviation, re-affirmed — worst case two events per enable:
demotion + enablement; final-commit window unchanged). Audit lines ride the events'
observer; the disable-refusal audit uses the service's refusal path (no event — nothing
transitioned).

### Security

- Ownership on `disable` in the service layer (customer plane), identical mechanism to
  the existing `/mine` reads; foreign/missing indistinguishable (`NoSuchEntityException`).
- Actor resolved internally (ADR-010); demotion context carries the SAME actor as the
  enabling action (the customer caused both facts).
- No new ACL resources here (route ACL is bolt 020).

### NFR Implementation

- Demotion lookup: 1 indexed locking read per enable.
- Resume lookup: 1 bounded collection query + ≤10 cached linkage answers + 1 save.
- No new caches; identity-map purge/invalidate rules extended to the demoted row.

### Test Design (Stage 5 preview)

Unit: management terms gate (open requires, accepted ignores, enabled no-ops);
`ProposalDisabler` orchestration incl. wrong-status refusal and rollback; `CartSwitcher`
resume selection (ordinary vs materialized candidates, dead candidate falls through,
empty-cart fallback); materializer demotion pre-step + closing transition + rollback
invalidation.
Integration: (a) full round-trip — enable A on a non-empty ordinary cart, enable B (A
auto-demotes, its event says superseded-by B), disable B (explicit event), original
ordinary cart active again with items/totals intact, re-enable A byte-identical with
`salesproposal_enabled(source=accepted)`; (b) at most one `enabled` per customer after
every step (DB assert); (c) disable with no surviving ordinary cart yields an empty
active cart; (d) disable on `open`/`accepted`/`ordered` → `proposal_not_enabled`, no
state change, audited; (e) failure injected after demotion rolls everything back —
customer keeps their cart, A still `enabled`; (f) `terms_accepted_at`/`enabled_at`
byte-stable across disable/re-enable cycles.
