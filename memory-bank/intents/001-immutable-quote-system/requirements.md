---
intent: 001-immutable-quote-system
phase: inception
status: approved
created: 2026-07-11T16:02:47Z
updated: 2026-07-13T15:03:02Z
approved: 2026-07-13 (revision 2 CP2; original CP2 2026-07-11T20:31:17Z)
revision: 2 — lifecycle split enabled/accepted + disable flow (CP1 2026-07-13)
---

# Requirements: Immutable Quote System

## Intent Overview

Build a superior Immutable Quote System for a B2B Magento 2 platform (Logiscenter
technical test). Sales representatives compose quotes with negotiated prices that
customers can view, activate, and check out — but never modify.

The chosen approach (see `/APPROACH.md`) models the immutable quote as a **Sales
Proposal aggregate** (data-model Option C): an independent domain with its own tables,
repository, and lifecycle state machine, materialized into a native Magento quote only
at customer activation. A single `CartLockGuard` enforces immutability through
checkout. This consolidates 6–8 legacy micro-tables (immutability, expiration, T&C,
customer PO reference, custom fees, item sorting) into one aggregate — the answer to
the test's critical micro-table architecture problem.

Source documents: `TECHNICAL_TEST.md` (problem statement), `APPROACH.md` (blueprint).
Domain-expert verification (magento-orchestrator, 2026-07-11) informed FR-6, FR-7,
FR-8, FR-11, FR-13 and the currency/tax decisions below.

## Business Goals

| Goal | Success Metric | Priority |
|------|----------------|----------|
| Price integrity for negotiated quotes | Zero modification paths on immutable quotes across covered seams; negotiated price survives `collectTotals()` and order conversion exactly | Must |
| Address micro-table proliferation | 8–10 auxiliary tables + JOIN fan-out collapse to 2 tables; proposal load = 2 queries | Must |
| Full API-first management | Complete CRUD + lifecycle REST API, 2 auth planes, SearchCriteria support | Must |
| Audit compliance | Every state change and blocked attempt logged (who/what/when/IP/result) | Must |
| Customer multi-quote UX | Customer can list, view, switch between, and check out multiple quotes — and leave a locked cart to resume normal shopping at any time | Must |

---

## Functional Requirements

### FR-1: Create Proposal (Sales Plane)
- **Description**: Sales plane (admin token / OAuth integration) creates a proposal in
  `draft` status for a registered customer, scoped to one store, with: name,
  optional customer reference (PO), optional `expires_at`, custom fees, and a
  `currency_code` snapshot of the website base currency at creation time.
- **Acceptance Criteria**: POST `/V1/sales-proposals` returns 200 with proposal ID and
  status `draft`; `created_by_id`/`created_by_type` recorded; validation errors return
  400 with machine-readable `error_code` (unknown customer, expiry in past, negative fee).
- **Priority**: Must

### FR-2: Manage Proposal Items (Draft Only)
- **Description**: Items are added/updated/removed by SKU with qty, negotiated unit
  price (website base currency), and sort order — allowed **only** in `draft` status.
  v1 supports simple products only.
- **Acceptance Criteria**: POST `/V1/sales-proposals/:id/items` succeeds in `draft`
  (200) and fails in any other status (409/400 with `error_code`); validation rejects
  unknown SKU, qty ≤ 0, price < 0; non-simple product types rejected with explicit message.
- **Priority**: Must

### FR-3: Lifecycle State Machine
- **Description**: Proposal status is a stored first-class field managed by a single
  `StateMachine` class: `draft → open → enabled`, then `enabled ⇄ accepted`
  (disable / re-enable), `enabled → ordered`, plus `revoked` (from draft/open) and
  `expired` (from open). Every transition dispatches a domain event and writes an
  audit record. No other class sets the status field.

  **Revised 2026-07-13 (CP1 revision 2)** — the former single `activated` status
  conflated two distinct business facts and is split:
  - **`enabled`** — the proposal's materialized cart IS the customer's current active
    cart. Invariant: a customer has **at most one** `enabled` proposal at any time.
  - **`accepted`** — terms were accepted and the offer is binding (materialized cart
    kept, locked, inactive), but it is not the customer's current cart.

  Cart focus is therefore a stored, audited state — not a derived projection. Two
  rules keep the single-enabled invariant true:
  - Enabling proposal B while proposal A is `enabled` **automatically transitions A
    `enabled → accepted`** (audited, event-dispatching) in the same operation, before
    B becomes `enabled`.
  - `accepted` is binding: `revoked` remains reachable only from draft/open, and
    expiry never applies past `open` (an accepted offer does not lapse — ADR-009
    unchanged).

  **Migration (pre-production, breaking change accepted)**: the `activated_at` column
  is renamed `enabled_at` via declarative schema (first-enablement moment;
  `terms_accepted_at` unchanged). The data patch remapping stored `activated` rows
  (active-cart row → `enabled`, others → `accepted`) is **deferred** (user decision
  2026-07-13, bolt 018 Stage 2): no existing-data migration for now — pre-existing
  `activated` rows require a documented manual UPDATE or a dev-data reset.
  Constants, REST payloads, event names (FR-14), audit lines, and UI labels (FR-16)
  follow the rename; no `activated` vocabulary survives.
- **Acceptance Criteria**: Each legal transition succeeds and persists; every illegal
  transition throws `InvalidTransitionException` (unit-tested for the full matrix,
  including the new bidirectional pair and the still-illegal self-transitions);
  enabling a second proposal demotes the first to `accepted` with its own event and
  audit line, and an integration test proves at most one `enabled` proposal per
  customer; `accepted → ordered` is illegal (checkout requires the cart to be active,
  hence `enabled`); status never recomputed from other sources (except read-time
  expiry derivation, FR-10); the migration data patch maps existing rows correctly.
- **Priority**: Must

### FR-4: Full Repository Contract
- **Description**: `ProposalRepositoryInterface` implements `get`, `getList(SearchCriteria)`,
  `save`, `delete`, `deleteById`, `getByQuoteId`, `getByOrderId` with filters, pagination, and
  sorting. Request-scope identity map caches repeated `get()` and both linkage lookups within a
  request (negative answers cached — most carts and most orders were never negotiated).
  **Deletion is conditional (ADR-013)**:
  - a proposal with an `order_id` **cannot be deleted** — the order's `base_grand_total` contains its
    fee, whose explanation lives only on the proposal;
  - a proposal without an order **can** be deleted, and **its materialized quote is deleted with it**.
    This is a security rule, not housekeeping: the cart lock guard decides lock state by asking
    `getByQuoteId()`, so deleting an `enabled` (or `accepted`) proposal would leave its kept cart *unlocked*,
    and a qty change then wipes `custom_price` via core's `Quote\Item\Updater` — one call that drops
    the negotiated prices out of a live cart. Cascading the delete leaves no cart to unlock.
  **Resulting invariant: a materialized quote exists only while its proposal exists.**
  The reverse is not true and needs no rule: Magento may delete the *quote* at any time
  (`Magento\Sales\Cron\CleanExpiredQuotes` does so on a schedule); the proposal then keeps a dead
  link and there is simply no cart to unlock.
- **Acceptance Criteria**: Integration tests cover CRUD and `getList` with filter
  (customer_id, status), pagination, and sort; second `get()` for the same ID within a
  request issues no additional query.
- **Priority**: Must

### FR-5: Customer Listing & Viewing (Customer Plane)
- **Description**: Registered customers list and view **their own** proposals via
  customer-token endpoints (`/mine`); ownership is validated in the service layer.
  Guests are out of scope.
- **Acceptance Criteria**: GET `/V1/sales-proposals/mine` returns only the caller's
  proposals; GET `/mine/:id` for another customer's proposal returns 403/404 (no data
  leak); API test covers cross-customer denial.
- **Priority**: Must

### FR-6: Enablement & Materialization
- **Description**: Customer enables an `open` proposal → `ProposalMaterializer` builds a
  native Magento quote: deactivate current active cart (kept), create quote, add items
  with negotiated prices **converted base → display currency via `PriceCurrency::convert()`
  before `setCustomPrice()`/`setOriginalCustomPrice()`**, apply fees, link
  `materialized_quote_id`, transition `open → enabled`. First-time enabling constitutes
  T&C acceptance (APPROACH §3: `terms_accepted_at` replaces the TermsAndConditions
  micro-table): the request must carry explicit `accept_terms: true`; the service
  records `terms_accepted_at` (UTC) before materialization and the transition stamps
  `enabled_at`. Pre-flight checks: proposal
  `currency_code` matches the website's current base currency (refuse with clear error
  otherwise); all SKUs salable in requested qty (block activation with actionable
  message otherwise — never silently reduce qty);
  **store prices must be configured tax-EXCLUSIVE** (`tax/calculation/price_includes_tax = 0`,
  read via `Magento\Tax\Model\Config::priceIncludesTax()`) — refuse activation with a clear
  error otherwise. A negotiated price in this module means an ex-tax price, which is the B2B
  norm and what "negotiated prices in website base currency" has meant throughout. In a
  tax-inclusive store Magento *extracts* the tax from the entered price, so `base_subtotal`
  would no longer equal `Σ(custom_price × qty)` and the post-flight check below would abort
  every activation for a reason that has nothing to do with the offer. Refusing at the door,
  next to the currency-drift check, states the limit instead of failing obscurely.
  Supporting tax-inclusive stores is a documented extension path (IMPROVEMENTS.md): it needs a
  decision about what a negotiated price *means* there, not just a different comparison field.
  **Post-flight (corrected 2026-07-12 — see ADR-012)**: after a full `collectTotals()`,
  `quote.base_subtotal + <fee segment base amount>` must equal the proposal's
  `grand_total`, or the whole operation aborts.
  It is deliberately **not** compared against `quote.base_grand_total`. The proposal's
  `grand_total` is `Σ(qty × negotiated_price) + Σ(fees)` — base currency, **pre-tax, and
  without shipping** — because tax depends on the shipping address and shipping on the
  chosen carrier, neither of which exists when an offer is composed. `base_grand_total`
  additionally contains tax and shipping, so the original comparison could only ever have
  held in an untaxed store with no carriage: in any real store **every activation would
  have aborted and no customer could accept an offer**. The verification pins the
  *negotiated* money, which is the money the module exists to protect; tax and shipping
  are Magento's to add on top.
  **Re-enable (revised 2026-07-13, CP1 revision 2)** is a real transition
  `accepted → enabled` (event + audit, no longer a status-silent convergence): it
  switches the kept materialized cart back to active — **or re-materializes a fresh one
  when that cart no longer exists** (ADR-013; Magento deletes old quotes on a schedule,
  so "the cart is still there" is not an assumption the flow may make) — and demotes any
  other `enabled` proposal to `accepted` first (FR-3). Re-enable does **NOT** require or
  re-record terms acceptance: `accept_terms` is required only on the `open → enabled`
  transition; on re-enable it is ignored and `terms_accepted_at` is never overwritten —
  the UI shows the original acceptance date instead of a checkbox (FR-16). Enabling an
  already-`enabled` proposal remains a service-level idempotent no-op (self-transitions
  stay illegal in the matrix, ADR-008).
- **Acceptance Criteria**: Integration test with differing display currency proves
  `quote_item.base_price` equals the negotiated base price and that
  `quote.base_subtotal + fee segment` equals the proposal total after full
  `collectTotals()` — **including in a store with tax configured and a shipping method
  selected**, where `base_grand_total` legitimately exceeds the proposal total; enablement
  with out-of-stock SKU is blocked, audited, and dispatches an event; a negotiated-total
  mismatch rolls back (no half-materialized quote, no status change); double-enable
  creates no second quote and no second event; re-enable of an `accepted` proposal
  succeeds **without** `accept_terms`, restores the negotiated cart byte-identically,
  dispatches `salesproposal_enabled`, and leaves `terms_accepted_at` untouched.
- **Priority**: Must

### FR-7: Modification Prevention (CartLockGuard)
- **Description**: One `CartLockGuard::assertMutable(quote, operation)` service is the
  only place deciding lock state (lookup by `materialized_quote_id`, request-cached).
  It throws `ProposalLockedException` with a context-aware, actionable message.
  **Revision 2**: lock state = linkage found AND proposal status in **{`enabled`,
  `accepted`}** — an `accepted` proposal's kept inactive cart stays locked (it is a
  binding offer awaiting re-enable); `ordered` stays unlocked as before. The
  pre-revision check was a single equality against `activated` (CartLockGuard.php:65),
  so this is a deliberate behavioral change shipped with the rename (story 011), not
  a side effect.

  **The rule (corrected 2026-07-12 — see ADR-012): immutability is about the OFFER, not
  about the TRANSACTION.** The guard blocks what would change what was negotiated; it must
  not block what the customer needs in order to *pay* for it.

  Enforcement seams — **blocked** (each plugin ≤3 lines, delegating to the guard):
  - `CartItemRepositoryInterface::save/deleteById` (items/qty — also load-bearing for
    price integrity: core `Updater` silently wipes `custom_price` on qty updates)
  - `CouponManagementInterface::set/remove`
  - **Storefront cart plane (added at the bolt-010 design gate — this list originally
    forgot it):** `Checkout\Model\Cart::addProduct/addProductsByIds/updateItems/
    updateItem/removeItem`, plus the `Checkout\Controller\Cart\UpdateItemQty`
    controller, which sets qty on the session quote item directly with no service
    seam. The cart PAGE never calls `CartItemRepositoryInterface`; without these
    seams FR-16's "enforcement is server-side" is false for every browser user
  - `Quote::merge()` plugin **and** `load_customer_quote_before` observer (login-time
    guest-cart merge bypass)
  - Admin "Create New Order" seam (`AdminOrder\Create` path) — block mutation of a
    customer's locked active quote

  Explicitly **allowed** (previously listed as blocked, which made checkout impossible):
  - `ShippingInformationManagementInterface::saveAddressInformation` — this is the
    checkout shipping step (`POST /V1/carts/mine/shipping-information`). Blocking it
    means the customer cannot enter a shipping address or choose a carrier, so the
    locked cart could never be paid for and FR-9 ("customer completes standard
    checkout") would be unachievable.
  - `BillingAddressManagementInterface::assign` — the payment step, for the same reason.
  - Payment operations — never intercepted (as before).

  Neither allowed operation can touch a negotiated price: item prices are pinned by
  `setCustomPrice()` and defended by the item-repository seam. Shipping and billing
  addresses move only tax (statutory) and carriage (chosen by the customer) — both of
  which sit outside the proposal's `grand_total` by definition (FR-6).

  **Documented out of scope**: GraphQL cart mutations and Multishipping (known
  bypasses, extension path described in ARCHITECTURE.md).
- **Acceptance Criteria**: Integration tests prove each **blocked** seam throws
  `ProposalLockedException` on a materialized quote and passes on a normal quote;
  **and that a customer CAN save shipping information, choose a carrier, assign a billing
  address and place the order on a locked quote** — a checkout that cannot complete is a
  failure of this FR, not a success; login with a guest cart does not merge into a locked
  quote; blocked attempts are audited (FR-15) and dispatch
  `salesproposal_modification_blocked`.
- **Priority**: Must

### FR-8: Cart Price Rule Exclusion
- **Description**: Materialized proposal quotes are excluded from cart price rule
  (SalesRule) evaluation — automatic rules must not stack on negotiated prices
  (coupons are already guard-blocked).
- **Acceptance Criteria**: Integration test: with an active site-wide cart rule, a
  materialized quote's totals show no discount and equal the proposal total; a regular
  cart still receives the discount.
- **Priority**: Must

### FR-9: Checkout & Order Conversion
- **Description**: Customer completes **standard, unmodified** Magento checkout on the
  locked cart: they choose a shipping address and carrier and a billing address and pay,
  exactly as on any cart (corrected 2026-07-12, ADR-012 — the earlier "addresses/shipping
  presented from fixed data" is dropped: the proposal carries no addresses, and the guard
  no longer blocks the checkout steps). The items and their negotiated prices are what is
  fixed. On order placement an observer transitions the proposal `enabled → ordered`,
  stores `order_id`; the lock releases naturally (quote becomes inactive). `accepted →
  ordered` does not exist: checkout requires the proposal's cart to be the active cart.
  The fee reaches the order without a single new column on a core table: it is summed into
  `quote.base_grand_total`, which `fieldset.xml` copies quote → order.
  **The order references its proposal through extension attributes, not a column (ADR-013)**:
  `OrderInterface::getExtensionAttributes()->getSalesProposalId()` and `->getSalesProposal()`,
  populated by a plugin on `OrderRepositoryInterface` and **batch-loaded** on `getList()` so the admin
  order grid does not N+1. Backed by the `SALES_PROPOSAL_ORDER_ID` index and a request-cached
  `getByOrderId()`. So `GET /V1/orders/:id` returns the order *with the offer it came from*, and the
  fee line renders from data the order itself hands you.
  No foreign key is used: `Magento\Sales\Cron\CleanExpiredQuotes` deletes quotes on a schedule, so an
  FK into `quote` would either cascade that cron into deleting proposals or make it fail outright —
  which is why exactly one module in the codebase FKs into `quote`, and it is `Magento_Quote` itself.
  Consequently a proposal in `ordered` status **cannot be deleted** — the order's total
  would keep a fee its display could no longer explain.
- **Acceptance Criteria**: Integration test places an order from a materialized quote
  **through the real checkout path** (save shipping information, select a carrier, assign
  billing, place order) in a store **with tax configured**: the order's `base_subtotal`
  plus the fee equals the proposal total, `base_grand_total` additionally contains tax and
  shipping, the proposal becomes `ordered` with `order_id` set, `salesproposal_ordered` is
  dispatched, and the fee line renders on the order; deleting an `ordered` proposal is
  refused.
- **Priority**: Must

### FR-10: Expiration
- **Description**: Cron transitions `open → expired` past `expires_at` (stored/compared
  in UTC, rendered in store timezone). Expiry is additionally derived at read time so
  display and guard decisions never lag the cron; an expired proposal cannot be enabled.
- **Acceptance Criteria**: Cron run flips overdue proposals and dispatches
  `salesproposal_expired`; enabling a proposal whose `expires_at` passed (even before
  cron ran) is rejected with an actionable error; unit tests cover the boundary
  (exactly-now, timezone).
- **Priority**: Must

### FR-11: Taxable Custom Fees
- **Description**: Proposal fees (label + fixed amount + tax class) are applied via a
  custom totals collector registered **before tax** (sort order between subtotal and
  tax), exposing fees as associated taxables consumed by `CommonTaxCollector`
  (WEEE-style mechanism), so fees are taxed and survive to order/invoice.
- **Acceptance Criteria**: Integration test with a taxable fee: quote and order show
  fee amount + correct tax per the fee's tax class; fee appears on the order totals;
  proposal `grand_total` verification (FR-6) accounts for fee tax.
- **Priority**: Must

### FR-12: REST API Surface
- **Description**: Two auth planes.
  Sales plane (granular ACL under umbrella resource `Vendor_SalesProposal::proposal`
  with children `::create`, `::manage_items`, `::revoke`, `::view_all`):
  `POST /V1/sales-proposals` · `POST /V1/sales-proposals/:id/items` ·
  `POST /V1/sales-proposals/:id/open` · `GET /V1/sales-proposals/:id` ·
  `GET /V1/sales-proposals?searchCriteria=` · `GET /V1/customers/:customerId/sales-proposals` ·
  `DELETE /V1/sales-proposals/:id` (revoke).
  Customer plane (`self` resource + service-layer ownership check):
  `GET /V1/sales-proposals/mine` · `GET /V1/sales-proposals/mine/:id` ·
  `POST /V1/sales-proposals/mine/:id/enable` (body `accept_terms: true` required only
  when the proposal is `open` — otherwise 400 `terms_not_accepted`, materializer never
  invoked; on re-enable of an `accepted` proposal the field is ignored, FR-6) ·
  `POST /V1/sales-proposals/mine/:id/disable` (revision 2 — FR-17: `enabled → accepted`,
  restores normal shopping; **409** `proposal_not_enabled` when the proposal is not `enabled`
  — corrected 2026-07-13 at bolt 019: a well-formed request against a moved-on proposal is a
  conflict per ADR-011, exactly like `proposal_not_draft`; the original "400" was wrong).
  `webapi.xml` and `acl.xml` live in the **Api module** (MSI precedent). Input
  validation at the service layer; errors carry HTTP-correct status + `error_code`.
- **Acceptance Criteria**: API tests per endpoint: happy path, 401 (no token),
  403 (missing ACL / cross-customer), 400 (validation matrix), correct status codes.
- **Priority**: Must (DELETE endpoint: Should)

### FR-13: Rate Limiting (Native Backpressure Framework)
- **Description**: Reuse Magento's Backpressure framework (2.4.6+) instead of a custom
  limiter — its `SlidingWindowEnforcer` is invoked automatically by the webapi
  `RequestValidator` on every REST call, before dispatch, for both auth planes.
  Module provides (~150 LOC): a `RequestTypeExtractor` matching the module's service
  contract methods (e.g. `ProposalManagementInterface::create` → typeId
  `proposal-create`); a `LimitConfigManagerInterface` returning per-identity-type
  limits (customer / admin / IP — integrations without a user fall back to IP) read
  from system.xml store config (default 100 req/hour, `LimitConfig(100, 3600)`);
  di.xml wiring into the composite extractor/config managers (Quote module's
  `OrderLimitConfigManager` as the template); a thin plugin (~20 LOC) adding the
  `Retry-After` header, which core does not set — implemented as an around-plugin on
  `Magento\Webapi\Controller\Rest\RequestValidator::validate()` (the private
  `checkBackpressure()` is not interceptable) that catches the 429 `WebapiException`
  for the module's own typeIds and sets `Retry-After = period − (gmtTimestamp mod
  period)` — seconds to the end of the current window slot, computed from the limit
  config alone (no Redis read; approximation under sliding-window smoothing, noted in
  ARCHITECTURE.md). Fail-open is built into `SlidingWindowEnforcer` (logger errors →
  request proceeds).
  **Deployment requirement**: Redis counter backend
  (`backpressure/logger/type=redis` in env.php) — documented in README; without it
  the limiter is inert (fail-open), never blocking.
- **Acceptance Criteria**: API test: request #101 within the window returns 429 with
  `Retry-After`; non-module routes unaffected; thresholds changeable in admin config;
  unit tests cover extractor matching (only module typeIds returned) and per-identity
  limit resolution; fail-open verified with unavailable logger.
- **Priority**: Must

### FR-14: Domain Events
- **Description**: Typed payload objects (no raw arrays) for:
  `salesproposal_created`, `salesproposal_opened`, `salesproposal_enabled` (renamed
  from `salesproposal_activated`, revision 2 — dispatched on both `open → enabled` and
  `accepted → enabled`, payload carries the source status), `salesproposal_disabled`
  (new — `enabled → accepted`, carries whether it was an explicit disable or an
  auto-demotion by enabling another proposal, and that other proposal's id),
  `salesproposal_revoked`, `salesproposal_expired`, `salesproposal_ordered`,
  `salesproposal_modification_blocked` (quote_id, proposal_id, operation, actor).
- **Acceptance Criteria**: Each state machine transition and each guard block
  dispatches its event exactly once (integration-observed); payload objects are typed
  and documented in ARCHITECTURE.md.
- **Priority**: Must

### FR-15: Audit Trail
- **Description**: An observer subscribed to the domain events (domain emits, audit
  listens) writes structured JSON lines to a dedicated
  `var/log/sales_proposal_audit.log` (PSR-3): who (`created_by_type` + id / customer id),
  what, when (ISO 8601), IP, result. Blocked modification attempts are audited too.
- **Acceptance Criteria**: Every legal transition, every blocked attempt, and every
  rate-limit rejection produces one parseable JSON line with all five fields;
  operational logging stays in a separate log file.
- **Priority**: Must

### FR-16: Hyvä Frontend
- **Description**: `SalesProposalHyva` module (presentational only; enforcement is
  server-side): customer account section "My Proposals" (list with status badges,
  detail view with locked indicators) via ViewModels; enable button = POST with
  form_key to a `CsrfAwareActionInterface` controller delegating to shared
  `ProposalManagement::enable`; locked-cart UX (disabled qty/remove controls, lock
  banner linking to the proposal, minicart badge via customer-section data); guard
  errors surface as the actionable message (JSON + `error_code` for AJAX, message
  block for page requests). CSP-compliant (no `unsafe-inline` assumptions, Magento 2.4.4+).

  **Status presentation (revision 2)**: customer-facing labels follow the split
  lifecycle — `enabled` renders as **"In your cart"** (distinct badge), `accepted` as
  **"Accepted"**; at most one proposal ever shows "In your cart". The enable form has
  two honest variants: first-time accept (`open`) shows the T&C checkbox and "Accept
  and enable"; re-enable (`accepted`) shows **no checkbox** but the line "Terms
  accepted on {date}" and a "Switch to this proposal" button. The locked-cart banner
  and the `enabled` proposal's detail page both offer a **"Resume normal shopping"**
  disable action (POST with form_key, delegating to FR-17's service in ≤3 lines).
- **Acceptance Criteria**: Account section renders draft/open/enabled/accepted/
  ordered/revoked/expired labels with "In your cart" unique per customer; enable flow
  activates the cart and redirects to cart/checkout; re-enable form shows acceptance
  date and no T&C checkbox; disable action restores the previous cart and redirects
  with a confirmation message; locked cart renders disabled controls and the
  explanatory banner; checkout completes (Hyvä Checkout or Luma fallback); all output
  escaped via `$escaper`.
- **Priority**: Should (test-mandated but explicitly lower priority: 80/20 split)

### FR-17: Disable & Resume Normal Shopping (revision 2, 2026-07-13)
- **Description**: A customer can leave a locked proposal cart without ordering:
  `ProposalManagementInterface::disable(proposalId)` transitions `enabled → accepted`
  through the state machine (event + audit), keeps the materialized cart (locked,
  deactivated — never deleted; the proposal stays binding and re-enable-able), and
  restores the customer's **most recent ordinary kept cart** — the latest inactive
  quote that is NOT a proposal-materialized cart (`getByQuoteId()` negative) — as the
  active cart, re-collecting totals on reactivation. When no such cart exists (first
  purchase, or `CleanExpiredQuotes` removed it), a fresh empty active cart is created.
  Disabling **never implicitly re-enables another proposal** — resuming a different
  proposal is always an explicit re-enable (FR-6). Ownership validated in the service
  layer; disabling a proposal that is not `enabled` fails **409** `proposal_not_enabled`
  (corrected 2026-07-13, bolt 019 — a state conflict per ADR-011, not bad input; no state
  change, audited as a blocked action). Exposed on the customer plane REST route (FR-12)
  and the storefront (FR-16).
- **Acceptance Criteria**: Integration test: enable a proposal on top of a non-empty
  cart, disable, and the original cart is active again with its items and totals
  intact while the proposal reads `accepted` and its kept cart remains locked;
  disable with no prior cart yields an empty active cart; a subsequent re-enable
  restores the negotiated cart byte-identically; `salesproposal_disabled` dispatched
  and audited exactly once per disable; disable on `open`/`accepted`/`ordered`
  proposals returns 400 `proposal_not_enabled`; API test covers the new route's happy
  path, 401, cross-customer denial, and 400 matrix.
- **Priority**: Must

---

## Non-Functional Requirements

### Performance
| Requirement | Metric | Target |
|-------------|--------|--------|
| Proposal load (vs 8–10 JOIN legacy pattern) | Queries per proposal read | ≤ 2 (proposal + items) |
| Guard lock check | Queries per request | ≤ 1 (indexed by `materialized_quote_id`, request-cached) |
| Account listing | Query plan | Index-backed (`customer_id + status`), no N+1 across page |
| Expiration cron | Query plan | Index-backed (`status + expires_at` — equality column first; measured 10× fewer rows examined than `expires_at + status` on an aged table), batch update |

### Scalability
| Requirement | Metric | Target |
|-------------|--------|--------|
| Metadata consolidation | Auxiliary tables for proposal-flow features | 2 (vs 8–10 micro-tables) |
| New metadata feature cost | Schema change | 1 column on aggregate, no new table/JOIN |

### Security
| Requirement | Standard | Notes |
|-------------|----------|-------|
| Sales plane auth | Admin token / OAuth integration | Granular ACL, umbrella parent `Vendor_SalesProposal::proposal` |
| Customer plane auth | Customer token, `self` | Ownership validated in service layer, not only webapi |
| Rate limiting | Two-tier (FR-13) | Fail-open on infrastructure errors |
| Frontend POST | form_key + `CsrfAwareActionInterface` | Enable action |
| CSP | Magento 2.4.4+ policy | No `unsafe-inline` in Hyvä templates |

### Reliability
| Requirement | Metric | Target |
|-------------|--------|--------|
| Materialization atomicity | Failure behavior | Full rollback on any step failure or total mismatch; no partial state |
| Re-enable idempotency | Repeat enables | No duplicate quotes; deterministic active-cart switch |
| Rate limiter failure mode | API availability | Fail-open; limiter bug never degrades non-module REST routes |

### Compliance / Audit
| Requirement | Standard | Notes |
|-------------|----------|-------|
| Audit trail | Structured JSON, PSR-3 | who/what/when/IP/result for every state change + blocked attempt |
| Currency integrity | Snapshot check | `currency_code` recorded at creation; materialization refuses on base-currency drift |

---

## Constraints

### Technical Constraints

**Project-wide standards**: loaded from `.claude/CLAUDE.md` / memory-bank standards by
the Construction Agent (strict types, PSR-12, DI, exception chaining, testing bar,
observability) — not duplicated here.

**Intent-specific constraints**:
- Deliverable = Magento 2 modules on branch `feature/immutable-quote-system`;
  3-module split: `SalesProposalApi` (contracts + webapi.xml + acl.xml),
  `SalesProposal` (domain), `SalesProposalHyva` (frontend)
- Negotiated prices defined in **website base currency**; `currency_code` stored as
  integrity snapshot only (not a pricing input)
- `created_by` modeled as polymorphic pair `created_by_id` + `created_by_type`
  (admin / integration / customer)
- **No foreign keys into core tables** (ADR-013). `materialized_quote_id` and `order_id` are plain
  indexed columns. `Magento\Sales\Cron\CleanExpiredQuotes` deletes quotes on a schedule: an FK with
  CASCADE would let that cron delete negotiated offers, and RESTRICT would break quote cleanup
  store-wide. Exactly one module in the whole codebase FKs into `quote` — `Magento_Quote`, for its own
  children. Integrity is enforced at the repository, which is the single door in and out of the
  aggregate.
- Plugins must be stateless, never mutate `$subject`, never plug classes of the same
  module; `ProposalLockedException` must extend exception types declared by the
  plugged core methods (`LocalizedException` family) to keep `@throws` compatibility
- Simple products only (v1); registered customers only (no guest flow)
- **Revision-2 migration**: the `activated` → `enabled`/`accepted` rename ships as a
  declarative-schema column rename (`activated_at` → `enabled_at`) plus a data patch
  remapping stored statuses (active materialized quote → `enabled`, else `accepted`);
  pre-production, so no API versioning shim is kept
- GraphQL, Multishipping, B2B NegotiableQuote coexistence, customer notifications:
  **out of scope**, documented with extension paths in ARCHITECTURE.md
- Required deliverable docs: ARCHITECTURE.md, README.md, API_DOCUMENTATION.md,
  IMPROVEMENTS.md — IMPROVEMENTS.md must state the v1 limits (simple products only,
  registered customers only) with their extension paths (e.g. configurable/bundle
  support)

### Business Constraints
- Technical test: quality over breadth; value-first build order, submittable at any cut line
- 80% backend / 20% frontend effort split
- Hyvä requires a license — evaluator runs the stack; Api + domain modules fully
  testable without the frontend module

---

## Assumptions

| Assumption | Risk if Invalid | Mitigation |
|------------|-----------------|------------|
| No admin UI needed — sales plane is API-only (API-first per test) | Evaluator expects admin grid | Documented in README; events/API make an admin UI a thin addition |
| Hyvä theme available on evaluator stack | Frontend module can't be demoed | Domain + API fully functional and testable without it |
| Negotiated price survives `collectTotals()` when set as converted display value | Silent price corruption | FR-6 integration test asserts base price after full collect; SalesRule exclusion (FR-8) |
| Single-website deployment for the test | Multi-website currency ambiguity | `currency_code` snapshot + store scoping already handle it |
| Store prices are configured **tax-exclusive** (`tax/calculation/price_includes_tax = 0`) — a negotiated price is an ex-tax price | In a tax-inclusive store Magento extracts tax from the entered price, so `base_subtotal` ≠ `Σ(custom_price × qty)` and FR-6's verification would abort every activation | **Pre-flight refusal** in the materializer with a clear error (next to the currency-drift check), so the limit is stated rather than failing obscurely; supporting tax-inclusive stores is a documented extension path |
| Evaluator on Magento 2.4.6+ (Backpressure framework, CSP, PHP 8.1+) | FR-13 engine unavailable | Stated in README requirements; fail-open means no hard failure |
| Redis available for backpressure counter storage | Rate limiting inert (fail-open) | Documented deployment requirement in README |

---

## Open Questions

| Question | Owner | Due Date | Resolution |
|----------|-------|----------|------------|
| Guard coverage scope (GraphQL/Multishipping) | User | 2026-07-11 | Resolved: out of scope, documented (CP1-A) |
| Cart rules on materialized quotes | User | 2026-07-11 | Resolved: excluded (CP1-B) |
| Fees taxable? | User | 2026-07-11 | Resolved: taxable, pre-tax collector (CP1-C) |
| Currency model | User | 2026-07-11 | Resolved: base-currency pricing + snapshot column (CP1-D) |
| Cart-focus representation: stored status vs derived | User | 2026-07-13 | Resolved: stored pair `enabled` ⇄ `accepted`, audited transitions (CP1 rev2-A) |
| Disable flow cart restoration | User | 2026-07-13 | Resolved: restore most recent ordinary kept cart, fresh empty fallback (CP1 rev2-B) |
| T&C on re-enable | User | 2026-07-13 | Resolved: no re-prompt; `accept_terms` only on `open → enabled` (CP1 rev2-C) |
| `activated` vocabulary migration | User | 2026-07-13 | Resolved: full rename incl. events, columns, data patch (CP1 rev2-D) |
| Revoke from accepted | User | 2026-07-13 | Resolved: no — accepted is binding; revoke stays draft/open only (CP1 rev2-E) |
