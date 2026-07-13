---
id: 003-total-verification-rollback
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 007-checkout-materialization
implemented: true
depends_on: [001-materializer-quote-build]
---

# Story: 003-total-verification-rollback

## User Story

**As a** business owner relying on negotiated price integrity
**I want** materialization to verify the collected quote total against the proposal total and abort completely on any mismatch
**So that** a customer can never check out a quote whose totals drift from the negotiated proposal, and no half-built state ever survives a failure

## Acceptance Criteria

- [ ] **Given** materialization has built the quote, **When** full `collectTotals()` completes, **Then** `quote.base_subtotal + fee segment (base)` is compared against the proposal `grand_total` (ADR-012 — comparing `base_grand_total`, which carries tax + shipping, would abort every activation in a taxed store) and the operation only commits on equality
- [ ] **Given** the collected `base_subtotal + fee segment` does not equal the proposal `grand_total`, **When** verification fails, **Then** the WHOLE operation aborts via DB-transactional full rollback: no materialized quote persists, `materialized_quote_id` is not linked, and the proposal status is unchanged (still `open`)
- [ ] **Given** any step of the materialization sequence throws (item add, fee application, totals collection, linkage, transition), **When** the failure occurs, **Then** the same transaction boundary rolls back everything — no half-materialized quote, no partial state (reliability NFR)
- [ ] **Given** verification fails, **When** the rollback completes, **Then** the customer's previously active cart is left usable (activation failure does not strand the customer without a cart) and the caller receives a domain-specific exception with an actionable message
- [ ] **Given** verification passes, **When** the transaction commits, **Then** an integration test with differing display currency proves `quote.base_subtotal + fee segment (base)` equals the proposal total after full `collectTotals()` (base-currency comparison, immune to display-currency rounding; ADR-012)

## Acceptance Criteria (CORRECTED — ADR-012, 2026-07-12)

- [ ] **Given** a materialized quote in a store **with tax configured and a shipping method selected**, **When** the post-flight verification runs, **Then** it compares `quote.base_subtotal + <fee segment base amount>` against the proposal's `grand_total` — **NOT** `quote.base_grand_total`, which additionally carries tax and shipping and would abort every activation in any real store
- [ ] **Given** that same quote, **When** `base_grand_total` is inspected, **Then** it legitimately EXCEEDS the proposal total by exactly the tax and shipping — and the activation still succeeds
- [ ] **Given** a wiped `custom_price`, a stacked cart-rule discount, or a fee that failed to collect, **When** verification runs, **Then** it still fails and rolls back — the corrected formula catches every failure the original was written to catch, because all of them move `subtotal + fees`

## Technical Notes

- Verification compares in **base** currency: proposal `grand_total` is fee-inclusive (fees collected by the unit 005 pre-tax collector per FR-11 — the fee AMOUNT, not its tax) vs `quote.base_subtotal + fee segment (base)` after a genuine full `collectTotals()` — never a re-implemented total, and never `base_grand_total`, which legitimately carries tax + shipping on top (ADR-012)
- Single DB transaction wraps the entire sequence from quote creation through linkage and `open → activated` transition; verification failure or any exception triggers rollback of that one transaction
- Use the framework float-comparison utility (never `==` on floats) when asserting monetary equality
- Quote operations via `CartManagementInterface`/`CartRepositoryInterface` inside the transaction; be deliberate about what the transaction covers so a rollback also undoes the active-cart deactivation performed in story 001
- Never re-implement pricing/tax logic to "predict" the total — the check is a black-box assertion over Magento's own totals pipeline
- On mismatch: throw a domain-specific exception (chained cause where applicable), log operational context (PSR-3 context array); the failed attempt is auditable

## Dependencies

### Requires
- 001-materializer-quote-build (verification wraps the build sequence and shares its transaction)

### Enables
- 004-idempotent-re-enable (re-enable relies on activation having been verified-complete or fully absent)
- 005-order-placed-observer (only verified quotes reach order placement)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Tax configuration changed since proposal creation, shifting fee tax | tax rides on top and does not move `base_subtotal + fee segment` — the invariant HOLDS and activation proceeds; the store switching to tax-INCLUSIVE prices is the dangerous case, refused at pre-flight (ADR-012) |
| Sub-cent floating point difference from rounding | Equality asserted with the framework float-comparison utility at monetary precision; genuine drift still fails |
| Exception thrown after `materialized_quote_id` linkage but before commit | Rollback removes linkage and quote together — no orphaned linkage |
| Unit 005 fee collector missing from the totals pipeline at runtime | Fee-inclusive total cannot match → verification fails safely with rollback (no silent fee loss) |

## Out of Scope

- Pre-flight refusals before any quote is built (story 002-activation-preflight-checks)
- The fee totals collector itself and SalesRule exclusion (unit 005-pricing-extensions)
- Retry/compensation workflows after a failed activation — the customer simply retries enable
- Order-level total verification (order totals covered by story 005 acceptance)
