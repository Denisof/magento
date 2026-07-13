---
id: 007-disable-resume-shopping
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: '2026-07-13T15:03:02Z'
assigned_bolt: 019-checkout-materialization
implemented: true
depends_on:
  - 006-re-enable-as-transition
---

# Story: 007-disable-resume-shopping

> **Revision 2 — the missing exit (FR-17).** Until now the only ways out of a locked
> proposal cart were placing the order or enabling another proposal. This story gives
> the customer an explicit door back to normal shopping.

## User Story

**As a** customer whose active cart is a locked proposal cart
**I want** to disable the proposal and get my previous shopping cart back
**So that** I can buy ordinary items now and return to the still-binding offer whenever I choose

## Acceptance Criteria

- [ ] **Given** an `enabled` proposal, **When** the customer calls disable, **Then** the proposal transitions `enabled → accepted` through the StateMachine (`salesproposal_disabled`, `auto_demoted: false`, audited); its materialized cart is deactivated and KEPT (locked, never deleted, `materialized_quote_id` untouched)
- [ ] **Given** the customer had a cart before enabling, **When** disable completes, **Then** their most recent **ordinary** kept cart — the latest inactive quote for which `getByQuoteId()` finds no proposal — is re-activated with items and totals intact (totals re-collected on reactivation, integration-asserted)
- [ ] **Given** no ordinary kept cart exists (first purchase, or `CleanExpiredQuotes` removed it), **When** disable completes, **Then** the customer has a fresh empty active cart
- [ ] **Given** other proposals in `accepted` status, **When** disable runs, **Then** none of them is implicitly re-enabled — resuming a different proposal is always an explicit enable (FR-17)
- [ ] **Given** a proposal that is not `enabled` (`open`, `accepted`, `ordered`, `revoked`, `expired`), **When** disable is called, **Then** the service refuses with `ProposalValidationException` / error code `proposal_not_enabled`, no state changes, and the blocked action is audited
- [ ] **Given** a disable followed by a re-enable, **When** the negotiated cart returns, **Then** it is byte-identical (prices, fees, totals) — round-trip integration test
- [ ] **Given** any failure mid-disable, **When** the transaction rolls back, **Then** the proposal is still `enabled` and its cart still active — the customer is never left cartless

## Technical Notes

- New `ProposalManagementInterface::disable(int $proposalId): void` (contract in `SalesProposalApi`); implementation orchestrates: ownership/status validation → transaction { transition `enabled → accepted` → deactivate materialized cart → restore-or-create active cart } — one `ResourceConnection` transaction, same atomicity posture as materialize
- `CartSwitcher` grows the inverse move: `resumeOrdinaryCart(int $customerId): CartInterface` — lookup latest inactive non-materialized quote (query via quote collection filtered `customer_id`, `is_active=0`, ordered by `updated_at` DESC, cross-checked against `getByQuoteId()` batch negative lookup; index-backed, no N+1), else `cartManagement->createEmptyCartForCustomer()`
- "Ordinary" test MUST use the repository linkage lookup (single source of lock truth) — never a status heuristic
- The kept materialized cart remains locked ONLY IF story 011's guard change lands: the guard checks status set membership `{enabled, accepted}` (today it is `=== STATUS_ACTIVATED` — CartLockGuard.php:65; the original "keys off linkage, not status" assumption was wrong, expert finding 6)
- Guard interplay: disable itself must not trip CartLockGuard — it deactivates via `CartRepositoryInterface::save` on `is_active` only; verify the guard seams do not intercept this internal move (guard operates on item, coupon, address seams only)
- Concurrency (expert findings 3/4): the `enabled → accepted` transition is status-guarded at the row level (state machine validates from stored status; the resource-model save must not blind-write) and the whole disable runs in one transaction, so two concurrent disables resolve as one success + one `proposal_not_enabled`; `resumeOrdinaryCart` must re-check the candidate quote still exists inside the transaction (`CleanExpiredQuotes` TOCTOU — same defensive posture the materializer already has) and reactivate via `cartRepository->save()` (totals re-collection), never raw SQL
- Cross-referenced FRs: FR-17, FR-3, FR-14, FR-15

## Dependencies

### Requires
- 006-re-enable-as-transition (transition machinery, disabled payload); unit 001 story 011

### Enables
- unit 002 story 007 (REST route); unit 007 story 007 (storefront button)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Disable when the previous ordinary cart was itself emptied | It is restored as-is (empty is valid); no special casing |
| Two kept ordinary carts (historical) | Most recent by `updated_at` wins; older ones stay kept |
| Double disable | Second call fails 400 `proposal_not_enabled` (status is already `accepted`), audited, no state change |
| Disable concurrently with checkout submit | Whichever commits first wins; the loser fails on stale state (`ordered` → `proposal_not_enabled`, or disable already parked the cart and checkout fails on inactive quote — never a half-state) |
