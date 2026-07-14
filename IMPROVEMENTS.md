# IMPROVEMENTS.md — Why This Solution Is Superior

A weakness-by-weakness comparison against the current `Logiscenter/ImmutableQuote`
implementation, with the evidence for each claim in the codebase. The architectural
reasoning behind these choices is in [ARCHITECTURE.md](ARCHITECTURE.md); this
document is the scorecard.

## The core argument

The current implementation and its ten listed weaknesses share a single root cause:
**the system never models the thing it manages.** An "immutable quote" is treated as
a cart with a flag, so every property of the actual business object — the negotiated
offer — has to be bolted onto the cart from outside: a micro-table per feature
(weakness #12), a plugin per prevention point (#4), a resolver recomputing state that
is stored nowhere (#6), and no lifecycle to hang events (#2) or an audit trail (#5)
on. Patching those weaknesses one by one inside the same model would fix ten symptoms
and keep the disease.

This solution instead models the offer as its own aggregate — the **Sales Proposal**
— and the weaknesses stop needing individual fixes because the structure no longer
produces them: metadata becomes columns instead of tables, state becomes a stored
field with one writer instead of a derived calculation, prevention becomes one
decision point instead of seven copies, and the lifecycle gives events, audit, and
API design their natural shape. That is the sense in which this architecture is
*superior* rather than merely *patched*: each improvement below is a structural
consequence, not a point fix — and the cost of the next feature drops from "a module,
a table, a repository, a plugin, a JOIN" to "a column and, if needed, one 3-line
plugin."

It is also a functional **superset**, not just parity: the legacy flag can only say
"locked." The proposal adds a sales-side composition workflow (draft → open), terms
acceptance recorded as a permanent legal fact, expiration, park/resume
(`enabled ⇄ accepted` — the customer can set the offer aside and shop normally, then
return to it), and a customer self-service API plane — none of which exist today.

### Measurable improvements

| Metric | Current implementation | This solution | Evidence |
|---|---|---|---|
| Auxiliary tables for quote metadata | 8–10 (one per feature module) | **2** | `etc/db_schema.xml` |
| Queries to load full quote metadata | 8–10 JOINs, 20–40 SELECTs | **1–2** (0 within a request) | pinned by profiler + `EXPLAIN` assertions in `ProposalRepositoryTest` |
| Prevention logic | 7 plugins, 7 copies of `isImmutable()` | **1 guard**, thin delegating seams | `Model/CartLockGuard.php`, `Plugin/*` |
| Repository contract | 2 of 5 methods (`get`, `save`) | **full contract** + `getByQuoteId`/`getByOrderId` | `Model/ProposalRepository.php` |
| REST endpoints | 2 | **12**, across 2 auth planes | `SalesProposalApi/etc/webapi.xml` |
| ACL granularity | generic | **4 per-operation resources** | `etc/acl.xml`, proven by `AclGranularityTest` |
| Domain events | 0 | **8**, typed payloads | `Model/Event/*Payload.php` |
| Audit trail | none | structured JSON: who/what/when/IP/result, incl. blocked + throttled | `var/log/sales_proposal_audit.log` |
| Rate limiting | none | core backpressure, 429 + `Retry-After`, configurable | `Model/Backpressure/*` |
| Machine-readable error contract | none (translated strings only) | **20+ stable `error_code`s** with 400/409 semantics | `Model/ErrorCode.php` |
| Lifecycle | boolean flag | **7-state machine**, single writer, 49-pair tested matrix | `Model/Proposal/StateMachine.php` |
| Tests | not part of the described module | **53 unit + 21 integration + 9 API** test classes | `Test/` in each module |

The rest of this document walks the test's weakness list and shows how each is
resolved. The numbers follow the technical test's weakness numbering.

---

## #12 (Critical) — Micro-table proliferation → one aggregate

**Before:** every quote-metadata feature (immutability, expiration, T&C acceptance,
customer PO reference, custom fees, item sorting, …) is its own module with its own
auxiliary table FK'd to `quote` — 8–10 tables, 8–10 JOINs, 20–40 extra SELECTs per
quote operation, and the cost grows linearly with every new feature.

**After:** the root cause is fixed rather than the symptom. Those features are not
properties of a *cart*; they are properties of an *offer* the legacy system never
modeled. This solution models it — the `sales_proposal` aggregate — and the
micro-tables collapse into columns of one row:

| Legacy module | Legacy cost | Here |
|---|---|---|
| ImmutableQuote | 1 table + JOIN | `status` column + guard |
| ExpiredQuote | 1 table + JOIN | `expires_at` column |
| TermsAndConditions | 1 table + JOIN | `terms_accepted_at` column |
| CustomerReference | 1 table + JOIN | `customer_reference` column |
| CustomFee | 2 tables + JOINs | `custom_fees` JSON column (typed `Fee` VOs in PHP) |
| QuoteItemSorting | 1 table + JOIN | `sort_order` on `sales_proposal_item` |

**Measured, not asserted:** 2 tables total; loading one proposal costs 2 queries
uncached and 0 within a request; listing a customer's proposals costs exactly 1
indexed query with zero JOIN fan-out. These counts are pinned by integration tests
using the DB profiler, and index usage is verified with `EXPLAIN`
(`app/code/Vendor/SalesProposal/Test/Integration/Model/ProposalRepositoryTest.php`).
Feature #9 costs a column, not a module. And because the proposal has no FK into
core tables, the cart hot path pays nothing at all until a proposal is actually
materialized — then exactly one indexed lookup, cached per request.

## #1 — Incomplete repository → full contract, framework-standard

**Before:** `get()` and `save()` only; listing customers' immutable quotes meant raw SQL.

**After:** `ProposalRepositoryInterface` implements `get`, `getList(SearchCriteria)`,
`save`, `delete`, `deleteById`, plus purpose-built `getByQuoteId` / `getByOrderId`
for the guard and order-closure paths. `getList()` routes through Magento's
`CollectionProcessorInterface`, so filters, sorting, and pagination are the standard
framework implementation, exposed directly at `GET /V1/sales-proposals?searchCriteria=…`.
`delete()` enforces a real business rule (refuses once materialized or ordered — an
accepted offer is audit material). Every method is covered by integration tests
against a real database, including filter/sort/pagination assertions.

## #2 — Zero events → 8 domain events from one choke point

**Before:** no extensibility hooks; ERP/CRM integration meant modifying module code.

**After:** `salesproposal_created`, `_opened`, `_enabled`, `_disabled`, `_ordered`,
`_revoked`, `_expired`, `_modification_blocked` — each carrying a `final` **typed
payload object** (`Model/Event/*Payload.php`), not a raw array. All lifecycle events
dispatch from the state machine's single choke point, strictly *after* the
persistence write returns, so observers never see a state the database doesn't have.
The proof the extension seam works: the audit trail itself is implemented as an
ordinary observer on these events and required zero lines of domain code.

## #3 — Broken exception chains → domain hierarchy, always chained

**Before:** `throw new SpecificException(__($e))` — stack trace and context destroyed.

**After:** a domain hierarchy under `ProposalException`
(`ProposalLockedException`, `InvalidTransitionException`,
`ProposalValidationException`, `ProposalStateConflictException`), and every
catch-and-rethrow in all three modules passes the original exception as the
`$cause` parameter. There are zero instances of the `__($e)` pattern in the
codebase — verifiable by grep.

## #4 — 7 duplicated plugins → 1 guard, thin seams

**Before:** 7 plugins, each with its own `isImmutable()` check, duplicated logic,
inconsistent messages; a new prevention point meant a new copy of the logic.

**After:** exactly **one** decision point —
`CartLockGuardInterface::assertMutable(int $quoteId, string $operation)` — that owns
the lookup (request-scope cached), the decision, the operation-specific message, and
the audit dispatch. The interception plugins that remain are 2–3-line delegations on
**service contracts** (`CartItemRepositoryInterface`, `CouponManagementInterface`,
`Quote::merge`, the storefront cart model, the admin order-create cart path), so
REST, GraphQL, storefront, and admin all funnel through the same seam. A grep for
lock logic outside the guard returns nothing. Adding a prevention point is a 3-line
plugin; changing the policy is one file.

## #5 — No audit trail → structured JSON, including blocked attempts

**Before:** zero logging — no answer to "who created this?", "why can't the customer
modify?", or any compliance question.

**After:** a dedicated Monolog channel writing JSON lines to
`var/log/sales_proposal_audit.log`, separate from the operational log. Every record
carries who / what / when / IP / result, where `who` is resolved server-side from
the authenticated context (`Model/Actor/*`) and is **never accepted as a caller
parameter** — the audit trail cannot be spoofed by construction. Blocked
modification attempts and throttle events are recorded too, so the support question
"why can't I modify my cart?" is answerable from one grep. Audit failures degrade
soft (logged operationally) — a full audit disk never refuses a checkout.

## #6 — Recomputed status, no caching → stored state + identity map

**Before:** a `QuoteStatusResolver` recalculated derived state from three sources on
every request, uncacheable by design.

**After:** status is a **stored first-class column** with a single writer — the
state machine — so there is nothing to recompute. The repository adds a
request-scope identity map (by id, by quote id, by order id) with negative-result
caching and `ResetAfterRequestInterface` for long-lived processes, making repeated
guard checks free within a request. Application-level caching was considered and
deliberately rejected (per-customer, low-read-rate data; an invalidation protocol
would cost more than it saves) — a documented decision, not an omission.

## #9 — 2 endpoints → 12 routes across two auth planes

**Before:** create + activate; no list, no read, no delete; external systems could
not integrate.

**After:** the full composition lifecycle on the sales plane (create, add/remove
items, open, get, search with SearchCriteria, per-customer list, revoke) plus a
customer plane (`/mine` list, detail, enable, disable) — see
[API_DOCUMENTATION.md](API_DOCUMENTATION.md). Granular ACL: four resources
(`create`, `manage_items`, `revoke`, `view_all`), so a read-only integration is
genuinely read-only — proven by `Test/Api/AclGranularityTest.php`. The customer
plane forces the customer id from the token (`force="true"`), then validates
ownership again in the service layer, answering foreign proposals with a
byte-identical-to-nonexistent 404 to prevent id enumeration — proven by
`Test/Api/CustomerPlaneTest.php`. Every error carries a machine-readable
`error_code` that is treated as additive-only public contract.

## #10 — No rate limiting → core backpressure, 429 + Retry-After

**Before:** unlimited calls; quote-creation floods and resource exhaustion possible.

**After:** the module registers its routes into **Magento core's backpressure
framework** (`Model/Backpressure/*`) — proven sliding-window enforcement on shared
Redis infrastructure, rather than a bespoke counter to maintain. Per-tier limits
(customer / admin-integration / IP), default 100 req/hour, fully configurable in
admin with a kill switch; refusals return 429 with a `Retry-After` header and are
audited. Choosing the framework enforcer over a hand-rolled limiter means zero
custom enforcement code and battle-tested window math.

## #11 — Generic errors → operation-specific, actionable, plane-aware

**Before:** "This quote cannot be modified." for everything, AJAX and page requests
treated alike.

**After:** the guard's message names the proposal and the next step, and differs per
operation (removing an item, changing a quantity, applying a coupon, merging carts
each get their own phrasing) — e.g. *"…its contents are fixed. You can complete
checkout, or contact your sales representative to change it."* API callers
additionally get the stable `proposal_locked` error code; the storefront enable flow
distinguishes AJAX (JSON with `error_code`) from page requests (message block +
redirect). The Hyvä cart shows a lock banner explaining the state *before* the
customer hits an error, with controls functionally disabled.

---

## What was deliberately kept from the current implementation

The test names seven strengths; all survive here: strict types and full type
coverage throughout; non-invasive design (no core table touched — strengthened
further by removing even the FK into `quote`); plugin-based interception (now on
service contracts instead of controllers); layering and DI discipline;
interface-first public surface (an entire `SalesProposalApi` module of contracts).

## One deliberate deviation, stated openly

The requirements list "change addresses" and "change shipping method" among blocked
operations. This implementation **does not block them**, for three reasons.

First, neither does the current one: its seven plugins cover cart-page, minicart,
add-to-cart, merge, and order-email interception, with nothing on
`ShippingInformationManagement` or `BillingAddressManagement`, so parity with the
incumbent is fully preserved.

Second, the requirement is one-sided: the specification prohibits *changing* these
values but never defines how they are *set*. The described legacy module has no
address/shipping assignment, and the required API surface (create, get, list,
enable, add items, delete) has no address or shipping-method parameter. That leaves
the essential questions unanswered — hardcoded shipping method or API-supplied (the
API has no field for it)? Who prices it? Which address when the customer has none on
file? Implementing "prevent change" without a specified "how it is set" would mean
inventing business rules the specification never stated.

Third, the literal text conflicts with "Complete checkout with immutable quote" in
the same MUST-HAVE list: checkout must write shipping information to complete, so
blocking those writes makes every accepted proposal un-checkout-able.
The line drawn instead: immutability protects the **offer** (items, quantities,
negotiated prices, fees, coupons), not the **transaction logistics**. Negotiated
prices are fixed via custom prices, so no address or shipping choice can alter them
— an integration test drives a full checkout on a locked cart and asserts every
negotiated price survives to the order
(`Test/Integration/Plugin/LockedCheckoutCompletionTest.php`). If the business does
require fixed delivery sites, the guard architecture makes it a 3-line plugin on
`ShippingInformationManagementInterface`. Full reasoning: ARCHITECTURE.md §8.

## Testing depth (the claim behind every claim above)

- **53 unit test classes** — including an exhaustive state-machine suite covering
  all 49 transition pairs (8 legal, 41 illegal, including all 7 self-transitions)
  and a full guard decision table
  (every status × every guarded operation, unknown-actor and audit-failure modes).
- **21 integration test classes** — repository CRUD + SearchCriteria against a real
  database, materialization against the real quote engine (currency drift,
  out-of-stock refusal, rollback on mid-sequence failure), checkout completion on a
  locked cart, real Monolog/file audit wiring.
- **9 API test classes** — the full required matrix: 401 on every anonymous route,
  401 per ACL role and per plane (Magento core maps authorization refusals to 401,
  not 403 — the tests assert what a client actually receives), 400 validation with
  error codes, cross-customer 404 indistinguishability, rate-limit boundary
  behavior.
- Non-functional assertions are tests too: query counts via the DB profiler and
  index usage via `EXPLAIN` live in the integration suite, so the performance table
  in ARCHITECTURE.md regresses loudly rather than silently.