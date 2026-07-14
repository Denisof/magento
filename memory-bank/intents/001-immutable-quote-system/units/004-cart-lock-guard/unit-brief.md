---
unit: 004-cart-lock-guard
intent: 001-immutable-quote-system
unit_type: module
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-11T20:35:00Z'
---

# Unit Brief: Cart Lock Guard

## Purpose

The single cross-cutting immutability decision service —
`CartLockGuard::assertMutable(quote, operation)` — and its complete set of ≤3-line
enforcement plugins over core mutation seams. The ONLY place in the system that
decides whether a quote is locked (project standard: cross-cutting decisions live in
one service).

## Scope

### In Scope
- `CartLockGuardInterface` impl: lookup via unit 001 `getByQuoteId()`
  (request-cached), throws `ProposalLockedException` (extends `LocalizedException`
  family for `@throws` compatibility) with context-aware actionable message
- Plugin seams (each stateless, ≤3 lines, delegating):
  - `CartItemRepositoryInterface::save/deleteById` — items/qty; also load-bearing
    for price integrity (core `Updater` wipes `custom_price` on qty updates)
  - `CouponManagementInterface::set/remove`
  - `BillingAddressManagementInterface::assign`
  - `ShippingInformationManagementInterface::saveAddressInformation`
  - `Quote::merge()` plugin **and** `load_customer_quote_before` observer
    (login-time guest-cart merge bypass)
  - Admin "Create New Order" seam (`AdminOrder\Create` path)
- Blocked attempts: dispatch `salesproposal_modification_blocked` (quote_id,
  proposal_id, operation, actor) + audit line (who/what/when/IP/result)
- Payment operations never intercepted (checkout must complete)

### Out of Scope
- GraphQL cart mutations, Multishipping (documented bypasses, extension path in
  ARCHITECTURE.md); materialization (unit 003); frontend messaging (unit 007)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-7 | Modification prevention: one guard, six seams, audited blocks | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| CartLockGuard | Lock decision service | assertMutable(quote, operation) |
| ProposalLockedException | Actionable refusal | operation context, proposal link |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| assertMutable | Sole lock decision | quote, operation label | void / ProposalLockedException |
| seam plugins | Interception | core method args | delegate or rethrow |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 6 |
| Must Have | 6 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-cart-lock-guard-service | Guard service + exception + request cache | module | Must | Planned |
| 002-cart-item-and-coupon-seams | CartItemRepository + CouponManagement plugins | module | Must | Planned |
| 003-blocked-attempt-events-audit | Block event + audit integration | module | Must | Planned |
| 004-address-and-shipping-seams | Billing/ShippingInformation plugins | module | Must | Planned |
| 005-login-merge-guard | Quote::merge + load_customer_quote_before | module | Must | Planned |
| 006-admin-order-create-seam | AdminOrder\Create locked-quote block | module | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-proposal-domain | `getByQuoteId()` lock lookup, event/audit infrastructure |

### Depended By
| Unit | Reason |
|------|--------|
| 007-proposal-frontend-hyva | Locked-cart UX surfaces guard errors |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Magento Quote/Checkout interfaces | Plugin targets | Medium — seam behavior pinned by integration tests |

---

## Technical Context

### Suggested Technology
Interception (before-plugins where possible); observer for
`load_customer_quote_before`. Plugins stateless, never mutate `$subject`, never plug
same-module classes (project standard).

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| Six core seams | Plugin/Observer | Interception |
| Audit/event | Event | `salesproposal_modification_blocked` |

### Data Storage
None owned — reads linkage via unit 001.

---

## Constraints

- Guard lock check ≤1 indexed query per request (request-cached) — performance NFR
- `ProposalLockedException` must satisfy plugged methods' declared `@throws`
- Payment/order placement path never blocked

---

## Success Criteria

### Functional
- [ ] Per-seam integration tests: locked quote throws, normal quote passes
- [ ] Login with guest cart does not merge into locked quote
- [ ] Admin cannot mutate a customer's locked active quote via order create
- [ ] Every block audited + event dispatched exactly once

### Non-Functional
- [ ] ≤1 lock-lookup query per request

### Quality
- [ ] ≥80% unit coverage; PHPUnit green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 010-cart-lock-guard | ddd | 001, 002, 003 | Guard core + first seams + observability |
| 011-cart-lock-guard | ddd | 004, 005, 006 | Remaining seams (addresses, merge, admin) |

---

## Notes

Specialist review: pulled out of checkout-materialization — homogeneous plugin work,
independently testable via plugin-behavior tests, matches the mandated
"one cross-cutting decision service" pattern.
