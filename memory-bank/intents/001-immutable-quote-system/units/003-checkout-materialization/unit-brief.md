---
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
unit_type: orders
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-13T15:03:02Z'
---

# Unit Brief: Checkout Materialization

> **Revision 2 (CP2 approved 2026-07-13).** Stories 006–007 (bolt 019): re-enable
> becomes the real `accepted → enabled` transition (event + audit) with auto-demotion
> of the customer's other `enabled` proposal in the same transaction (supersedes story
> 004's "no transition, no event" semantics — its cart mechanics stand); new
> `ProposalManagementInterface::disable` parks the proposal (`enabled → accepted`),
> keeps its locked cart, and restores the most recent ordinary kept cart or a fresh
> empty one (FR-17). Terms acceptance recorded once, at `open → enabled` only.

## Purpose

The activation state-transition sequence: `ProposalMaterializer` builds a native
Magento quote from an `open` proposal (negotiated base prices converted to display
currency before `setCustomPrice()`), verified atomically against the proposal total,
idempotent on re-enable; the order-placed observer closes the lifecycle
(`activated → ordered`). Implements the `MaterializerInterface` contract from the
Api module.

## Scope

### In Scope
- `ProposalMaterializer` (implements `MaterializerInterface`): deactivate current
  active cart (kept), create quote, add items with
  `PriceCurrency::convert()` → `setCustomPrice()`/`setOriginalCustomPrice()`,
  apply fees, link `materialized_quote_id`, transition `open → activated` via
  StateMachine
- Pre-flight: proposal `currency_code` equals current website base currency (refuse
  with clear error otherwise); all SKUs salable in requested qty (block, never
  silently reduce)
- Post-flight (ADR-012 corrected): collected `quote.base_subtotal + fee segment (base)`
  equals proposal `grand_total` or the whole operation aborts — full rollback, no status
  change. `base_grand_total` legitimately exceeds the proposal total by tax + shipping;
  comparing against it would abort every activation in a taxed store
- Idempotent re-enable: switch already-materialized cart back to active, no new quote
- Order-placed observer: `activated → ordered`, store `order_id`, dispatch
  `salesproposal_ordered`; lock releases naturally (quote inactive)

### Out of Scope
- Mutation guarding (unit 004); fee collector + SalesRule exclusion (unit 005 —
  required at runtime for fee-inclusive verification); REST exposure (unit 002)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-6 | Activation & materialization (conversion, pre/post-flight, rollback, idempotency) | Must |
| FR-9 | Checkout & order conversion (observer, order_id) | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| ProposalMaterializer | Activation service | materialize(proposalId) → Quote |
| Materialized quote | Native quote under lock | custom prices, fees, linkage |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| materialize | Full activation sequence | proposalId | active locked quote |
| pre-flight | Currency + salability checks | proposal | pass / domain exception |
| verify | base_subtotal + fee segment equality (ADR-012) | quote, proposal | pass / rollback |
| order observer | Lifecycle close | order event | ordered status + order_id |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 5 |
| Must Have | 5 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-materializer-quote-build | Quote build with converted custom prices | orders | Must | Planned |
| 002-activation-preflight-checks | Currency snapshot + salability gates | orders | Must | Planned |
| 003-total-verification-rollback | negotiated-total check (ADR-012) + atomic rollback | orders | Must | Planned |
| 004-idempotent-re-enable | Re-enable switches existing cart | orders | Must | Planned |
| 005-order-placed-observer | activated → ordered + order_id | orders | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-proposal-domain | Aggregate, StateMachine, linkage, `MaterializerInterface` contract |
| 005-pricing-extensions | Fee collector must be in totals pipeline for fee-inclusive verification (runtime/bolt-order dependency) |

### Depended By
| Unit | Reason |
|------|--------|
| 002-proposal-management-api | Enable endpoint delegates here (bolt 009 gate) |
| 007-proposal-frontend-hyva | Enable flow + locked cart existence |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Magento Quote/Checkout | Native quote engine, totals, order placement | Medium — behavior pinned by integration tests |
| MSI salability | Pre-flight stock check | Low |

---

## Technical Context

### Suggested Technology
`CartManagementInterface`/`CartRepositoryInterface` for quote lifecycle;
`PriceCurrency::convert()`; `IsProductSalableForRequestedQtyInterface` (MSI);
DB transaction around materialization; `checkout_submit_all_after` or
`sales_order_place_after` for the observer.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| Quote engine | Internal API | Service contracts |
| Order placement | Event | Observer |

### Data Storage
Writes native `quote`/`quote_item` (via core services only); proposal linkage
columns via unit 001 repository.

---

## Constraints

- Never re-implement pricing/tax/totals — Magento remains the checkout engine
- Custom price set in display currency (verified core behavior); base integrity
  asserted post-collect
- No partial state on any failure (reliability NFR); status only via StateMachine

---

## Success Criteria

### Functional
- [ ] Integration test with differing display currency: `quote_item.base_price` =
  negotiated base price; `quote.base_subtotal + fee segment (base)` = proposal total
  after full `collectTotals()` — in a taxed store with a carrier selected, where
  `base_grand_total` legitimately exceeds the proposal total (ADR-012)
- [ ] Out-of-stock activation blocked + audited + event dispatched
- [ ] Total mismatch → full rollback, no half-materialized quote, no status change
- [ ] Double-enable creates no second quote
- [ ] Order placement: totals match, status `ordered`, `order_id` set, event fired

### Non-Functional
- [ ] Materialization atomic (transaction); re-enable deterministic

### Quality
- [ ] ≥80% unit coverage; integration suite green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 007-checkout-materialization | ddd | 001, 002, 003 | Materialization core |
| 008-checkout-materialization | ddd | 004, 005 | Idempotency + order conversion |

---

## Notes

Specialist review: FR-6 + FR-9 are one state-transition sequence sharing test
fixtures (activate → place order) — kept together; guard and pricing split out.
