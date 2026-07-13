---
id: 002-activation-preflight-checks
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

# Story: 002-activation-preflight-checks

## User Story

**As a** registered customer enabling a proposal
**I want** activation refused up front with a clear, actionable error when the proposal can no longer be honored as negotiated
**So that** I never end up with a cart whose currency, stock, or validity silently differs from what was agreed

## Acceptance Criteria

- [ ] **Given** a proposal whose `currency_code` snapshot differs from the current website base currency, **When** activation is attempted, **Then** it is refused with a clear domain error before any quote is created — no quote, no status change
- [ ] **Given** a proposal containing a SKU that is not salable in the requested qty, **When** activation is attempted, **Then** activation is blocked with an actionable message identifying the SKU, the attempt is audited, and an event is dispatched — the qty is NEVER silently reduced
- [ ] **Given** a proposal whose `expires_at` has passed but the expiration cron has not yet run, **When** activation is attempted, **Then** read-time expiry derivation rejects the enable with an actionable error (display and guard decisions never lag the cron)
- [ ] **Given** a proposal in any status other than `open` (e.g. `draft`, `revoked`, `ordered`, `expired`), **When** activation is attempted, **Then** it is refused with a domain-specific exception carrying an actionable message
- [ ] **Given** all pre-flight checks pass (currency match, all SKUs salable in requested qty, status `open`, not expired), **When** activation runs, **Then** the checks introduce no side effects and materialization proceeds

## Acceptance Criteria (added — 2026-07-12, alongside ADR-012)

- [ ] **Given** a store configured with tax-INCLUSIVE catalog prices (`tax/calculation/price_includes_tax = 1`), **When** a customer tries to enable a proposal, **Then** activation is REFUSED with a clear, actionable error and nothing is materialized — the same shape as the currency-drift refusal
- [ ] **Given** a tax-exclusive store (the supported configuration), **When** the pre-flight runs, **Then** it passes and materialization proceeds
- [ ] **Given** the refusal, **When** its reason is read, **Then** it explains that a negotiated price in this module is an ex-tax price: in a tax-inclusive store Magento extracts tax from the entered price, so `base_subtotal` would no longer equal `Σ(custom_price × qty)` and the post-flight verification would abort every activation for a reason unrelated to the offer

## Technical Notes

- Salability check via MSI `Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface` per SKU + requested qty against the store's stock — do not read legacy `cataloginventory` stock item data directly
- Currency check compares the proposal's `currency_code` snapshot (recorded at creation, FR-1) against the current website **base** currency — the snapshot is an integrity check only, never a pricing input
- Expired/ineligible status refusal uses read-time expiry derivation (FR-10): compare `expires_at` (stored UTC) to now at check time; do not depend on the cron having flipped the status
- Throw domain-specific exceptions with machine-readable context (never bare `\Exception`); messages must be actionable per FR-6 (which SKU, which currency mismatch)
- Blocked out-of-stock activation must be audited (FR-15 structured JSON audit line) and dispatch an event (FR-14)
- Checks run before the materialization transaction opens — a pre-flight refusal must leave zero state behind
- Validation lives in the service layer (not only at the API layer), so REST (unit 002) and frontend (unit 007) callers share it

## Dependencies

### Requires
- None (within this unit; runs as the entry gate of the materialization sequence)

### Enables
- 001-materializer-quote-build (materializer only runs after pre-flight passes)
- 003-total-verification-rollback (pre-flight failures are distinct from post-flight rollback)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `expires_at` is exactly now (boundary) | Treated as expired per FR-10 boundary rule; enable rejected (unit-tested boundary, timezone-safe UTC comparison) |
| Multiple SKUs out of stock at once | Refusal message is actionable — identifies failing SKU(s), does not stop at a generic error |
| SKU salable but only in a lower qty than requested | Blocked with actionable message; qty never silently reduced |
| Website base currency changed since proposal creation | Currency snapshot mismatch → refusal with clear error (currency integrity NFR) |

## Out of Scope

- The materialization/quote-build sequence itself (story 001-materializer-quote-build)
- Post-collect total verification (story 003-total-verification-rollback)
- The expiration cron job that transitions `open → expired` (FR-10, owned elsewhere) — this story only derives expiry at read time
- Guest customers and non-simple product types (excluded intent-wide)
