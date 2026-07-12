---
id: 002-fee-tax-integration
unit: 005-pricing-extensions
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 006-pricing-extensions
implemented: true
depends_on:
  - 001-custom-fee-totals-collector
---

# Story: 002-fee-tax-integration

## User Story

**As a** merchant selling in a tax jurisdiction
**I want** proposal fees taxed according to each fee's tax class through Magento's native tax pipeline
**So that** quote and order totals are fiscally correct and the fee tax is part of the grand total the proposal verification checks against

## Acceptance Criteria

- [ ] **Given** a materialized quote with a taxable fee (tax class with a matching tax rate configured), **When** `collectTotals()` runs, **Then** the fee is exposed as an associated taxable item and `CommonTaxCollector` computes the correct tax for the fee per its `tax_class_id` (FR-11)
- [ ] **Given** a materialized quote with a taxable fee, **When** totals are collected, **Then** the fee tax is included in the quote's tax total and `base_grand_total`, so the FR-6 proposal `grand_total` verification accounts for fee tax
- [ ] **Given** an order is placed from a materialized quote with a taxable fee, **When** the order is created, **Then** the order shows the fee amount and the correct fee tax on its totals (quote AND order both correct)
- [ ] **Given** a proposal with two fees carrying different tax classes, **When** totals are collected, **Then** each fee is taxed independently per its own tax class
- [ ] **Given** a fee whose tax class has no applicable rate (or a zero-rate class), **When** totals are collected, **Then** the fee is included untaxed and totals remain consistent
- [ ] **Given** a regular (non-materialized) cart, **When** totals are collected, **Then** no associated taxables are registered by this module and tax calculation is unaffected

## Technical Notes

- Never re-implement tax math. Feed the fee into the associated-taxables mechanism consumed by `Magento\Tax\Model\Sales\Total\Quote\CommonTaxCollector` (the WEEE module is the reference implementation) and let core tax collect.
- Each associated taxable carries the fee's base amount and `tax_class_id` from the proposal fee snapshot; use a module-specific taxable item type code so tax results can be mapped back to the fee segment.
- After tax collection, read the computed tax from the tax details for the module's taxable type and fold it into the fee segment / grand total exactly as WEEE does — no manual rate lookups.
- Keyed on `materialized_quote_id` via the request-cached `getByQuoteId()` lookup — zero overhead and no behavior change for regular carts.
- Must remain deterministic and idempotent across repeated `collectTotals()` runs, consistent with story 001.

## Dependencies

### Requires
- 001-custom-fee-totals-collector (fee segment and collector registration must exist)

### Enables
- None (within this unit; unit 003's FR-6 fee-inclusive grand-total verification depends on this being in the pipeline)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Fee tax class deleted/invalid at collect time | Fee included untaxed (or per core tax fallback); no exception aborts checkout; totals stay consistent |
| Tax-inclusive display settings enabled | Fee tax computed once by core tax; displayed per store tax display settings; no double taxation |
| Repeated `collectTotals()` runs | Fee tax identical each run; no tax accumulation |
| Multiple fees, mixed taxable and non-taxable classes | Only fees with applicable rates accrue tax; each per its own class |

## Out of Scope

- The fee amount segment itself and quote→order persistence — story 001-custom-fee-totals-collector
- Fees on ordinary mutable carts — documented scoping assumption
- Custom tax rate configuration/administration (uses existing Magento tax classes and rules)
- SalesRule exclusion — story 003-salesrule-exclusion
