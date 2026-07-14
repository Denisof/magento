---
intent: 001-immutable-quote-system
phase: inception
status: units-decomposed
updated: 2026-07-13T15:03:02Z (revision 2 — lifecycle split stories appended; no new units)
---

# Immutable Quote System - Unit Decomposition

Validated by Magento specialist review (2026-07-11): original 5-unit draft refined to
7 units — checkout integration split into materialization / guard / pricing (three
distinct Magento extension mechanisms), rate limiting typed `module`, enable endpoint
kept in the API unit behind a `MaterializerInterface` contract.

## Units Overview

This intent decomposes into 7 units of work:

### Unit 001: proposal-domain (`module`)

**Description**: Foundational shared kernel — module skeletons (SalesProposalApi +
SalesProposal), di.xml preferences, ACL root, db_schema (2 tables), models/resource
models, repository with SearchCriteria + identity map + `getByQuoteId()` linkage
lookup, lifecycle state machine, typed domain events, audit observer, expiration cron.
Revision 2 appends the lifecycle split (`enabled ⇄ accepted`, event/vocabulary rename)
and its schema/data migration.

**Assigned FRs**: FR-3, FR-4, FR-10, FR-14, FR-15 (+ foundation work not FR-mapped)
**Deliverables**: `app/code/Vendor/SalesProposalApi`, `app/code/Vendor/SalesProposal`
core domain
**Dependencies**: None (foundation)
**Estimated Complexity**: L — 12 stories, 5 bolts (bolt 015 appended by replan — ADR-013 linkage
integrity; bolt 018 appended by revision 2 — lifecycle split + migration)

### Unit 002: proposal-management-api (`api`)

**Description**: Two-plane REST surface and management services — proposal creation,
draft item management, service-layer validation with machine-readable error codes,
webapi.xml + acl.xml (in Api module), customer `/mine` endpoints with ownership
validation, enable endpoint as ≤3-line delegation to `MaterializerInterface`.
Revision 2 appends the disable route and the status-conditional terms gate on enable.

**Assigned FRs**: FR-1, FR-2, FR-5, FR-12 (+ FR-17 REST surface)
**Dependencies**: 001 (all); 003 (enable bolt only — cross-unit bolt gate; disable bolt
gated on 003's revision-2 services)
**Estimated Complexity**: M — 7 stories, 4 bolts (bolt 020 appended by revision 2)

### Unit 003: checkout-materialization (`orders`)

**Description**: The enablement state-transition sequence — `ProposalMaterializer`
(quote build, base→display `PriceCurrency::convert()` before `setCustomPrice()`),
pre-flight checks (currency snapshot, salability), post-flight `base_grand_total`
verification with full rollback, re-enable, order-placed observer
(`enabled → ordered`). Revision 2 appends re-enable-as-transition (with
auto-demotion of the other enabled proposal) and the disable/resume-shopping service
(FR-17).

**Assigned FRs**: FR-6, FR-9, FR-17
**Dependencies**: 001; fee-inclusive total verification requires unit 005's collector
**Estimated Complexity**: L — 7 stories, 3 bolts (bolt 019 appended by revision 2)

### Unit 004: cart-lock-guard (`module`)

**Description**: The single cross-cutting immutability decision service
(`CartLockGuard::assertMutable`, request-cached, `ProposalLockedException`) plus all
≤3-line enforcement plugins: cart items/coupons, billing/shipping assignment,
login-merge (Quote::merge + `load_customer_quote_before`), admin order create;
blocked-attempt event + audit integration.

**Assigned FRs**: FR-7
**Dependencies**: 001 (linkage lookup)
**Estimated Complexity**: M — 7 stories, 3 bolts (bolt 024 appended — defect B-1, the payment-retry window)

### Unit 005: pricing-extensions (`orders`)

**Description**: Quote-totals extension points — custom fee totals collector
registered before tax with WEEE-style associated taxables (fee tax classes), fee
persistence to order; SalesRule exclusion for materialized quotes.

**Assigned FRs**: FR-8, FR-11
**Dependencies**: 001
**Estimated Complexity**: M — 3 stories, 1 bolt

### Unit 006: api-rate-limiting (`module`)

**Description**: Native Backpressure wiring — `RequestTypeExtractor` for module
service methods, `LimitConfigManagerInterface` with per-identity limits from
system.xml, di.xml composite registration, `Retry-After` around-plugin on
`RequestValidator::validate()`.

**Assigned FRs**: FR-13
**Dependencies**: 002 (routes/service contracts must exist)
**Estimated Complexity**: S — 4 stories, 1 bolt

### Unit 007: proposal-frontend-hyva (`frontend-hyva`)

**Description**: `SalesProposalUi` module (renamed from `SalesProposalHyva`, bolt 023) — skeleton with Hyvä Tailwind
registration, "My Proposals" account section (list/detail ViewModels), enable
controller (form_key/CSRF), locked-cart UX (disabled controls, banner, minicart
badge via customer-section data).

**Assigned FRs**: FR-16 (+ FR-17 storefront surface)
**Dependencies**: 002, 003, 004
**Estimated Complexity**: M — 9 stories, 7 bolts (bolt 016 appended by replan — locked-cart UX coverage
gaps; bolt 017 appended by replan — CartLockStatus quote-resolution bug + configure-page guard found
live-verifying bolt 016; bolt 021 appended by revision 2 — status labels, switch UX, disable button; bolt 022 appended by replan — user live-testing findings: order-place section invalidation + fee rows on cart/order/invoice/creditmemo)

## Requirement-to-Unit Mapping

| FR | Requirement | Unit |
|----|-------------|------|
| FR-1 | Create proposal (sales plane) | 002-proposal-management-api |
| FR-2 | Draft-only item management | 002-proposal-management-api |
| FR-3 | Lifecycle state machine | 001-proposal-domain |
| FR-4 | Full repository contract + identity map | 001-proposal-domain |
| FR-5 | Customer listing/viewing (`/mine`) | 002-proposal-management-api |
| FR-6 | Enablement & materialization | 003-checkout-materialization |
| FR-7 | Modification prevention (CartLockGuard) | 004-cart-lock-guard |
| FR-8 | Cart price rule exclusion | 005-pricing-extensions |
| FR-9 | Checkout & order conversion | 003-checkout-materialization |
| FR-10 | Expiration (cron + read-time) | 001-proposal-domain |
| FR-11 | Taxable custom fees | 005-pricing-extensions |
| FR-12 | REST API surface (two planes, ACL) | 002-proposal-management-api |
| FR-13 | Rate limiting (Backpressure) | 006-api-rate-limiting |
| FR-14 | Domain events | 001-proposal-domain |
| FR-15 | Audit trail | 001-proposal-domain |
| FR-16 | Hyvä frontend | 007-proposal-frontend-hyva |
| FR-17 | Disable & resume normal shopping | 003 (service) · 002 (REST) · 007 (storefront) |

## Unit Dependency Graph

```text
[001-proposal-domain] ──► [002-proposal-management-api] ──► [006-api-rate-limiting]
        │                        │        ▲
        │                        │        │ (enable bolt gated on 003)
        ├──► [003-checkout-materialization]
        │              ▲
        ├──► [005-pricing-extensions]   (fee collector feeds 003's total verification)
        │
        └──► [004-cart-lock-guard]

[002] + [003] + [004] ──► [007-proposal-frontend-hyva]
```

## Execution Order

Value-first, submittable at any cut line (technical-test constraint):

1. **Foundation**: 001 (skeletons → schema/repository → state machine/events/audit/cron)
2. **API core**: 002 bolts 1–2 (create/items/validation, `/mine`)
3. **Pricing**: 005 (fee collector + SalesRule exclusion — before materialization's
   fee-inclusive total verification)
4. **Activation**: 003 (materializer, rollback, order conversion) → 002 bolt 3 (enable)
5. **Enforcement**: 004 (guard + all seams) — parallelizable with 3–4
6. **Protection**: 006 (rate limiting)
7. **Frontend**: 007 (Hyvä)
