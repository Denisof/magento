---
intent: 001-immutable-quote-system
created: 2026-07-11T16:02:47Z
completed: 2026-07-11T20:52:12Z
status: complete
---

# Inception Log: immutable-quote-system

## Overview

**Intent**: Immutable Quote System as a Sales Proposal aggregate (data-model Option C)
with materialization into native Magento quotes, single CartLockGuard, full REST API,
events + audit, Hyvä frontend. Source: `TECHNICAL_TEST.md` → `APPROACH.md`.
**Type**: green-field (new modules within existing Magento platform)
**Created**: 2026-07-11

## Artifacts Created

| Artifact | Status | File |
|----------|--------|------|
| Requirements | ✅ approved (CP2, 2026-07-11) | requirements.md |
| System Context | ✅ generated | system-context.md |
| Units | ✅ generated (7 briefs) | units.md, units/*/unit-brief.md |
| Stories | ✅ generated (37) | units/*/stories/, story-index.md |
| Bolt Plan | ✅ generated (14 bolts) | memory-bank/bolts/001–014 |

## Summary

| Metric | Count |
|--------|-------|
| Functional Requirements | 16 |
| Non-Functional Requirements | 14 (perf 4, scalability 2, security 5, reliability 3) + compliance 2 |
| Units | 7 |
| Stories | 37 (33 Must, 4 Should) |
| Bolts Planned | 14 (10 ddd, 4 simple) |

## Units Breakdown

| Unit | Type | FRs | Stories | Bolts |
|------|------|-----|---------|-------|
| 001-proposal-domain | module | FR-3, FR-4, FR-10, FR-14, FR-15 + foundation | 9 | 001, 002, 003 |
| 002-proposal-management-api | api | FR-1, FR-2, FR-5, FR-12 | 6 | 004, 005, 009 |
| 003-checkout-materialization | orders | FR-6, FR-9 | 5 | 007, 008 |
| 004-cart-lock-guard | module | FR-7 | 6 | 010, 011 |
| 005-pricing-extensions | orders | FR-8, FR-11 | 3 | 006 |
| 006-api-rate-limiting | module | FR-13 | 4 | 012 |
| 007-proposal-frontend-hyva | frontend-hyva | FR-16 | 4 | 013, 014 |

## Decision Log

| Date | Decision | Rationale | Approved |
|------|----------|-----------|----------|
| 2026-07-11 | Intent seeded from APPROACH.md rather than fresh elicitation | User pre-formulated the blueprint from TECHNICAL_TEST.md | Yes (user) |
| 2026-07-11 | Data model Option C — separate Sales Proposal aggregate | Correct domain boundary; inherits Option B's micro-table consolidation | Yes (CP2) |
| 2026-07-11 | Three modules: Api / Implementation / Hyvä frontend | Stable contracts, theme isolation, headless-ready | Yes (CP2) |
| 2026-07-11 | Hyvä theme | Client's future stack; performance emphasis; server-side enforcement keeps domain theme-agnostic | Yes (CP2) |
| 2026-07-11 | CP1-A: Guard covers login-merge + admin order create; GraphQL/Multishipping out of scope, documented | Expert-confirmed bypasses; test frontend is Hyvä/REST | Yes (user) |
| 2026-07-11 | CP1-B: Materialized quotes excluded from cart price rule evaluation | SalesRule collector stacks on negotiated prices by default | Yes (user) |
| 2026-07-11 | CP1-C: Custom fees are taxable — pre-tax collector with associated taxables (WEEE-style), tax class per fee | User override of non-taxable default | Yes (user) |
| 2026-07-11 | CP1-D: Prices in website base currency; keep `currency_code` as integrity snapshot; materializer converts base→display before setCustomPrice; verify vs base_grand_total | Expert-verified: custom_price is display-currency; base currency is mutable config | Yes (user) |
| 2026-07-11 | CP1-E–J: registered customers only; block activation on stock change; simple SKUs only; UTC expiry; notifications out of scope; B2B NegotiableQuote out of scope | Scope control for technical test | Yes (user) |
| 2026-07-11 | webapi.xml + acl.xml live in Api module; ACL umbrella parent; created_by as id+type pair | Expert conventions check (MSI precedent) | Yes (user) |
| 2026-07-11 | FR-13 rewritten: reuse native Backpressure framework (extractor + limit config manager + di.xml + Retry-After decorator) instead of custom two-tier limiter | User question → expert verified: auto-enforced pre-dispatch, per-identity, fail-open built in; only Retry-After and system.xml config need custom code; Redis required for counters | Yes (CP2) |
| 2026-07-12 | **FR-6, FR-7, FR-9 CORRECTED (ADR-012)**: verification pins `base_subtotal + fees`, not `base_grand_total`; the guard blocks offer-mutations and ALLOWS the checkout seams; a proposal with an order cannot be deleted | Both approved clauses were fatal: comparing against `base_grand_total` (which carries tax + shipping, while the proposal total cannot) would have aborted EVERY activation in any taxed store; and blocking `saveAddressInformation`/`assign` — which ARE the checkout — meant a customer could accept an offer and never pay for it. Caught before the materializer or guard existed; no schema change needed | Yes (user) |
| 2026-07-11 | CP2: Requirements approved (FR-1..FR-16 + NFRs) | User approval; FR-13 refined with verified seam: around-plugin on `RequestValidator::validate()`, `Retry-After = period − (ts mod period)` from limit config (no Redis read) | Yes (user) |
| 2026-07-11 | 7-unit decomposition (checkout split into materialization / guard / pricing) | Magento specialist validation: three distinct extension mechanisms, each independently buildable; guard = mandated single cross-cutting service | Yes (CP3) |
| 2026-07-11 | Enable endpoint stays in unit 002; bolt 009 gated on unit 003 via `MaterializerInterface` contract in Api module | Specialist: webapi/ACL consolidation in one module; ≤3-line delegation rule | Yes (CP3) |
| 2026-07-11 | Rate limiting unit typed `module` (not `configuration`) | Specialist: FR-13 is mostly code; system.xml is the smallest story | Yes (CP3) |
| 2026-07-11 | Foundation stories added beyond FRs: module skeletons, di.xml preferences, `getByQuoteId()` linkage lookup | Specialist-flagged gaps; linkage lookup shared by units 003/004/005 | Yes (CP3) |
| 2026-07-11 | Pricing-extensions bolt sequenced before materialization bolts | FR-6 grand-total verification is fee-inclusive — collector must be in totals pipeline first | Yes (CP3) |
| 2026-07-11 | T&C restored per APPROACH §3 (user-caught gap at bolt 001 Stage 1): `terms_accepted_at` + `activated_at` columns; enable = acceptance with explicit `accept_terms: true` (400 `terms_not_accepted` otherwise); fees stored as `custom_fees` JSON array; exception hierarchy rooted at `ProposalException` | TermsAndConditions micro-table consolidation claim must be real; APPROACH schema is the source | Yes (user) |

## Scope Changes

| Date | Change | Reason | Impact |
|------|--------|--------|--------|

## Ready for Construction

**Checklist**:
- [x] All requirements documented
- [x] System context defined
- [x] Units decomposed
- [x] Stories created for all units
- [x] Bolts planned
- [x] Human review complete (CP3 approved 2026-07-11)

## Next Steps

1. ~~Gather requirements (Checkpoint 1 → Checkpoint 2)~~ ✅ CP2 approved 2026-07-11
2. ~~Generate units → stories → bolt plan → Checkpoint 3 review~~ ✅ CP3 approved 2026-07-11
3. **Construction**: `/specsmd-magento-construction-agent --unit="001-proposal-domain"`
   starting with bolt `001-proposal-domain` (branch `feature/immutable-quote-system`)

## Dependencies

_TBD after unit decomposition._
