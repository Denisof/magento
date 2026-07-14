---
id: 001-resolution-service-and-repository-seams
unit: 008-active-cart-resolution
intent: 001-immutable-quote-system
story_type: module
status: cancelled
priority: must
created: 2026-07-14T12:30:00Z
assigned_bolt: null
implemented: false
depends_on: []
---

# Story: 001-resolution-service-and-repository-seams

## User Story

**As a** customer with an enabled sales proposal
**I want** every storefront and REST surface to treat the proposal's cart as my current cart — without the module rewriting core activeness flags
**So that** which cart is "mine" has exactly one source of truth: the proposal's status

## Acceptance Criteria

- [ ] **Given** a customer with an `enabled` proposal, **When** any caller invokes `CartRepositoryInterface::getActiveForCustomer($customerId)`, **Then** the proposal's materialized quote is returned even though its `is_active` is 0, and the ordinary (still `is_active = 1`) quote is not
- [ ] **Given** a customer with no `enabled` proposal (none, or only `draft`/`open`/`accepted`/`ordered`/`revoked`/`expired`), **When** `getActiveForCustomer` is invoked, **Then** behavior is byte-identical to core (ordinary active quote, or core's `NoSuchEntityException`)
- [ ] **Given** an `enabled` proposal's materialized quote id, **When** `CartRepositoryInterface::getActive($cartId)` is invoked (the gate used by placeOrder / shipping-information / payment-information), **Then** the quote is returned despite `is_active = 0`
- [ ] **Given** an `accepted` (parked) proposal's materialized quote id, **When** `getActive($cartId)` is invoked, **Then** core's refusal stands unchanged — a parked proposal cart must not be reachable for checkout
- [ ] **Given** any quote id that belongs to no proposal, **When** `getActive` / `getActiveForCustomer` run, **Then** the plugins add no observable behavior and at most one indexed lookup (request-cached thereafter)
- [ ] **Given** two calls within one request, **When** the resolver is consulted twice, **Then** the second answer comes from the request-scope cache (no second query), and the cache resets per `ResetAfterRequestInterface`
- [ ] **Given** the seams are inactive (module disabled), **When** core flows run, **Then** nothing references the resolver — plugins are the only wiring

## Technical Notes

- `ActiveCartResolverInterface` lives in `SalesProposalApi/Api`; implementation in
  `SalesProposal/Model`. Contract: `resolveQuoteId(int $customerId, int $storeId): ?int`
  — non-null only for status `enabled`. Website-scoping mirrors core's shared-store
  semantics (`getSharedStoreIds` is website-wide) so cross-store answers match what
  `getActiveForCustomer($customerId, $sharedStoreIds)` would scope to.
- Lookup rides the existing `SALES_PROPOSAL_CUSTOMER_ID_STATUS` index; cache
  extends the ADR-005 identity-map discipline (negative results cached;
  `_resetState()`); invalidated in-process when the state machine transitions
  enabled/accepted (same request enable→resolve must see the new answer).
- Both plugins are `around` on `Magento\Quote\Api\CartRepositoryInterface` (the API
  interface, not the concrete repository): try the resolver first
  (`getActiveForCustomer`) or catch-and-check (`getActive`); delegate the decision —
  no status logic in the plugin bodies (project standard: cross-cutting decision in
  ONE service).
- `getActive` admission must load via plain `get($cartId)` and verify
  `customer_id`/store scope matches before returning — the seam must not become a
  way to fetch someone else's quote by id (the guard still blocks mutations, but
  read exposure matters too).
- The plugins do not touch `getActiveForCustomer`'s `$sharedStoreIds` contract:
  when the resolver answers, load the quote and verify its store is inside the
  requested shared-store set; on mismatch fall through to core.

## Dependencies

### Requires
- Units 001 (repository/identity map), 003 (materializer link fields) — complete.

### Enables
- 002-materializer-and-disabler-simplification (switch deletion is safe only once
  resolution serves the cart)
- 003-session-login-and-restore-seams
- 004-regression-suite-docs-adr

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Enabled proposal whose materialized quote was deleted by `sales_clean_quotes` | Resolver answers the id; `get()` throws `NoSuchEntityException`; plugin lets that propagate — self-heal is enable-time rebuild (story 002), not resolution-time magic |
| Proposal `enabled` but `expires_at` passed (cron not swept) | Resolution still serves the cart: expiry governs *enabling*, not an already-accepted offer (ADR-012 boundary); no read-time status derivation here |
| Two proposals enabled for one customer (data corruption) | Resolver picks deterministically (lowest entity_id), logs the anomaly operationally — never throws on a read path |
| Guest (customerId 0 / null context) | Resolver never consulted; plugins pass through immediately |
| Admin querying a customer's cart via `getActiveForCustomer` on the sales plane | Same resolution applies — the admin sees what the customer sees |

## Out of Scope

- Session seams (story 003), materializer changes (story 002), GraphQL (deferred
  per unit brief).
