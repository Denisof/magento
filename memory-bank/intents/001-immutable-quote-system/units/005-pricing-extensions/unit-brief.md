---
unit: 005-pricing-extensions
intent: 001-immutable-quote-system
unit_type: orders
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-11T20:35:00Z'
---

# Unit Brief: Pricing Extensions

## Purpose

The two quote-totals extension points that protect negotiated pricing: a custom fee
totals collector registered before tax (WEEE-style associated taxables, so fees are
taxed per their tax class and survive to order/invoice), and the SalesRule exclusion
that stops automatic cart price rules stacking on negotiated prices.

## Scope

### In Scope
- Fee totals collector (`AbstractTotal`): reads proposal fees (label + fixed amount +
  tax class) for materialized quotes, sort order between subtotal and tax
- Fee tax integration: fees exposed as associated taxables consumed by
  `CommonTaxCollector` (WEEE mechanism); correct tax per fee tax class
- Fee persistence: quote → order (→ invoice/creditmemo totals visible)
- SalesRule exclusion: materialized quotes excluded from cart price rule evaluation
  (coupons already guard-blocked by unit 004)

### Out of Scope
- Fees on ordinary mutable carts (documented scoping assumption); guard seams
  (unit 004); materialization sequence (unit 003)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-8 | Cart price rule exclusion | Must |
| FR-11 | Taxable custom fees, pre-tax collector | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| Fee | Proposal-defined charge | label, amount (base), tax_class_id |
| Fee total segment | Quote/order total line | amount, base_amount, tax |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| collect | Add fee segment pre-tax | quote (materialized) | updated totals |
| associated taxables | Feed CommonTaxCollector | fee + tax class | taxed fee |
| rule exclusion | Skip SalesRule for locked quotes | quote | no discount applied |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 3 |
| Must Have | 3 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-custom-fee-totals-collector | Pre-tax fee collector + order persistence | orders | Must | Planned |
| 002-fee-tax-integration | Associated taxables (WEEE-style) | orders | Must | Planned |
| 003-salesrule-exclusion | Exclude materialized quotes from cart rules | orders | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-proposal-domain | Fee data on aggregate; `getByQuoteId()` materialized check |

### Depended By
| Unit | Reason |
|------|--------|
| 003-checkout-materialization | Fee-inclusive `base_grand_total` verification needs collector in pipeline |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Magento Tax (`CommonTaxCollector`) | Fee taxation | Medium |
| Magento SalesRule | Exclusion point | Low |

---

## Technical Context

### Suggested Technology
`sales.xml`/`etc/sales.xml` totals declaration with sort order between subtotal and
tax; `Magento\Tax\Model\Sales\Total\Quote\CommonTaxCollector` associated-taxables
mechanism (WEEE as reference implementation); fieldset/`fieldset.xml` or observer for
quote→order fee copy; SalesRule validation plugin or rule-collector short-circuit
keyed on materialized linkage.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| Totals pipeline | Collector | sales.xml |
| Tax calculation | Associated taxables | CommonTaxCollector |
| SalesRule | Plugin | Interception |

### Data Storage
Fee snapshot lives on the proposal aggregate (unit 001); order-side totals columns
via extension attributes / order table columns declared in this unit if needed.

---

## Constraints

- Collector must be deterministic and idempotent across repeated `collectTotals()`
- Never re-implement tax math — feed taxables, let core tax collect
- Regular (non-materialized) carts completely unaffected — both features keyed on
  `materialized_quote_id` linkage

---

## Success Criteria

### Functional
- [ ] Taxable fee: quote AND order show fee amount + correct tax per fee tax class
- [ ] Active site-wide cart rule: materialized quote totals = proposal total (no
  discount); regular cart still discounted
- [ ] Fee survives to order totals display

### Non-Functional
- [ ] No extra queries on non-materialized carts (guarded by request-cached lookup)

### Quality
- [ ] ≥80% unit coverage; integration tests green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 006-pricing-extensions | ddd | 001, 002, 003 | Both pricing extension points |

---

## Notes

Sequenced BEFORE checkout-materialization bolts so FR-6's fee-inclusive grand-total
verification has the collector in the pipeline (specialist-confirmed ordering).
