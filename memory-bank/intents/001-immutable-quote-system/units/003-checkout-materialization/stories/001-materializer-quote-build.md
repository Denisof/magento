---
id: 001-materializer-quote-build
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 007-checkout-materialization
implemented: true
depends_on: []
---

# Story: 001-materializer-quote-build

## User Story

**As a** registered customer with an `open` proposal
**I want** enabling the proposal to build a native Magento quote carrying my negotiated prices and fees
**So that** I can check out the negotiated quote through standard Magento checkout without any price drift

## Acceptance Criteria

- [ ] **Given** a customer with an active regular cart enables an `open` proposal, **When** `ProposalMaterializer::materialize()` runs, **Then** the current active cart is deactivated (kept, not deleted), a new native quote is created and set active, and the proposal's `materialized_quote_id` links to it
- [ ] **Given** a proposal with negotiated base-currency unit prices and a store whose display currency differs from the base currency, **When** the materializer adds items, **Then** each negotiated base price is converted base → display via `PriceCurrency::convert()` **before** `setCustomPrice()`/`setOriginalCustomPrice()`, and after full `collectTotals()` the integration test proves `quote_item.base_price` equals the negotiated base price
- [ ] **Given** a proposal with custom fees, **When** materialization completes and `collectTotals()` runs, **Then** the fees are applied to the quote and after full `collectTotals()` `quote.base_subtotal + fee segment (base)` equals the proposal `grand_total` (ADR-012; `base_grand_total` legitimately exceeds it by tax + shipping)
- [ ] **Given** materialization succeeds, **When** the sequence completes, **Then** the proposal transitions `open → activated` exclusively via the `StateMachine` (which dispatches `salesproposal_activated` and writes the audit record) — the materializer never sets the status field directly
- [ ] **Given** each proposal item carries qty and sort order, **When** items are added to the quote, **Then** quantities match the proposal and item ordering follows the proposal's sort order

## Technical Notes

- Implements `MaterializerInterface` from the `SalesProposalApi` module (contract owned by unit 001-proposal-domain), wired via di.xml preference
- Quote lifecycle through core service contracts only: `CartManagementInterface` / `CartRepositoryInterface` — never write `quote`/`quote_item` tables directly
- `PriceCurrency::convert()` (`Magento\Framework\Pricing\PriceCurrencyInterface`) for base → display conversion; custom price is set in display currency (verified core behavior), base integrity asserted post-collect
- Never re-implement pricing/tax/totals — Magento remains the checkout engine; the materializer only sets custom prices and lets `collectTotals()` do the rest
- The entire materialization sequence runs inside a DB transaction boundary (rollback behavior specified in story 003-total-verification-rollback)
- Status change only via the unit 001 `StateMachine`; event + audit come with the transition (FR-3/FR-14/FR-15)
- Fee amounts enter totals via the unit 005 fee collector (runtime dependency); this story only writes the fee data onto the quote

## Dependencies

### Requires
- None (within this unit; contract and StateMachine come from unit 001-proposal-domain, fee collector from unit 005-pricing-extensions)

### Enables
- 003-total-verification-rollback (verification wraps this build sequence)
- 004-idempotent-re-enable (re-enable operates on the quote built here)
- 005-order-placed-observer (order is placed from the materialized quote)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Customer has no active cart at enable time | No deactivation step needed; quote is created and activated normally |
| Display currency equals base currency | `PriceCurrency::convert()` is still the single conversion path (rate 1.0); prices land unchanged |
| Proposal has zero fees | Materialization proceeds; grand total equals item totals + tax only |
| Proposal item sort order has gaps/duplicates | Items added in proposal-defined order deterministically; no items dropped |

## Out of Scope

- Pre-flight currency/salability checks (story 002-activation-preflight-checks)
- Post-collect total verification and rollback semantics (story 003-total-verification-rollback)
- Re-enable of an already-activated proposal (story 004-idempotent-re-enable)
- Fee totals collector and SalesRule exclusion implementation (unit 005-pricing-extensions)
- Mutation guarding of the materialized quote (unit 004)
- REST exposure of the enable endpoint (unit 002)
