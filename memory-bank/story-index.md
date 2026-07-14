# Global Story Index

## Overview
- **Total stories**: 49
- **Generated**: 0
- **Completed**: 48 (3 of them with test debt — bolts 020/021/022 shipped without their test stages by user decision)
- **Deferred**: 1 (012-status-rename-migration)
- **Last updated**: 2026-07-13T15:03:02Z (revision 2 stories appended)

---

## Stories by Intent

### 001-immutable-quote-system

#### Unit 001-proposal-domain (module) — 12 stories

- [x] **001-module-skeletons** (module): Backend module skeletons + sequence - Must - ✅ COMPLETE → bolt 001-proposal-domain
- [x] **002-di-preferences-and-acl-root** (module): DI preferences + ACL umbrella root - Must - ✅ COMPLETE → bolt 001-proposal-domain
- [x] **003-proposal-db-schema** (model): Declarative schema, 2 tables + indexes - Must - ✅ COMPLETE → bolt 002-proposal-domain
- [x] **004-proposal-models-and-resources** (model): Entities, resource models, collections - Must - ✅ COMPLETE → bolt 002-proposal-domain
- [x] **005-proposal-repository** (module): Repository + identity map + getByQuoteId - Must - ✅ COMPLETE → bolt 002-proposal-domain
- [x] **006-lifecycle-state-machine** (module): State machine + transition matrix - Must - ✅ COMPLETE → bolt 003-proposal-domain
- [x] **007-domain-events** (module): Typed payloads + dispatch - Must - ✅ COMPLETE → bolt 003-proposal-domain
- [x] **008-audit-trail-observer** (module): JSON audit log observer - Must - ✅ COMPLETE → bolt 003-proposal-domain
- [x] **009-expiration-cron** (cron): Cron + read-time expiry derivation - Must - ✅ COMPLETE → bolt 003-proposal-domain
- [x] **010-linkage-integrity** (module): order_id index, getByOrderId, conditional delete + quote cascade, order extension attributes - Must - ✅ COMPLETE → bolt 015-proposal-domain *(replan: defects found in bolt 006's design — ADR-013)*
- [x] **011-lifecycle-split-state-machine** (module): Split activated → enabled ⇄ accepted; renamed events + disabled payload - Must - ✅ COMPLETE → bolt 018-proposal-domain *(revision 2)*
- [ ] **012-status-rename-migration** (model): status data patch for existing rows - Must - ⏸ DEFERRED *(user, 2026-07-13: no data migration now; schema rename absorbed into story 011 / bolt 018)*

#### Unit 002-proposal-management-api (api) — 7 stories

- [x] **001-create-proposal-service** (module): create + open/revoke via StateMachine - Must - ✅ COMPLETE → bolt 004-proposal-management-api
- [x] **002-draft-item-management** (module): Draft-only item mutations - Must - ✅ COMPLETE → bolt 004-proposal-management-api
- [x] **003-service-validation-errors** (module): Validation matrix + error codes - Must - ✅ COMPLETE → bolt 004-proposal-management-api
- [x] **004-sales-plane-rest-routes** (api): webapi.xml + acl.xml sales plane - Must - ✅ COMPLETE → bolt 005-proposal-management-api
- [x] **005-customer-mine-endpoints** (api): /mine + ownership validation - Must - ✅ COMPLETE → bolt 005-proposal-management-api
- [x] **006-enable-endpoint-delegation** (api): POST /mine/:id/enable → materializer - Must - ✅ COMPLETE → bolt 009-proposal-management-api
- [x] **007-disable-endpoint-and-terms-gating** (api): POST /mine/:id/disable + status-conditional accept_terms - Must - ✅ COMPLETE → bolt 020-proposal-management-api *(revision 2; ⚠️ API tests skipped by user — debt in bolt 020 test-report)*

#### Unit 003-checkout-materialization (orders) — 7 stories

- [x] **001-materializer-quote-build** (orders): Quote build with converted custom prices - Must - ✅ COMPLETE → bolt 007-checkout-materialization
- [x] **002-activation-preflight-checks** (orders): Currency + salability gates - Must - ✅ COMPLETE → bolt 007-checkout-materialization
- [x] **003-total-verification-rollback** (orders): base_grand_total check + rollback - Must - ✅ COMPLETE → bolt 007-checkout-materialization
- [x] **004-idempotent-re-enable** (orders): Re-enable switches existing cart - Must - ✅ COMPLETE → bolt 008-checkout-materialization
- [x] **005-order-placed-observer** (orders): activated → ordered + order_id - Must - ✅ COMPLETE → bolt 008-checkout-materialization
- [x] **006-re-enable-as-transition** (orders): accepted → enabled transition + auto-demotion + terms gate - Must - ✅ COMPLETE → bolt 019-checkout-materialization *(revision 2; supersedes 004's transition semantics)*
- [x] **007-disable-resume-shopping** (orders): enabled → accepted, restore ordinary kept cart (FR-17) - Must - ✅ COMPLETE → bolt 019-checkout-materialization *(revision 2)*

#### Unit 004-cart-lock-guard (module) — 7 stories

- [x] **001-cart-lock-guard-service** (module): Guard service + exception + cache - Must - ✅ COMPLETE → bolt 010-cart-lock-guard
- [x] **002-cart-item-and-coupon-seams** (module): Item + coupon plugins - Must - ✅ COMPLETE → bolt 010-cart-lock-guard
- [x] **003-blocked-attempt-events-audit** (module): Block event + audit - Must - ✅ COMPLETE → bolt 010-cart-lock-guard
- [x] **004-address-and-shipping-seams** (module): Billing/shipping plugins - Must - ✅ COMPLETE → bolt 011-cart-lock-guard
- [x] **005-login-merge-guard** (module): Quote::merge + login observer - Must - ✅ COMPLETE → bolt 011-cart-lock-guard
- [x] **006-admin-order-create-seam** (module): Admin order create block - Must - ✅ COMPLETE → bolt 011-cart-lock-guard
- [x] **007-payment-retry-window** (module): ordered joins the locked set + retried-order re-link (defect B-1) - Must - ✅ COMPLETE → bolt 024-cart-lock-guard *(fail-first E2E proven)*

#### Unit 005-pricing-extensions (orders) — 3 stories

- [x] **001-custom-fee-totals-collector** (orders): Pre-tax fee collector + persistence - Must - ✅ COMPLETE → bolt 006-pricing-extensions
- [x] **002-fee-tax-integration** (orders): Associated taxables (WEEE-style) - Must - ✅ COMPLETE → bolt 006-pricing-extensions
- [x] **003-salesrule-exclusion** (orders): Exclude materialized quotes from rules - Must - ✅ COMPLETE → bolt 006-pricing-extensions

#### Unit 006-api-rate-limiting (module) — 4 stories

- [x] **001-request-type-extractor** (module): typeIds for module methods - Must - ✅ COMPLETE → bolt 012-api-rate-limiting
- [x] **002-limit-config-manager** (module): Per-identity limits from config - Must - ✅ COMPLETE → bolt 012-api-rate-limiting
- [x] **003-backpressure-config-wiring** (configuration): system.xml + di.xml composites - Must - ✅ COMPLETE → bolt 012-api-rate-limiting
- [x] **004-retry-after-plugin** (module): Retry-After header on 429 - Must - ✅ COMPLETE → bolt 012-api-rate-limiting

#### Unit 007-proposal-frontend-hyva (frontend-hyva) — 9 stories *(module renamed Vendor_SalesProposalUi, story 009)*

- [x] **001-hyva-module-skeleton** (frontend-hyva): Skeleton + Tailwind registration - Should - ✅ COMPLETE → bolt 013-proposal-frontend-hyva
- [x] **002-my-proposals-account-section** (frontend-hyva): List + detail + ViewModels - Should - ✅ COMPLETE → bolt 013-proposal-frontend-hyva
- [x] **003-enable-controller** (frontend-hyva): CSRF POST enable + redirect - Should - ✅ COMPLETE → bolt 014-proposal-frontend-hyva
- [x] **004-locked-cart-ux** (frontend-hyva): Disabled controls + banner + badge - Should - ✅ COMPLETE → bolt 014-proposal-frontend-hyva
- [x] **005-locked-cart-ux-defects** (frontend-hyva): Fix Hyvä control disabling, checkout-page coverage, activated re-enable - Must - ✅ COMPLETE → bolt 016-proposal-frontend-hyva *(replan: defects found in bolt 014's shipped UX)*
- [x] **006-cart-lock-status-and-configure-guard** (frontend-hyva): Fix CartLockStatus quote resolution, neutralize Edit anchor, add GuardCartConfigure, rebuild Tailwind CSS - Must - ✅ COMPLETE → bolt 017-proposal-frontend-hyva *(replan: defects found live-verifying bolt 016)*
- [x] **007-status-labels-and-switch-ux** (frontend-hyva): "In your cart"/"Accepted" badges, switch form w/o T&C re-prompt, "Resume normal shopping" - Must - ✅ COMPLETE → bolt 021-proposal-frontend-hyva *(revision 2; ⚠️ live verification + controller tests skipped by user — debt in bolt 021 test-report)*
- [x] **008-live-verification-fixes** (frontend-hyva): stale lock after order place, cart fee row, order/invoice/creditmemo fee row - Must - ✅ COMPLETE → bolt 022-proposal-frontend-hyva *(replan: user live-testing findings, recorded retroactively; ⚠️ test debt logged)*
- [x] **009-rename-to-salesproposal-ui** (frontend-hyva): rename Vendor_SalesProposalHyva → Vendor_SalesProposalUi + move FeeTotal/layouts/totals_sort into the Ui module - Must - ✅ COMPLETE → bolt 023-proposal-frontend-hyva

---

## Stories by Status

- **Planned**: 0
- **Deferred**: 1 (012-status-rename-migration — no data migration wanted now)
- **Test debt**: 3 (stories 007/api, 007/frontend-hyva, 008/frontend-hyva — shipped without test stages, user decision 2026-07-13; see bolt 020/021/022 records)
- **Generated**: 0
- **In Progress**: 0
- **Completed**: 48

## Stories by Priority

- **Must**: 45
- **Should**: 4 (frontend-hyva originals, FR-16 — 80/20 split)
