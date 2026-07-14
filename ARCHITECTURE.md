# Architecture — Sales Proposal (Immutable Quote) System

**Modules:** `Vendor_SalesProposalApi` (contracts) · `Vendor_SalesProposal` (domain + REST) · `Vendor_SalesProposalUi` (frontend)
**Data model choice:** Option C — separate quote system
**Frontend theme choice:** Hyvä (with the Luma-fallback checkout Hyvä supports)
**Platform:** Magento 2.4.x · PHP 8.1+ · `declare(strict_types=1)` throughout

---

## 1. Executive Summary

The single most important decision in this solution is a domain one, not a technical
one: **an immutable quote is not a cart.** It is a *sales offer document* — composed by
the sales side with negotiated prices, presented to a customer, and converted into a
real Magento cart only at the moment of acceptance. Everything else follows from
drawing the boundary there.

Concretely, the system models a **Proposal aggregate** that lives in its own two
tables, with its own repository, lifecycle state machine, and REST surface. It touches
core Magento at exactly two seams:

1. **The Materializer** (`Vendor\SalesProposal\Model\Materializer\*`) — on customer
   acceptance, builds a native quote via `setCustomPrice()` with the negotiated prices,
   applies the proposal's custom fees through a totals collector, verifies the
   materialized grand total against the proposal, and links the two records.
2. **The Cart Lock Guard** (`Vendor\SalesProposal\Model\CartLockGuard`) — a single
   decision point that keeps the materialized quote immutable through checkout. Every
   interception plugin delegates to it in two or three lines.

Because Magento remains the checkout engine, the solution never re-implements pricing,
tax, or totals — and because the proposal is its own aggregate, every piece of quote
metadata that the legacy codebase spreads across 6–8 auxiliary micro-tables
(immutability flag, expiration, T&C acceptance, customer PO reference, custom fees,
item sorting) becomes **columns of one row**.

### Improvements over the current implementation, at a glance

| # | Legacy weakness | This solution |
|---|---|---|
| 1 | Repository has only `get()`/`save()` | Full contract: `get`, `getList(SearchCriteria)`, `save`, `delete`, `deleteById`, plus `getByQuoteId`/`getByOrderId` (`Model/ProposalRepository.php`) |
| 2 | Zero domain events | 8 lifecycle/guard events with typed payload objects, dispatched from one choke point (`Model/Proposal/StateMachine.php`) |
| 3 | `throw new X(__($e))` loses the chain | Domain exception hierarchy; every rethrow passes the original as `$cause`; zero unchained rethrows in the module |
| 4 | 7 plugins each re-implementing `isImmutable()` | One `CartLockGuard` service; plugins are thin delegations on service contracts |
| 5 | No audit trail | Event-driven structured JSON audit log (who/what/when/IP/result) to a dedicated file, including *blocked* attempts |
| 6 | Status derived on every request, uncached | Status is a stored first-class column; request-scope identity map with negative-result caching |
| 9 | 2 REST endpoints | 12 routes across two auth planes, full SearchCriteria support |
| 10 | No rate limiting | Registered into Magento core's backpressure framework — 429 + `Retry-After`, 100 req/hour default, configurable |
| 11 | Generic "cannot be modified" errors | Operation-specific messages naming the proposal and the next step; machine-readable `error_code` on API responses |
| 12 | Micro-table proliferation (critical) | 8–10 auxiliary tables collapse into 2; list query has zero JOIN fan-out (§3) |

### Module topology (Choice 2: multiple modules)

- **`SalesProposalApi`** holds only interfaces, exceptions, ACL, and webapi routes —
  the stable public surface. Integrations and third-party modules depend on contracts
  without pulling the implementation, mirroring Magento core's own `*Api` module
  convention.
- **`SalesProposal`** is the domain: entities, resource models, repository, state
  machine, materializer, guard, validators, backpressure registration, audit, cron.
- **`SalesProposalUi`** isolates all theme-specific code, following the Hyvä
  ecosystem's compatibility-module convention. A Luma storefront (or a headless
  deployment) installs only the first two modules; enforcement never depends on the
  frontend module because it is entirely server-side.

---

## 2. Data Model Decision

### Chosen: Option C — a separate quote system

**Why not Option A (extend core quote).** Extension attributes on `quote` keep the
proposal's lifetime coupled to Magento's cart lifetime: carts get merged, expired by
cron, truncated, and recalculated. A negotiated offer must survive all of that. Option
A also perpetuates the exact micro-table pattern the test identifies as the critical
problem — each new metadata feature still needs somewhere to live, and "somewhere" is
another auxiliary table.

**Why not Option B alone (one consolidated extension table).** Option B fixes the JOIN
fan-out but keeps the wrong master: the row is still keyed by `quote_id`, so the offer
still cannot exist before a cart does, still cannot outlive a cart, and sales-side
composition still means mutating a live cart that the customer may be looking at.
Consolidation without a correct owning aggregate is a storage optimization, not an
architecture.

**Why Option C.** Once the proposal is its own aggregate, Option B's consolidation
benefit falls out as a *side effect*: all the metadata that was scattered across
micro-tables is simply fields of the proposal. And the feared cost of Option C —
"re-implementing the cart" — never materializes, because the design deliberately does
**not** build a parallel cart engine. The proposal stores SKU, quantity, negotiated
price, and fees; Magento computes everything else at materialization time.

### Schema

Two tables, declared in `Vendor/SalesProposal/etc/db_schema.xml`:

```
sales_proposal
├── entity_id               PK
├── customer_id, store_id   (no FK into core tables — deliberate, see below)
├── status                  varchar — state machine value, stored, not derived
├── name                    human label ("Q3 hardware offer")
├── customer_reference      absorbs the CustomerReference micro-table
├── expires_at              absorbs ExpiredQuote
├── terms_accepted_at       absorbs TermsAndConditions
├── custom_fees             JSON — absorbs CustomFee (typed Fee value objects in PHP)
├── currency_code, grand_total
├── materialized_quote_id   UNIQUE — the only link to a core quote, set at first enablement
├── order_id                set when the order is placed
├── created_by              admin username / integration name
└── created_at / updated_at / enabled_at

sales_proposal_item
├── item_id, proposal_id    FK → sales_proposal, ON DELETE CASCADE
├── sku, qty, negotiated_price
└── sort_order              absorbs QuoteItemSorting
```

Indexes, each backing a real query path:

| Index | Query it serves |
|---|---|
| `SALES_PROPOSAL_CUSTOMER_ID_STATUS` | customer account listing, `/mine` API |
| `SALES_PROPOSAL_MATERIALIZED_QUOTE_ID` | guard lookup on every intercepted cart operation |
| `SALES_PROPOSAL_STATUS_EXPIRES_AT` | expiration cron (status-first: the cron filters on status equality, then range-scans expires_at) |
| `SALES_PROPOSAL_ORDER_ID` | order → proposal reverse lookup on order placement |

**No core table is modified and no FK points into core tables.** `customer_id` and
`materialized_quote_id` are indexed references, not constraints — Magento itself
deletes quotes outside of transactional discipline (cron cleanup, merge), and a
proposal must survive its materialized quote being cleaned up. Linkage integrity is
enforced in the domain layer instead: the repository refuses to delete a proposal once
`materialized_quote_id` or `order_id` is set, and the guard treats a dangling quote
reference as "not locked" (fail-open on a quote that no longer exists, fail-closed on
one that does).

**Custom fees as a JSON column** rather than a third table: fees are a value-object
list that is always read and written with its proposal, never queried independently,
never joined. A child table would reintroduce a micro-table for data with no relational
access pattern. In PHP the column is hydrated into typed `Fee` objects
(`Api/Data/FeeInterface`), so JSON is a storage detail, not an API leak.

### Migration strategy

The legacy `ImmutableQuote` module and this system can coexist during transition:

1. Backfill: one script walks legacy immutable quotes and creates a proposal per
   quote (`status = enabled`, `materialized_quote_id` = the existing quote id,
   items copied from `quote_item` with `custom_price` as the negotiated price).
   Metadata from the sibling micro-tables (expiration, PO reference, fees, sorting)
   maps 1:1 onto proposal columns.
2. Cut-over: disable the legacy module's plugins; the guard takes over enforcement of
   already-materialized quotes immediately because it keys on `materialized_quote_id`.
3. The legacy tables become read-only archives and can be dropped after a retention
   window.

No core data moves; the migration writes only into the new tables.

---

## 3. Micro-Table Architecture Analysis

### Assessment of the current pattern

The micro-table pattern is a symptom of modeling features as *adjectives bolted onto
the quote* ("this quote is immutable", "this quote expires", "this quote has fees")
instead of asking what entity those adjectives actually describe. They all describe
the **offer** — an entity the legacy system never names. Because the offer has no home,
every feature invents a fragment of one: a table, a model, a repository, a plugin to
append its data to the quote, a JOIN to read it back. Eight features → eight fragments
→ 8–10 JOINs and 20–40 extra SELECTs per quote operation, and every new feature makes
it structurally worse. The pattern is not sustainable; it is linear cost growth per
feature with a shared hot path (quote load) as the victim.

### The fix, quantified

| Metric | Legacy pattern | This solution |
|---|---|---|
| Auxiliary tables | 8–10 | 2 |
| Queries to load one proposal | 1 + N JOINs/SELECTs (N = feature count) | 2 uncached (header + items), 0 within a request (identity map) |
| Queries to list a customer's proposals | 1 + N per row worst case | 1 (items deliberately not hydrated in lists — see below) |
| Guard overhead per cart operation | N/A (7 independent checks) | 1 indexed lookup by `materialized_quote_id`, cached per request |
| Cost of feature #9 | new table + model + repository + plugin + JOIN | new column (or JSON key) on the aggregate |

These are not narrative claims: the integration suite
(`Test/Integration/Model/ProposalRepositoryTest.php`) asserts the actual query counts
with the DB profiler and verifies index usage with `EXPLAIN`, so the numbers regress
loudly if a change breaks them.

`getList()` intentionally returns proposal headers without hydrating items. Listing
screens and search APIs never need line items; hydrating them would be either a JOIN
fan-out (the exact disease being cured) or an N+1. Detail views call `get()`, which
hydrates items in one additional query.

### Scalability and an honest scoping note

The consolidation covers metadata that belongs to the *proposal flow*. A feature that
must also apply to ordinary mutable carts (e.g. if CustomFee is charged on regular
checkouts too) is out of this aggregate's scope — consolidating those would be a
separate Option-B-style refactor on the cart side. The claim here is not "no auxiliary
table may ever exist again"; it is that features belonging to the offer stop taxing
the cart hot path entirely, and the pattern for adding them is a column, not a module.

---

## 4. Design Patterns Used

**Repository + SearchCriteria (Persistence).** `ProposalRepository` implements the
full contract and routes `getList()` through Magento's `CollectionProcessorInterface`,
so filtering, sorting, and pagination are the framework-standard implementation rather
than hand-rolled SQL. *Alternative considered:* query-service-only (no repository) —
rejected because the test's weakness #1 is specifically the incomplete repository
contract, and Magento's webapi serialization works best against repository interfaces.

**Identity Map (request scope).** The repository caches loaded proposals per request
in three maps (by id, by quote id, by order id), including *negative* results
(`array_key_exists`, not `isset`), and implements `ResetAfterRequestInterface` so
long-lived processes (queue consumers, application server) don't leak state across
requests. This is what makes the guard effectively free after its first lookup.

**Finite State Machine (State).** `Model/Proposal/StateMachine` owns the transition
table `draft → open → enabled → ordered`, with the park/resume pair `enabled ⇄
accepted` (the customer disables the proposal cart to resume normal shopping, and
re-enables it later without a fresh terms prompt) and `revoked`/`expired` as terminal
branches. It is the *only* writer of the status field; illegal transitions (41 of the
49 possible pairs, including all 7 self-transitions) throw
`InvalidTransitionException` — self-transitions are rejected at the state-machine
level, and the service layer decides where idempotence is appropriate (re-enabling an
already-enabled proposal is a deliberate no-op at the edge, not a hidden
self-transition). *Alternative considered:* status resolver
computing state from underlying facts (the legacy approach) — rejected as the direct
cause of legacy weakness #6 (recomputed on every request, uncacheable, no single write
authority). Only `expired` is additionally derived on read from `expires_at`, so
display never lags the cron that persists it.

**Domain Events with typed payloads (Observer).** §5.

**Guard / centralized policy + thin interception (AOP).** One
`CartLockGuardInterface::assertMutable(int $quoteId, string $operation)` makes every
lock decision; plugins on service contracts delegate to it. Adding a prevention point
costs a 3-line plugin and zero new logic. `CartLockOperation` enumerates the guarded
operations so messages and audit records are consistent per operation. The locked
set is `enabled`, `accepted`, **and `ordered`**: core's
`Checkout\Session::restoreQuote()` reactivates a quote after a failed payment so the
customer can retry, and without `ordered` in the set that retry window would expose
the negotiated composition to mutation. For the common consumed-quote case the
extension is inert by construction — operations only ever reach active carts. *Alternative
considered:* observer on `sales_quote_save_before` — rejected because it fires too
late (after collectTotals side effects) and cannot name the operation being blocked.

**Value Objects.** `Fee`, event payloads, `ErrorCode`, `CartLockOperation` — immutable,
typed, no setters. The webapi layer uses dedicated request DTOs
(`ProposalCreateRequestInterface`, `ProposalItemRequestInterface`) instead of exposing
domain entities as input types, so input mass-assignment is structurally impossible.

**Builder.** `Model/Audit/AuditRecordBuilder` assembles the who/what/when/IP/result
record from resolvers, keeping the observer itself trivial.

**Actor resolution as a service, not a parameter.** No public method accepts "who is
acting" from the caller; `Model/Actor/*` resolves the actor from the authenticated
context (admin session, integration, customer token, cron). A caller can therefore
never spoof the audit trail's `who`.

---

## 5. Event Architecture

All lifecycle events are dispatched from the state machine's single choke point,
strictly **after** the repository save returns — validate → stamp → persist →
dispatch. A persistence failure therefore propagates before any event fires; observers
never see a state the database doesn't have. The one documented exception is
`salesproposal_created` (dispatched by `ProposalManagement` after the initial save,
since creation is not a transition).

Every event carries a `final` typed payload object (`Model/Event/*Payload.php`) — not
a raw array — under the `payload` key.

| Event | Fired when | Payload (beyond proposal id/status/actor) | Primary use cases |
|---|---|---|---|
| `salesproposal_created` | draft created | customer id, store id, created_by | ERP/CRM sync start, notification |
| `salesproposal_opened` | draft finalized → open | expires_at | "your offer is ready" email, webhook |
| `salesproposal_enabled` | customer enables → materialized cart becomes active | materialized quote id, terms_accepted_at | analytics funnel, ERP status update |
| `salesproposal_disabled` | customer parks the proposal cart (`enabled → accepted`) | materialized quote id | analytics, support tooling |
| `salesproposal_ordered` | order placed from locked quote; re-dispatched with the new order id when a payment-retry placement re-links the proposal | order id | commission systems, ERP order link |
| `salesproposal_revoked` | sales side withdraws | actor | customer notification |
| `salesproposal_expired` | cron passes `expires_at` | expires_at | re-engagement campaigns |
| `salesproposal_modification_blocked` | guard refuses an operation | quote id, operation, actor | **audit**, abuse detection, support tooling |

The audit trail is itself the first consumer: a single `AuditTrailObserver` subscribes
to all of the above (`etc/events.xml`) and writes structured JSON lines. This is the
extensibility proof by construction — audit needed zero changes to domain code, and a
webhook or ERP connector plugs in the same way.

**Fail-soft audit:** the observer catches `\Throwable` and reports to the operational
logger instead of rethrowing. A full audit disk or broken handler must never turn into
a refused checkout; the trade-off (a lost audit line, itself logged operationally) is
accepted deliberately.

---

## 6. Performance Optimizations

- **Stored status, not derived.** The legacy resolver recomputed state from three
  sources per request. Here, status is a column; the only read-time derivation is the
  `expires_at < now` predicate.
- **Request-scope identity map with negative caching** (§4). Repeated guard checks and
  entity loads within one request cost zero queries after the first.
- **`getList()` without item hydration** — the listing hot path is one indexed query
  regardless of proposal count (§3).
- **Batch SKU validation.** `ItemRequestValidator` validates all submitted SKUs with a
  single `sku IN (...)` lookup — no per-item query.
- **Every query path is index-backed**, and the integration suite pins this with
  profiler query-counts and `EXPLAIN` assertions, so performance properties are
  tested, not asserted in prose.
- **Deliberately no application-level cache for proposal data.** Proposal reads are
  per-customer and low-frequency; an app cache would add an invalidation protocol
  (every state transition, every item edit) for no measurable win. Considered and
  rejected — the caching requirement is met where it pays (request scope, stored
  status), not where it only adds failure modes.
- **Write path honesty:** `save()` persists items one row at a time. N is a proposal's
  line count on an admin-plane write — small, cold, and not worth a bulk-insert path's
  complexity. Documented as a known non-optimization.

---

## 7. Security Measures

### Two auth planes, granular ACL

**Sales plane** (admin token / OAuth integration) — one ACL resource per operation
(`SalesProposalApi/etc/acl.xml`): `Vendor_SalesProposal::create`, `::manage_items`,
`::revoke`, `::view_all`, nested under a common umbrella. A "read-only" integration
role is genuinely read-only; the API test suite (`Test/Api/AclGranularityTest.php`)
proves each role boundary.

**Customer plane** — routes under `/V1/sales-proposals/mine` use the `self` resource
with `force="true"` parameter substitution: the customer id always comes from the
token, never from the request. Ownership is then validated again in the service layer
(`Model/OwnershipValidator`), which answers a foreign proposal with a
byte-identical-to-not-found 404 rather than a 403 — deliberately avoiding an
existence oracle that would let a customer enumerate other customers' proposal ids.
Cross-customer access, hostile `searchCriteria` naming another `customer_id`, and
foreign-vs-nonexistent indistinguishability are all covered by API tests.

### Endpoints

```
Sales plane (granular ACL):
  POST   /V1/sales-proposals                       create draft
  POST   /V1/sales-proposals/:id/items             add items (draft only)
  DELETE /V1/sales-proposals/:id/items/:itemId     remove item (draft only)
  POST   /V1/sales-proposals/:id/open              finalize → open
  GET    /V1/sales-proposals/:id                   get
  GET    /V1/sales-proposals?searchCriteria=...    getList
  GET    /V1/customers/:customerId/sales-proposals customer's proposals
  DELETE /V1/sales-proposals/:id                   revoke

Customer plane (self + ownership validation):
  GET    /V1/sales-proposals/mine                  my proposals
  GET    /V1/sales-proposals/mine/:id              my proposal detail
  POST   /V1/sales-proposals/mine/:id/enable       accept → materialize → active cart
  POST   /V1/sales-proposals/mine/:id/disable      park the proposal cart, resume shopping
```

### Validation and error contract

Input is validated at the service layer (not only at the API edge): SKU existence and
product-type eligibility (batched), `qty > 0`, `price ≥ 0`, expiry in the future,
customer existence, terms acceptance on enable. Every failure carries a
machine-readable `error_code`; the domain owns the codes, the webapi edge
(`Plugin/Webapi/RenderProposalErrors`) maps them to HTTP statuses — 400 for requests
the domain cannot fulfill (validation, materialization refusals), 404 for
not-found/foreign, 409 for state conflicts (not a draft, invalid transition, locked
cart), 429 for throttling. The 400/409 split is a client contract: 400 means "don't
retry unchanged", 409 means "re-read and retry". A reflection test fails the build if
a domain exception is added without a mapping.

### Rate limiting

Rather than a bespoke counter, the module **registers into Magento core's backpressure
framework**: `Model/Backpressure/WebapiRequestTypeExtractor` tags the module's routes
with request types, `ProposalLimitConfigManager` supplies per-tier limits (customer /
admin / IP-guest), and core's `SlidingWindowEnforcer` (Redis-backed) does the counting
and throws the 429. A small plugin (`Plugin/Webapi/AddRetryAfterHeader`) adds the
`Retry-After` header and writes the throttle event to the audit log. Defaults: 100
requests/hour per tier, fully configurable in the admin (`etc/adminhtml/system.xml`),
including a kill switch. Using the framework's enforcer means proven sliding-window
math, shared Redis infrastructure, and zero custom enforcement code to maintain.

### Frontend and transport security

The Hyvä enable action implements `CsrfAwareActionInterface` with core form-key
validation — never bypassed. Every template output goes through `$escaper`
(`escapeHtml`/`escapeHtmlAttr`/`escapeUrl`/`escapeJs`); an audit of all `<?=` usages in
the module's templates found no raw output. All persistence goes through the resource
model / collection layer (bound parameters); there is no string-built SQL.

### Audit trail

Every state-changing action *and every blocked attempt* produces one structured JSON
line — `who` (resolved actor, never caller-supplied), `what` (operation + proposal/
quote ids), `when`, `ip`, `result` (`ok` / `blocked` / `throttled`) — to a dedicated
`var/log/sales_proposal_audit.log`, wired as a separate Monolog channel from the
operational log. "Why can't this customer modify their cart?" is answerable from one
grep.

---

## 8. Trade-Offs and Limitations

**1. Address and shipping-method changes are *not* blocked — a deliberate,
documented omission.** The requirements list "change addresses" and "change shipping
method" among operations to prevent. Three observations drove the decision to omit
this.

*First, parity with the incumbent.* The current implementation does not block them
either: its seven plugins intercept add-to-cart, cart-page and minicart changes,
cart merge, cart assignment, and the order email — none of them touches
`ShippingInformationManagement` or `BillingAddressManagement`. So no functionality
is lost relative to what ships today.

*Second, the requirement is one-sided and underspecified.* The specification says
these values must not be *changed*, but nothing in it ever *sets* them: the described
legacy module has no address/shipping assignment, and the required API surface
(create, get, list, enable, add items, delete) carries no address or shipping-method
field anywhere. Blocking changes to values that nothing in the specification
establishes raises questions the document does not answer: is the shipping method
hardcoded, chosen by the sales representative, or passed via an API that has no
parameter for it? Who determines its cost? Which address applies when the customer
has none on file — and through what channel would it arrive, given the create payload
has no address input? A "prevent change" rule without a corresponding "how it is set"
rule is not implementable as stated; guessing the missing half would mean inventing
business rules the specification never asked for.

*Third, the literal reading conflicts with another MUST requirement in the same
list.* "Complete checkout with immutable quote" requires checkout to write shipping
information to the quote at least once. Blocking those writes makes every accepted
proposal un-checkout-able, and a customer whose address situation changed could
never buy.
The line drawn instead: **immutability protects the offer** — items, quantities,
negotiated prices, fees, coupons — **not the transaction logistics** — where it ships
and how it's paid. Negotiated prices are stored via `setCustomPrice()`, so no address
or shipping change can alter them; an integration test
(`Test/Integration/Plugin/LockedCheckoutCompletionTest.php`) drives a full checkout on
a locked quote and asserts every negotiated price survives to the order. If the
business genuinely requires fixed addresses (e.g. contract-bound delivery sites), the
guard's seam list makes it a two-line plugin on
`ShippingInformationManagementInterface` — the architecture supports it; the default
deliberately doesn't enable it.

**2. Coupons are blocked on locked carts.** The negotiated price *is* the discount;
stacking cart rules on top would corrupt the agreed total. Sales-side flexibility
belongs in the proposal's fees/prices, not in checkout-time promotions.

**3. `getList()` returns headers only.** Callers needing items must `get()` per
proposal. This is the right trade for list performance, but an API consumer exporting
full proposals in bulk pays one call per proposal today; a dedicated bulk-export
endpoint is the future answer if that need materializes.

**4. Simple products only.** The item validator accepts simple SKUs; configurable/
bundle composition is out of scope. A proposal line is "this SKU at this price," which
covers the B2B negotiated-offer use case; complex-product support would extend the
materializer, not the data model.

**5. Proposals are single-store, single-currency.** `store_id` and `currency_code`
are fixed at creation; the materializer verifies currency at activation and refuses on
drift rather than converting. Multi-store proposals were considered and rejected —
negotiated prices are quoted in one currency, and silent FX conversion of a negotiated
price is a correctness bug, not a feature.

**6. The 429 API test suite requires a Redis-provisioned environment.** Because rate
limiting rides core backpressure (Redis-backed), `Test/Api/RateLimitTest.php` needs a
Redis backpressure logger and web-server-writable audit log; it is written and
structured (limit boundary, per-identity and per-operation isolation, config reload,
kill switch) but must run in the integration environment that provides Redis, unlike
the rest of the suite.

**7. No application-level cache for proposal data** — a considered rejection, not an
omission (§6).

**8. Fees in JSON forgo relational querying.** "Find all proposals with fee X" would
require a schema change (generated column + index) — accepted because no such access
pattern exists, and the aggregate boundary predicts it won't.

**9. Cart focus is a stored mirror of `quote.is_active` — a deliberate redundancy.**
The `enabled ⇄ accepted` pair records which cart is the customer's current one, and
the module mirrors it into core's own flag by a transactional switch
(`Model/Materializer/CartSwitcher.php`). That is two records of one fact, and the
consistency between them is held by discipline (single writer, one transaction per
switch, stored-status validation) rather than by construction. Three alternatives
were analyzed against core sources and rejected:

- *Session-stored active id* — the lock becomes underivable for token-based REST
  calls and other devices, and activation dies with the session; unacceptable for
  B2B buyers who return days later.
- *Deriving focus from `quote.is_active`* (store only acceptance, compute the rest)
  — core itself makes the flag unreliable as a source of truth:
  `Checkout\Session::restoreQuote()` reactivates quotes after failed payments with
  no domain hook, `sales_clean_quotes` deletes quotes with no `is_active` filter,
  the active-quote lookup is website-scoped, and login-merge can shift active-quote
  identity with no dedicated event.
- *Read-interception* (never write `is_active`; intercept every "give me the
  customer's cart" path) — requires at least four `around` seams across
  `CartRepositoryInterface` and `Checkout\Session` (one inside a core method that
  physically deletes quote rows on login-merge), and every core, admin, reporting,
  or third-party consumer that reads `is_active` directly still disagrees. It
  trades one tested, transaction-scoped write seam for an open-ended set of
  per-request read seams.

The mirror, with its compensations (rebuild self-heal for cron-deleted parked
carts, bounded resume heuristic, byte-identical totals assertion on re-enable), is
the design that keeps the entire Magento ecosystem in agreement by speaking the
flag core itself checks everywhere. The full analysis is preserved as a decision
record in the development artifacts.

**10. A cancelled proposal order does not reopen the proposal.** `ordered` is
terminal. When payment fails and core restores the quote for a retry, the cart
stays locked (§4) and a successful retry re-links `order_id` (audited, re-announced
via `salesproposal_ordered`); but an order that is cancelled outright leaves the
proposal `ordered` — negotiating the offer again requires a new proposal. This is a
scoping decision: re-opening would need its own transition semantics, expiry
interaction, and audit story, none of which the requirements define.

**Future improvement areas:** GraphQL coverage for headless storefronts; a webhook
dispatcher consuming the existing domain events; an admin grid UI for proposal
composition (the API is the current sales-side surface); bulk export endpoint;
complex-product materialization.