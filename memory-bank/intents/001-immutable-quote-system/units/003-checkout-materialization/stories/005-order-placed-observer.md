---
id: 005-order-placed-observer
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 008-checkout-materialization
implemented: true
depends_on: []
---

# Story: 005-order-placed-observer

## User Story

**As a** sales representative tracking negotiated quotes
**I want** the proposal to transition to `ordered` with the order reference recorded the moment the customer places the order
**So that** the proposal lifecycle closes automatically and the resulting order is traceable back to the negotiated proposal

## Acceptance Criteria

- [ ] **Given** a customer completes standard checkout on a materialized (locked) quote, **When** the order is placed, **Then** an integration test proves the order totals match the proposal (negotiated prices and fees survive order conversion exactly)
- [ ] **Given** an order is placed from a materialized quote, **When** the observer fires, **Then** the proposal transitions `activated → ordered` exclusively via the `StateMachine`, the `order_id` is stored on the proposal, and `salesproposal_ordered` is dispatched (with the transition audited per FR-15)
- [ ] **Given** an order is placed from a materialized quote, **When** the quote becomes inactive after order placement, **Then** the lock releases naturally — no explicit unlock step exists or is needed
- [ ] **Given** an order is placed from a regular (non-materialized) quote, **When** the observer fires, **Then** it identifies the quote as unlinked (no proposal with that `materialized_quote_id`) and does nothing — zero side effects on normal checkout
- [ ] **Given** the observer handles a materialized quote's order, **When** the event payload is dispatched, **Then** `salesproposal_ordered` carries a typed payload object (no raw arrays) per FR-14, exactly once

## Acceptance Criteria (added — ADR-012)

- [ ] **Given** an order placed from a proposal, **When** it is read through `OrderRepositoryInterface`, **Then** it carries `extension_attributes.sales_proposal_id` and `extension_attributes.sales_proposal` — the order can name the offer it came from, with NO column added to `sales_order` (ADR-013). A list of 50 orders costs ONE proposal query, not 50
- [ ] **Given** an ordinary order that was never negotiated, **When** it is read, **Then** neither attribute is set (not set to empty values)
- [ ] **Given** a proposal in `ordered` status, **When** `ProposalRepository::delete()` or `deleteById()` is called, **Then** it is REFUSED. The order's grand total contains the proposal's fee, and the fee LINE on the order is rendered from the proposal via the `order_id` linkage (no column was added to `sales_order` — ADR-002/ADR-012). Delete the proposal and the order keeps a charge its display can no longer explain.
- [ ] **Given** an order placed from a materialized quote in a store with tax, **When** the order totals are inspected, **Then** `base_subtotal + fee` equals the proposal total and `base_grand_total` additionally carries tax and shipping — the fee reached the order through `fieldset.xml`'s quote → order copy of `base_grand_total`, with no core-table change

## Technical Notes

- Observe `checkout_submit_all_after` or `sales_order_place_after` (per unit brief); the observer must resolve the proposal by the quote's ID against `materialized_quote_id` — indexed, request-cached lookup consistent with the guard's lookup path
- Status change only via the unit 001 `StateMachine` (`activated → ordered`); the observer never writes the status field; event dispatch + audit record ride on the transition
- `order_id` persisted via the proposal repository (unit 001) — no direct SQL, no writes to core sales tables
- Fast exit for non-materialized quotes: the vast majority of orders are unrelated; the lookup must be cheap (≤1 indexed query, request-cached per performance NFR)
- No re-implementation of order conversion or totals — checkout remains fully native; this story only observes and closes the lifecycle
- Observer must be resilient in ordering context: throw only where failing the transition is acceptable; use domain-specific exceptions with chained causes; PSR-3 operational logging with context arrays

## Dependencies

### Requires
- None (within this unit; at runtime an order can only be placed from a quote built by 001 and verified by 003)

### Enables
- None (closes the proposal lifecycle for this unit)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Order placed from a quote with no linked proposal | Observer is a no-op; standard checkout unaffected |
| Observer fires but proposal is not in `activated` status (e.g. already `ordered` after a duplicate event delivery) | `StateMachine` rejects the illegal transition with `InvalidTransitionException`; no duplicate `salesproposal_ordered`, no corrupted state; anomaly logged |
| Multi-shipment / multi-order submit event shape (`checkout_submit_all_after` payload variance) | Observer reads the order(s) defensively from the event payload; Multishipping itself is documented out of scope intent-wide |
| Order placement fails after payment step (no order created) | No event fires for a completed order → proposal stays `activated`, cart stays locked and active for retry |

## Out of Scope

- Order-status webhooks, credit memo / cancellation flows reopening a proposal — lifecycle ends at `ordered`
- Guard enforcement during checkout (unit 004) — payment operations are never intercepted
- Customer notifications on order placement (excluded intent-wide)
- REST/API exposure of the ordered state (unit 002 reads it via the repository)
