---
id: 003-salesrule-exclusion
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

# Story: 003-salesrule-exclusion

## User Story

**As a** sales representative who negotiated exact prices on a proposal
**I want** materialized proposal quotes excluded from cart price rule (SalesRule) evaluation
**So that** automatic promotions never stack on negotiated prices and the quote total always equals the agreed proposal total

## Acceptance Criteria

- [ ] **Given** an active site-wide cart price rule (no coupon required), **When** totals are collected on a materialized proposal quote, **Then** no discount is applied and the quote totals equal the proposal total (FR-8)
- [ ] **Given** the same active site-wide cart price rule, **When** totals are collected on a regular (non-materialized) cart, **Then** the discount is applied normally — regular carts are unaffected
- [ ] **Given** a materialized proposal quote, **When** `collectTotals()` runs repeatedly (shipping estimation, checkout steps), **Then** the exclusion holds on every run — no rule ever applies transiently
- [ ] **Given** a materialized proposal quote and a cart rule created or enabled after materialization, **When** totals are collected, **Then** the new rule still does not apply to the materialized quote
- [ ] **Given** a materialized quote proceeds through checkout to order placement, **When** the order is created, **Then** order totals contain no SalesRule discount and match the proposal total

## Technical Notes

- Implementation per unit brief: SalesRule validation plugin or rule-collector short-circuit keyed on the `materialized_quote_id` linkage — the exclusion decision comes from the request-cached `ProposalRepositoryInterface::getByQuoteId()` lookup (unit 001), so regular carts incur no extra queries and no behavior change.
- This story covers automatic rule evaluation only; coupon application on locked quotes is already blocked by the `CartLockGuard` seams (unit 004, FR-7) and must not be re-implemented here.
- Plugin must be stateless, delegate the materialized-or-not decision to the shared lookup, and never mutate the subject (intent-wide plugin constraints).
- Exclusion must cover all rule application paths hit during `collectTotals()` so negotiated prices survive collection exactly (FR-6/FR-8 interplay).

## Dependencies

### Requires
- None (within this unit; relies on unit 001 `getByQuoteId()` materialized linkage lookup)

### Enables
- None (within this unit; unit 003's FR-6 grand-total verification relies on no discount interference)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Rule with "discard subsequent rules" active site-wide | Still not applied to the materialized quote; regular carts follow normal rule semantics |
| Customer has a regular cart and a materialized quote and switches between them | Exclusion applies only to the materialized quote; the regular cart keeps its discounts when re-activated |
| Quote whose `materialized_quote_id` lookup returns nothing | Treated as a regular cart: rules evaluate normally |
| Proposal reaches `ordered` and the quote becomes inactive | No lingering effect on subsequent regular carts of the same customer |

## Out of Scope

- Coupon code set/remove blocking — CartLockGuard seams (unit 004, FR-7)
- Catalog price rules (not part of FR-8, which covers cart price rules / SalesRule)
- Fees on ordinary mutable carts — documented scoping assumption
- Fee collection and fee taxation — stories 001 and 002
