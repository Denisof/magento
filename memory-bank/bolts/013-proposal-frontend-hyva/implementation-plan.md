---
stage: plan
bolt: 013-proposal-frontend-hyva
created: 2026-07-12T23:30:00Z
---

## Implementation Plan: Proposal Frontend (Hyvä) — read side

> DESIGN ONLY. This document is the Stage 1 artifact for the
> `simple-construction-bolt` type (`implementation-plan.md`). No production code is
> written in this stage. Stage 2 (Implement) and Stage 3 (Test) follow after the
> design gate.

### Objective

Deliver the presentational read side of `Vendor_SalesProposalHyva`:

1. A theme-isolated Hyvä compatibility module skeleton whose Tailwind classes compile
   into the active theme (story 001).
2. A customer-account **"My Proposals"** section — a status-badged list and a detail
   view with locked indicators, expiry, fees and totals — driven entirely by
   ViewModels, escaped throughout, CSP-compliant, and never leaking another customer's
   data (story 002).

Enforcement stays server-side. This bolt renders; it decides nothing. The interactive
enable POST (needs endpoint 009) and the locked-cart UX (needs guard 011) are **bolt
014** and are explicitly out of scope here — but the seams for them are named below so
014 plugs in without re-cutting 013's files.

### Environment verdict (gate-blocking check)

- **Hyvä IS installed and active — NOT blocking.**
  - `composer show`: `hyva-themes/magento2-default-theme 1.4.4`,
    `hyva-themes/magento2-theme-module 1.4.4`,
    `hyva-themes/magento2-compat-module-fallback 1.1.4`, plus base-layout-reset and
    graphql-view-model. Present under `vendor/hyva-themes/`.
  - `core_config_data`: `design/theme/theme_id = 4` → **`Hyva/default`** is the active
    frontend theme (default scope). `Magento/luma` (id 3) and `Magento/blank` (id 1)
    remain registered as fallbacks.
  - The active theme is a **Tailwind v4** build
    (`vendor/hyva-themes/magento2-default-theme/web/tailwind/tailwind-source.css` uses
    `@import "tailwindcss" source(none)`, `@source "../../**/*.phtml"`, and
    `@import "@hyva-themes/hyva-modules/css"`). This changes the module-registration
    detail (see Technical Approach → Tailwind).
  - A working reference already exists in this repo:
    `app/code/MyCompany/BannerSlider` registers itself for Hyvä Tailwind via
    `etc/frontend/events.xml` → `Observer\RegisterModuleForHyvaConfig` and ships
    `view/frontend/tailwind/tailwind-source.css`. We copy this exact pattern.

### Deliverables

**Story 001 — module skeleton + Tailwind registration**

- `app/code/Vendor/SalesProposalHyva/registration.php`
- `app/code/Vendor/SalesProposalHyva/etc/module.xml` — `<sequence>` on
  `Vendor_SalesProposalApi` and `Vendor_SalesProposal` (load-order only; no hard PHP
  dependency on Hyvä so the domain/API run without this module).
- `app/code/Vendor/SalesProposalHyva/composer.json` — `require` the Api and
  implementation modules; **`suggest`** (not require) `hyva-themes/magento2-theme-module`
  per Hyvä compatibility-module convention (the module must install and stay inert on a
  non-Hyvä stack).
- `app/code/Vendor/SalesProposalHyva/etc/frontend/events.xml` — observer on
  `hyva_config_generate_before`.
- `app/code/Vendor/SalesProposalHyva/Observer/RegisterModuleForHyvaConfig.php` — adds
  the module's `src` path to Hyvä's Tailwind merge config via `ComponentRegistrar`
  (mirrors the BannerSlider/Hyva_Theme observer verbatim; constructor injection,
  `declare(strict_types=1)`, `: void`).
- `app/code/Vendor/SalesProposalHyva/view/frontend/tailwind/tailwind-source.css` —
  module-level Tailwind source entry (may be minimal / a header comment); its real job
  is to exist at the auto-discovered path so the generated `hyva-source.css` `@source`-
  scans this module's `.phtml`.
- `Test/Unit/Observer/RegisterModuleForHyvaConfigTest.php` (Stage 3).

**Story 002 — account section (list + detail + nav + ViewModels)**

- `etc/frontend/routes.xml` — frontName `salesproposal`, router `standard`.
- Controllers (GET, account-area, read-only):
  - `Controller/Proposal/Index.php` — the list page.
  - `Controller/Proposal/View.php` — the detail page (reads `proposal_id` param).
  - Both implement `HttpGetActionInterface` **and
    `Magento\Customer\Controller\AccountInterface`** so core's
    `Magento\Customer\Controller\Plugin\Account` enforces login + redirects a guest
    automatically (see Technical Approach → Auth). The enable POST controller is
    **014**, not here.
- ViewModels (`ArgumentInterface`):
  - `ViewModel/ProposalList.php` — returns the current customer's proposals for the
    list (root-level fields + fees only; **no items** per ADR-006).
  - `ViewModel/ProposalView.php` — returns one owned, fully-hydrated proposal (items +
    fees + totals + expiry) for the detail page; exposes the presentation helpers
    (badge class map, effective status, expiry rendering, tax/shipping note).
  - A small shared `ViewModel/StatusPresenter.php` (or methods on the two above) mapping
    `effective_status` → label + **literal** Tailwind badge classes.
- Layout XML:
  - `view/frontend/layout/customer_account.xml` — adds the "My Proposals" nav link
    (`Magento\Customer\Block\Account\SortLinkInterface` / `Link\Current` block).
  - `view/frontend/layout/salesproposal_proposal_index.xml` — list page; block
    `cacheable="false"`; wires `ProposalList`.
  - `view/frontend/layout/salesproposal_proposal_view.xml` — detail page; block
    `cacheable="false"`; wires `ProposalView`.
- Templates (`.phtml`, Tailwind + escaped, CSP-safe):
  - `view/frontend/templates/proposal/list.phtml` — table/cards of proposals + status
    badges + expiry; empty-state message when the customer has none.
  - `view/frontend/templates/proposal/view.phtml` — items, fees, totals, expiry,
    locked indicators, and the tax/shipping presentation note.
  - `view/frontend/templates/proposal/list/empty.phtml` (optional split) — escaped
    empty state.
- Tests (Stage 3): `Test/Unit/ViewModel/*` and `Test/Integration/*` per the
  verification list below.

### Dependencies

- **005-proposal-management-api** (required): supplies the read contract the ViewModels
  call — `Vendor\SalesProposalApi\Api\ProposalQueryInterface::listMine(int $customerId,
  SearchCriteriaInterface)` and `getMine(int $customerId, int $proposalId)`. Ownership
  is enforced inside the service (`OwnershipValidator`); a foreign customer's proposal
  is reported as `NoSuchEntityException`, indistinguishable from "does not exist"
  (existence-oracle defence). The ViewModel resolves `$customerId` from the customer
  session and passes it — it never widens access and never reads an id from the request.
- **Data contracts** consumed: `ProposalInterface` (+ `ProposalExtensionInterface`
  attributes `is_expired`, `effective_status`), `ProposalItemInterface`,
  `FeeInterface`.
- **Hyvä theme-module** (runtime, active): provides `hyva_config_generate_before`,
  the CSP viewmodel, `$secureRenderer`, and the Tailwind build pipeline.
- **014 (enables)**: the detail view is the host for 014's enable button/form; the lock
  banner (014) links back to the detail route. Design seams noted, not built.

### Technical Approach

#### Module & Tailwind registration (Tailwind v4 aware)

- Register via `etc/frontend/events.xml` → `Observer\RegisterModuleForHyvaConfig`,
  which appends `['src' => <module-relative-path>]` to the `config` DataObject
  (`Hyva\Theme\Observer\RegisterModuleForHyvaConfig` and the BannerSlider clone are the
  reference). Hyvä's `HyvaModulesConfig::gatherConfigData()` writes these into
  `app/etc/hyva-themes.json`; the theme's build then merges each module and `@source`-
  scans its `.phtml`.
- Ship `view/frontend/tailwind/tailwind-source.css` at the conventional path so the
  generated `hyva-source.css` picks it up. Because the active theme is **Tailwind v4**
  (`@source` globs + `@hyva-themes/hyva-modules`), no per-module `tailwind.config.js`
  content array is edited; discovery is path + events.xml based. **Confirm during
  implement** which Hyvä CLI regenerates config on this stack
  (`bin/magento hyva:config:generate` and the theme's `npm run build` /
  `build:prod`), and that the class appears in the compiled CSS (acceptance criterion).
- **Purge-safety rule (call out to the theme developer):** status→badge Tailwind classes
  MUST be complete literal strings in PHP/template (a map of `effective_status` →
  `'bg-green-100 text-green-800 ...'`), never built by concatenation, or Tailwind's
  scanner will not see them and purge will strip them. If any dynamic class is
  unavoidable, add a `@source inline(...)` safelist entry in `tailwind-source.css`.

#### Data flow (ViewModels over blocks)

- ViewModels implement `Magento\Framework\View\Element\Block\ArgumentInterface`, wired
  via layout `<argument name="view_model" xsi:type="object">`. Templates receive data
  **exclusively** from the ViewModel — zero business/query logic in `.phtml`.
- `ProposalList` resolves the customer id from the session and calls
  `listMine($customerId, $searchCriteria)`. Per ADR-006 the list carries no items;
  the template renders name / effective status badge / expiry / grand total only.
- `ProposalView` reads `proposal_id` from the request, resolves the session customer id,
  and calls `getMine($customerId, $proposalId)`. A non-owned or missing id surfaces as
  `NoSuchEntityException` → the controller renders a not-found/forward-noroute result
  (no data leak, matches the edge case in story 002).
- **Expiry / status (FR-10, ADR-009):** the badge is driven by the
  `effective_status` extension attribute and `is_expired`, NEVER by `getStatus()`
  (stored status may lag the cron). No state computed in the frontend.
- **Expiry countdown:** render `expires_at` server-side into the store timezone
  (`Magento\Framework\Stdlib\DateTime\TimezoneInterface`) AND emit the raw UTC instant
  as a `data-` attribute; an Alpine.js component ticks a client-side countdown from it.
  Purely cosmetic — `is_expired` is the source of truth for the "expired" state.

#### The tax / shipping presentation duty (ADR-012) — assigned to THIS bolt

The proposal `grand_total` is `Σ(qty × negotiated_price) + Σ(fees)` in base currency —
**pre-tax and without shipping** (requirements FR-6/FR-8; ADR-012). At checkout the
customer's `base_grand_total` is legitimately higher: it additionally carries tax and
carriage. The design duty ADR-012 flags ("wondering why the customer's final bill
exceeds the proposal total") lands on the **detail view here** (the first place the
customer sees the total) and again on the checkout summary in **014**:

- Label the total unambiguously, e.g. **"Total (excl. tax & shipping)"**, and render a
  short escaped note: *tax and shipping are calculated at checkout based on your
  delivery address and are added to this total; the negotiated prices above do not
  change.* Copy is presentational and comes from a ViewModel method / phrase, not a
  hard-coded template string, so it is testable and translatable.
- **ADR-012 amendment (no promos):** a negotiated cart receives **no cart-rule benefit
  at all**, free shipping included. The UI must **not** promise or hint at promotions,
  coupons, or free-shipping thresholds anywhere in this section.
- Fees are shown as their own labelled lines (`FeeInterface::getLabel/getAmount`);
  their tax is added at checkout like any tax — do not render a fee "tax" line here.

#### Customer authentication & ownership (security)

- **Confirmed pattern (specialist-validated against core):** both controllers implement
  the **marker interface `Magento\Customer\Controller\AccountInterface`**. Core wires
  `Magento\Customer\Controller\Plugin\Account` as a plugin on that interface
  (`vendor/magento/module-customer/etc/frontend/di.xml`), which enforces authentication
  and redirects a guest to `customer/account/login` automatically — no manual
  `Session::authenticate()` call needed, and it works for a custom-namespace controller
  because the plugin type-hints the marker, not a base class. This keeps authentication
  (core plugin) cleanly separate from authorization/ownership (the read service).
- Ownership is NOT a frontend concern beyond passing the session customer id: the
  service enforces it (one service, per project standard). The ViewModel resolves the id
  from `Magento\Customer\Model\Session` and must never accept a customer id from the
  request.

#### Full Page Cache (the list must never be cached publicly)

- **Mechanism: `cacheable="false"`** on the proposal blocks in both account layout
  handles. This forces the whole page uncacheable in FPC (a single non-cacheable block
  makes the response uncacheable), guaranteeing one customer's proposals are never
  stored and served to another. We set it **explicitly** rather than relying on the
  account area being uncacheable by default. No ESI and no private-content JSON is
  needed for 013 (the pages are full server-rendered and already behind login).
  - *Note:* the minicart badge / customer-section data mechanism (`sections.xml`,
    private content) belongs to **014** (locked-cart badge), not here.

#### CSP compliance (2.4.4+, no unsafe-inline)

- All dynamic output through `$escaper` (`escapeHtml`, `escapeHtmlAttr`, `escapeUrl`).
- Alpine.js interactivity is expressed as HTML attributes (`x-data`, `x-text`, `:class`)
  per Hyvä's pattern — no inline `<script>` event handlers.
- **Confirmed mechanism (specialist-validated):** any genuinely-needed inline
  `<script>`/`<style>` is emitted through `$secureRenderer`
  (`Magento\Framework\View\Helper\SecureHtmlRenderer`, auto-injected into every `.phtml`
  by `Magento\Framework\View\TemplateEngine\Php` — no DI needed):
  `$secureRenderer->renderTag('script', [...], $js, false)` for a nonce'd script,
  `renderStyleAsTag()` instead of any `style="…"` attribute, and
  `renderEventListenerAsTag()` instead of any inline `onclick`. Never write an inline
  `style=`/`on*=` attribute. Prefer keeping JS out of the page entirely; the countdown
  is cosmetic and can be a tiny nonce'd `Alpine.data()` registration or omitted for MVP.

#### Routes & naming

- frontName `salesproposal`; routes `salesproposal/proposal/index` (list) and
  `salesproposal/proposal/view` (detail).
- Layout handles: `salesproposal_proposal_index`, `salesproposal_proposal_view`, plus
  `customer_account` for the nav link.
- Account nav link via `SortLinkInterface` in `customer_account.xml`.

### Acceptance Criteria

- [ ] `setup:upgrade` registers and enables `Vendor_SalesProposalHyva`, loading after
      `Vendor_SalesProposalApi` and `Vendor_SalesProposal` (module.xml `<sequence>`).
- [ ] With the module disabled, domain + REST API remain fully functional (optional
      frontend module).
- [ ] `hyva_config_generate_before` observer registers the module's path; after a theme
      rebuild a Tailwind class used only in this module's `.phtml` is present in the
      compiled CSS (not purged).
- [ ] A logged-in customer sees only their own proposals in the list, each with a
      status badge; the section renders correctly for open and non-open (activated /
      expired) states; an empty state renders when there are none.
- [ ] The detail view renders items, negotiated prices, fees, totals, expiry, and
      locked indicators; the total is labelled excl. tax & shipping with the explanatory
      note; no promotion/free-shipping is promised.
- [ ] A proposal past `expires_at` (cron not yet run) shows an "Expired" badge via the
      `is_expired` / `effective_status` extension attributes, not `getStatus()`.
- [ ] URL-tampering to another customer's `proposal_id` yields not-found/denied with no
      data leak.
- [ ] A guest hitting either page is redirected to login.
- [ ] The list/detail pages are never stored in FPC (`cacheable="false"`).
- [ ] Every dynamic value is `$escaper`-escaped; no `unsafe-inline` CSP violation; no
      business logic in any template.
- [ ] `phpcs --standard=PSR12` clean; strict types, constructor injection, PHPDoc.

### Verification list (for the Stage 3 test author)

**Unit-testable (PHP, `Test/Unit`):**
1. `RegisterModuleForHyvaConfig` observer appends exactly one `['src' => …]` record and
   preserves pre-existing `extensions` (mock `ComponentRegistrar`, `Observer`,
   `DataObject`).
2. `StatusPresenter` / badge mapping: each `effective_status` → correct label + the
   expected **literal** class string; unknown status → safe default (no exception).
3. `ProposalList` passes the session customer id (not a request value) to `listMine`;
   returns the collection unchanged; handles an empty result (empty state signal).
4. `ProposalView` passes the session id + request `proposal_id` to `getMine`; surfaces
   `NoSuchEntityException` to the caller (mock the query service — legal + illegal
   paths, including a foreign id mapped to `NoSuchEntityException`).
5. Expiry rendering: given `is_expired=true` with a stored status of `open`, the
   presenter yields the "expired" presentation (never reads `getStatus()`).
6. Tax/shipping note + total-label helpers return the expected escaped phrases; fees are
   projected to label/amount rows.

**Integration-testable (`Test/Integration`, real Magento + DB):**
7. ViewModel wired through DI against a fixtured customer with proposals in several
   states returns only that customer's rows (list) and the fully-hydrated detail
   (items + fees) for an owned id.
8. Cross-customer: `getMine` for another customer's proposal id throws
   `NoSuchEntityException` (ownership enforced downstream; the ViewModel/controller
   renders not-found).
9. Layout renders: the `customer_account` handle exposes the "My Proposals" link; the
   two page handles resolve their blocks + ViewModels without layout errors.
10. FPC: the list/detail response is marked non-cacheable (assert the block's
    `cacheable="false"` takes effect / `X-Magento-Cache-Debug`-style check).

**Manual / browser (cannot be asserted in PHPUnit):**
11. Tailwind: a module-only class compiles into the theme CSS after
    `hyva:config:generate` + theme build (purge does not strip it).
12. CSP: load both pages with the 2.4.4+ policy in report-only/enforce and confirm zero
    `unsafe-inline` violations (Alpine attributes + any nonce'd script).
13. Rendering fidelity of both states, long name/PO truncation (no layout break / XSS),
    zero-item + fees-only proposal, timezone-correct expiry display.
14. Disabled-module smoke: domain/API unaffected; observer inert with no Hyvä present.

### Contradictions / clarifications found in prior artifacts

1. **`IsCartLocked` ViewModel scope.** The unit-brief lists `IsCartLocked` among the
   account-section ViewModels, but story 002 lists only `ProposalList` / `ProposalView`,
   and `IsCartLocked` is a locked-cart (story 004) artifact requiring guard 011.
   **Resolution:** `IsCartLocked` is **bolt 014**, not 013. 013's "locked indicators"
   are presentational markers derived from the proposal's own status (a read-only offer),
   unrelated to the cart lock.
2. **"detail view with locked indicators" wording.** Reconfirmed as visual-only status
   markers; the enforcement (`CartLockGuard`) is server-side (FR-7) and not touched
   here.
3. **Tax/shipping presentation ownership was unassigned.** FR-16's story text does not
   explicitly name it, yet ADR-012 flags it as a real UI duty. This plan assigns the
   **detail-view** portion to 013 (first place the total is shown) and the **checkout
   summary** portion to 014. Flagged as an open question for the gate in case the
   product owner wants it consolidated in 014.
4. **Tailwind v4, not v3.** The active theme (`Hyva/default 1.4.4`) is a Tailwind v4
   build (`@source` globs, `@hyva-themes/hyva-modules`), so there is no per-module
   `tailwind.config.js` `content[]` to edit — registration is path + events.xml only.
   Not a contradiction with the stories (they say "appends its path to the Tailwind
   config"), but the mechanism detail differs from older Hyvä docs; recorded so the
   implementer does not chase a v3 `tailwind.config.js`.

### Open questions for the design gate

1. **Auth pattern — RESOLVED (specialist-confirmed):** controllers implement
   `Magento\Customer\Controller\AccountInterface`; core's `Plugin\Account` handles
   login enforcement + guest redirect. No open decision remains.
2. **CSP inline mechanism — RESOLVED (specialist-confirmed):** `$secureRenderer`
   (`SecureHtmlRenderer`) is the nonce path; open sub-decision is only whether to ship
   the optional countdown script at all (see Q4).
3. **Tax/shipping note placement:** keep the detail-view note in 013, or defer the whole
   tax/shipping-vs-proposal-total explanation to 014's checkout summary? (Recommendation:
   keep a note in 013; it is where the customer first sees the total.)
4. **Countdown scope:** is a live countdown wanted for MVP, or is a store-timezone
   `expires_at` timestamp + "Expired" badge sufficient (avoids all inline-JS/CSP cost)?
   (Recommendation: timestamp + badge for 013; live countdown is a nice-to-have.)
5. **List richness:** stories cap this at a simple list (no pagination/filtering).
   Confirm no pagination is required even for customers with many proposals
   (`SearchCriteria` supports it if later needed).

### ADR candidates (do not edit decision-index.md in this stage)

- **ADR-candidate A — "The customer-facing total is labelled ex-tax/ex-shipping, and the
  UI promises no promotions."** Records the ADR-012 presentation duty: how the storefront
  reconciles the pre-tax, no-carriage proposal total with the higher checkout
  `base_grand_total` so it does not read as a price change, and the explicit rule that a
  negotiated cart shows no cart-rule/free-shipping benefit. Binds both 013 (detail) and
  014 (checkout summary).
- **ADR-candidate B — "Storefront read pages are uncacheable-by-block, not by
  convention."** Records `cacheable="false"` as the deliberate FPC mechanism for
  customer-specific proposal pages (rejecting reliance on implicit account-area
  behaviour, and rejecting ESI/private-content for full server-rendered read pages).
- **ADR-candidate C — "Hyvä Tailwind registration is path + event based (v4)."** Records
  that module Tailwind contribution is via `hyva_config_generate_before` +
  `tailwind-source.css` path discovery under Tailwind v4, and the literal-class /
  `@source inline` purge-safety rule — so future frontend modules do not add a v3
  `tailwind.config.js`.
</content>
</invoke>
