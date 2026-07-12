---
id: 001-custom-fee-totals-collector
unit: 005-pricing-extensions
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 006-pricing-extensions
implemented: true
depends_on: []
---

# Story: 001-custom-fee-totals-collector

## User Story

**As a** sales representative composing a proposal with negotiated custom fees
**I want** each proposal fee (label + fixed amount) applied to the materialized quote as a dedicated totals segment collected between subtotal and tax
**So that** the customer sees the agreed fees on the quote and on the resulting order exactly as negotiated

## Acceptance Criteria

- [ ] **Given** a materialized proposal quote whose proposal defines one or more fees (label + fixed amount), **When** `collectTotals()` runs, **Then** a fee total segment appears in the quote totals with the correct label, `amount`, and `base_amount`, positioned between subtotal and tax (sort order declared in `etc/sales.xml`)
- [ ] **Given** a materialized proposal quote with fees, **When** `collectTotals()` is executed repeatedly on the same quote, **Then** the fee amount is identical after every run — the collector is deterministic and idempotent (no double-counting, no drift)
- [ ] **Given** a regular (non-materialized) cart, **When** `collectTotals()` runs, **Then** the collector adds no fee segment and contributes zero to totals
- [ ] **Given** an order is placed from a materialized quote with fees, **When** the order is created, **Then** the fee amount and label persist quote → order and are visible on the order totals (FR-11)
- [ ] **Given** a materialized quote with a fee, **When** the fee-inclusive grand total is compared against the proposal `grand_total` during FR-6 post-flight verification, **Then** the collector's contribution is included in `quote.base_grand_total` so the verification can pass

## Technical Notes

- Collector extends `Magento\Quote\Model\Quote\Address\Total\AbstractTotal`; registered in the module's `etc/sales.xml` with sort order between `subtotal` and `tax`.
- This story covers the fee amount segment only; taxation of the fee is story 002 (associated taxables). Never compute tax here.
- Keyed on `materialized_quote_id` linkage: resolve the proposal via the request-cached `ProposalRepositoryInterface::getByQuoteId()` lookup (unit 001) — at most one indexed query per request, zero overhead for regular carts.
- Idempotency: `collect()` must reset/recompute the segment from the proposal fee snapshot each run — never accumulate onto prior values.
- Quote → order persistence via `fieldset.xml` (or `sales_model_service_quote_submit_before` observer) copying the fee columns; order-side totals rendering for the fee segment.
- Fee amounts are defined in website base currency (proposal snapshot); convert base → display for `amount` via the standard price-currency conversion, mirroring the FR-6 pattern.

## Dependencies

### Requires
- None (within this unit; relies on unit 001 proposal aggregate fee data and `getByQuoteId()`)

### Enables
- 002-fee-tax-integration (associated taxables need the fee segment/collector in place)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Materialized quote whose proposal has zero fees | Collector contributes nothing; no empty fee segment rendered |
| Multiple fees on one proposal | Each fee amount included; segment total = sum of fees; labels preserved for display |
| Repeated `collectTotals()` (e.g. shipping estimation then checkout) | Fee amount unchanged across runs — no accumulation |
| Quote loaded when proposal lookup returns nothing (linkage missing) | Treated as regular cart: no fee segment, no error |

## Out of Scope

- Fee taxation (associated taxables) — story 002-fee-tax-integration
- Fees on ordinary mutable carts — documented scoping assumption (unit brief): fees exist only on materialized proposal quotes
- SalesRule exclusion — story 003-salesrule-exclusion
- Materialization sequence and grand-total verification logic itself (unit 003)
