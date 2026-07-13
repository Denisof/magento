---
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
unit_type: frontend-hyva
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-13T15:03:02Z'
---

# Unit Brief: Proposal Frontend (Hyvä)

> **Revision 2 (CP2 approved 2026-07-13).** Story 007 (bolt 021): status labels split
> — `enabled` renders as a unique "In your cart" badge, `accepted` as "Accepted"; the
> re-enable form drops the T&C checkbox for "Terms accepted on {date}" + "Switch to
> this proposal"; locked-cart banner and enabled proposal detail gain "Resume normal
> shopping" (new Disable controller, form_key/CSRF, ≤3-line delegation, sections
> invalidation). Live browser verification required (bolt-017 lesson).

## Purpose

`Vendor_SalesProposalHyva` — the presentational layer (enforcement stays server-side):
customer account "My Proposals" section, enable flow with CSRF protection, and
locked-cart UX. Theme-isolated per the Hyvä compatibility-module convention; the
domain and API remain fully functional without it.

## Scope

### In Scope
- Module skeleton: registration.php, module.xml (depends on Api + implementation
  modules), composer.json, **Hyvä Tailwind registration** (tailwind-source.css +
  `hyva_config_generate_before` observer — required or Tailwind classes won't compile)
- "My Proposals" account section: list with status badges, detail view; ViewModels
  (`ProposalList`, `ProposalView`); layout XML + customer account navigation link.
  **Bolt split (clarified at the bolt-013 design gate):** the read side — list, detail,
  status/expiry badges from `effective_status` (never raw status, ADR-009), and the
  ADR-012 presentation duty (totals labelled excl. tax & shipping, an explanatory note
  that tax/carriage are added at checkout, and NO promotion/free-shipping promises per
  the ADR-012 amendment) — is bolt 013. `IsCartLocked`, all locked-cart UX and the
  enable action need guard 011 and endpoint 009 and are bolt 014; 013's "locked
  indicators" are presentational status markers only
- Enable controller: POST with form_key, `CsrfAwareActionInterface`, delegates to
  shared `ProposalManagement::enable`, redirects to cart/checkout
- Locked-cart UX: disabled qty/remove controls, lock banner linking to proposal,
  minicart badge via customer-section data; guard errors surfaced as actionable
  message (JSON + `error_code` for AJAX, message block for page requests)
- CSP-compliant templates (no `unsafe-inline`); all output via `$escaper`

### Out of Scope
- Any business rule or lock decision (server-side, units 002/003/004); Luma
  fallback theme (documented extension path); Hyvä Checkout customization beyond
  standard flow

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-16 | Hyvä frontend (account section, enable flow, locked-cart UX) | Should |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| ProposalList/ProposalView ViewModels | Read-side presentation | customer's proposals, statuses |
| IsCartLocked ViewModel | Locked-cart signal | current quote → lock state |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| List/detail render | Account section pages | customer session | Hyvä templates |
| Enable POST | Activate proposal | proposal id + form_key | redirect + messages |
| Locked-cart render | Cart page UX | quote lock state | disabled controls + banner |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 6 |
| Must Have | 2 |
| Should Have | 4 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-hyva-module-skeleton | Skeleton + Tailwind registration | frontend-hyva | Should | Complete |
| 002-my-proposals-account-section | List + detail + nav + ViewModels | frontend-hyva | Should | Complete |
| 003-enable-controller | CSRF POST enable + redirect | frontend-hyva | Should | Complete |
| 004-locked-cart-ux | Disabled controls, banner, minicart badge | frontend-hyva | Should | Complete |
| 005-locked-cart-ux-defects | Fix Hyvä control disabling, checkout-page coverage, activated re-enable | frontend-hyva | Must | Complete |
| 006-cart-lock-status-and-configure-guard | Fix CartLockStatus quote resolution, neutralize Edit anchor, add GuardCartConfigure, rebuild Tailwind CSS | frontend-hyva | Must | Complete |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 002-proposal-management-api | Shared ProposalManagement services, /mine data |
| 003-checkout-materialization | Enable flow produces the locked cart |
| 004-cart-lock-guard | Guard errors surfaced in UX |

### Depended By
| Unit | Reason |
|------|--------|
| — | Terminal presentation layer |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Hyvä theme (licensed) | Rendering stack | Medium — evaluator stack assumption; domain testable without it |
| Hyvä Checkout / Luma fallback | Checkout completion | Low |

---

## Technical Context

### Suggested Technology
Hyvä templates (Tailwind + Alpine.js); ViewModels over blocks; customer-section data
(sections.xml) for minicart badge; `CsrfAwareActionInterface` + form_key for the
enable POST.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| ProposalManagement::enable | Service | PHP contract (shared with REST) |
| Customer section data | JS section | sections.xml |

### Data Storage
None — reads via ViewModels / service contracts.

---

## Constraints

- Presentational only: zero enforcement logic client-side
- 80/20 effort split — this unit is the 20%, submittable-without (test constraint)
- CSP: no `unsafe-inline`; all output `$escaper`-escaped (project standard)

---

## Success Criteria

### Functional
- [ ] Account section renders list + detail in both proposal states
- [ ] Enable flow activates cart and redirects to cart/checkout
- [ ] Locked cart renders disabled controls + explanatory banner + minicart badge
- [ ] Checkout completes (Hyvä Checkout or Luma fallback)

### Non-Functional
- [ ] CSP-compliant, escaped output throughout

### Quality
- [ ] Templates reviewed; no business logic in templates; PSR-12 clean PHP

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 013-proposal-frontend-hyva | simple | 001, 002 | Skeleton + account section |
| 014-proposal-frontend-hyva | simple | 003, 004 | Enable flow + locked-cart UX |
| 016-proposal-frontend-hyva | simple | 005 | Replan: fix locked-cart UX coverage gaps found post-release |
| 017-proposal-frontend-hyva | simple | 006 | Replan: fix CartLockStatus quote-resolution bug + 3 more defects found live-verifying bolt 016 |

---

## Notes

Hyvä skeleton (incl. Tailwind registration) deliberately lives here, not in unit 001
— theme isolation per specialist review.
