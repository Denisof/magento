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
| 2026-07-13 | **Revision 2 — lifecycle split (CP1 re-run 2026-07-13T15:03Z, pending CP2)**: `activated` splits into `enabled` (materialized cart IS the customer's active cart; at most one per customer) ⇄ `accepted` (terms signed, binding, cart kept but inactive). New transitions: `enabled ⇄ accepted` (disable / re-enable, both audited events); enabling proposal B auto-demotes enabled proposal A to `accepted`; `ordered` reachable only from `enabled`. New FR-17: customer disable ("Resume normal shopping") restores the most recent ordinary kept cart or a fresh empty one, never implicitly re-enables another proposal; new REST route `POST /mine/:id/disable`. T&C: `accept_terms` required only on `open → enabled`; re-enable shows "Terms accepted on {date}", never re-prompts, never overwrites `terms_accepted_at`. Full vocabulary rename (constants, `activated_at`→`enabled_at`, events `salesproposal_enabled`/new `salesproposal_disabled`, audit, UI labels "In your cart"/"Accepted", data patch for stored rows). Revoke stays draft/open only — accepted is binding. Expert consult: magento-orchestrator (B2B Negotiable Quotes analog) recommended derived cart-focus; user explicitly chose the stored status pair for audited cart switches, accepting bidirectional matrix edges | User-reported UX defects: two proposals both read "Activated" while only one cart is active; no path out of a locked cart except ordering or enabling another proposal; re-enable form re-prompted T&C for an already-accepted offer | Yes — CP1 rev2 (5 decisions) + CP2 approved 2026-07-13. Artifacts: FR-3/6/9/12/14/16 revised, FR-17 added; 6 stories (001: 011–012, 002: 007, 003: 006–007, 007: 007); bolts 018–021 planned. CP3 expert completeness check (magento-orchestrator): 15 findings triaged — folded in: guard set-membership {enabled, accepted} (verified real: CartLockGuard.php:65 checks status equality; FR-7 amended), auto_demoted/superseded_by = event+audit only (no columns), source_status constructor-asserted, single-enabled row lock under concurrency, resumeOrdinaryCart TOCTOU re-check + repository save, both rate-limit wiring points, accept_terms silent-ignore documented; dismissed with evidence: cron sequencing (cron filters `open`), revoke-from-accepted (PO decision rev2-E), login-merge (existing FR-7 seams + guard fix), observer 500 risk (catches Throwable — anomaly-audit note added), events.xml + patch idempotency (already specified) |
| 2026-07-13 | Replan bolt 022-proposal-frontend-hyva added (story 008-live-verification-fixes) — recorded RETROACTIVELY after the user asked why no stories/bolts existed for three ad-hoc fixes (commits 6e4745a, c933f22, f4f0828: stale lock section after order placement; missing fee row in Hyvä cart totals; missing fee row on order/invoice/creditmemo, storefront + admin). Process correction: live-verification fixes must get a story + bolt at the time of fixing, as bolt 017 established | User live-testing against bolt 021's skipped-verification debt | Unit 007 story count 7 → 8; bolt count +1; test debt now spans bolts 020/021/022 |
| 2026-07-13 | Replan bolt 016-proposal-frontend-hyva added (story 005-locked-cart-ux-defects) | Manual post-release verification found 3 gaps against already-approved story 004-locked-cart-ux ACs: Hyvä cart-page control disabling is a no-op (banner JS targets Luma DOM ids), the standalone `/checkout` page has zero lock-UX coverage (no `checkout_index_index.xml`), and `ProposalView::canEnable()` hides re-enable once a proposal is `activated` even though the backend switch-back path (unit 003 story 004-idempotent-re-enable) already supports it. `CartLockGuard` enforcement (unit 004) unaffected — these are presentational/view-model defects, not new requirements | Unit 007 story count 4 → 5; bolt count 2 → 3; no change to units/requirements/bolt counts elsewhere |
| 2026-07-13 | Replan bolt 017-proposal-frontend-hyva added (story 006-cart-lock-status-and-configure-guard) | Live verification of bolt 016 against a real materialized proposal (with the user) found bolt 016's fixes did not actually render: `CartLockStatus` read `CheckoutSession::getQuoteId()` (the raw, not-yet-resolved session value) instead of `getQuote()->getId()`, so its answer depended on which customer-data section resolved first — poisoning every one of bolts 014/016's presentation surfaces (drawer, badge, both banners) at once. Fixing it and re-verifying live surfaced 3 more real defects, all fixed the same session: the cart-page "Edit" `<a>` link was never actually disabled (a disabled `<fieldset>` never reaches anchors), the reconfigure page itself was never server-side guarded (new `GuardCartConfigure` plugin added to unit 004's existing seam family), and this environment's Hyvä Tailwind CSS had never been rebuilt after this module's templates were added (missing `.w-5`/`.h-5` caused the lock icon to render at an unconstrained native size — fixed by installing the container's missing `@parcel/watcher` binary and running the theme's build). Also fixed a layout-XML quirk: `<referenceBlock template="...">` silently doesn't apply to the vendor `cart-drawer` block in this Magento/Hyvä version; `<action method="setTemplate">` does. `CartLockGuard`'s lock *decision* (unit 004) is unchanged — `GuardCartConfigure` is a new caller of it, not a new rule | Unit 007 story count 5 → 6; bolt count 3 → 4; one new file in unit 004's `Vendor\SalesProposal\Plugin\Checkout` namespace (existing seam family, no new decision logic) |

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
3. ~~Construction bolts 001–017~~ ✅ complete
4. **Revision 2** (CP2 approved 2026-07-13; CP3 pending): lifecycle split `enabled ⇄ accepted`,
   disable/resume-shopping (FR-17), terms gate, vocabulary rename — bolts **018 → 019 → 020 → 021**
5. **Construction**: `/specsmd-magento-construction-agent --unit="001-proposal-domain"` starting with
   bolt `018-proposal-domain` (branch `feature/immutable-quote-system`)

## Dependencies

_TBD after unit decomposition._
