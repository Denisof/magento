---
last_updated: 2026-07-13T16:15:00Z
total_decisions: 15
---

# Decision Index

This index tracks all Architecture Decision Records (ADRs) created during Construction bolts.
Use this to find relevant prior decisions when working on related features.

## How to Use

**For Agents**: Scan the "Read when" fields below to identify decisions relevant to your current task. Before implementing new features, check if existing ADRs constrain or guide your approach. Load the full ADR for matching entries.

**For Humans**: Browse decisions chronologically or search for keywords. Each entry links to the full ADR with complete context, alternatives considered, and consequences.

---

## Decisions

### ADR-015: The lock is derived, the guard is stateless, and enforcement sits at the funnels
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 010-cart-lock-guard (cart-lock-guard)
- **Path**: `bolts/010-cart-lock-guard/adr-015-the-lock-is-derived-and-enforced-at-the-funnels.md`
- **Summary**: A quote is locked iff its proposal's status ∈ {`enabled`, `accepted`} (amended 2026-07-13, bolt 018 — was: `activated`, before the revision-2 lifecycle split; an accepted proposal's kept inactive cart stays locked). Derived from the aggregate, never stored, so no flag can be forgotten. The guard is STATELESS (`assertMutable(int $quoteId, string $operation)`; the repository's identity map is the only cache) and plugs the narrowest funnel of each plane, never `CartRepository::save`, which cannot tell an offer change from a checkout step. Adds the seam FR-7 forgot: the storefront cart page (`Checkout\Model\Cart` + `UpdateItemQty` controller) bypasses `CartItemRepositoryInterface` entirely, and an unguarded storefront qty change makes core's `Quote\Item\Updater` wipe `custom_price`. Blocked attempts are recorded via a non-throwing audit-only actor path (guests recorded, never refused-to-record).
- **Read when**: Adding any new cart mutation path (which funnel does it flow through?); tempted to cache lock state or store a lock flag; adding a plugin on the quote persistence layer; wiring bolt 011's login-merge/admin seams; handling GraphQL or Multishipping later; wondering why the guard takes an id and not a quote.

### ADR-014: Rate limiting rides core Backpressure — we register, we do not enforce
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 012-api-rate-limiting (api-rate-limiting)
- **Path**: `bolts/012-api-rate-limiting/adr-014-rate-limiting-rides-core-backpressure.md`
- **Summary**: Core already enforces sliding-window limits pre-dispatch on both REST auth planes with per-identity Redis keys and built-in fail-open (`RequestValidator::checkBackpressure()` → 429). The module registers an extractor + thresholds and adds only what core lacks: the `Retry-After` header and throttle auditing — which MUST live in the response plugin because the 429 fires before any service runs, so no domain event can ever announce it. `limit <= 0` normalizes to unlimited (core's literal 0 means "reject request #1"). Default enabled with a Redis-aware extractor that returns null on Redis-less stacks (no per-request log spam, no accidental enforcement gap in production). Throttle audit is sampled per (identity, bucket, window slot) so the audit log cannot become the DoS amplifier.
- **Read when**: Adding a new webapi route (it needs a bucket); changing rate-limit config semantics; tempted to build a counter/limiter of our own; wondering why 429s carry no module error_code or why a dev stack shows no limiting; auditing high-volume rejection paths anywhere (sample, don't amplify).

### ADR-013: Linkage integrity — no FKs into core, an ordered proposal cannot be deleted, and a deleted proposal takes its cart with it
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 006-pricing-extensions (pricing-extensions)
- **Path**: `bolts/006-pricing-extensions/adr-013-linkage-integrity.md`
- **Summary**: `Magento\Sales\Cron\CleanExpiredQuotes` deletes quotes on a schedule, so an FK from `sales_proposal` into `quote` would either let that cron delete negotiated offers (CASCADE) or break quote cleanup store-wide (RESTRICT) — which is why exactly one module in the codebase FKs into `quote`, and it is `Magento_Quote` itself. Links stay plain indexed columns, enforced at the repository. **Delete rule**: a proposal with an order is refused (the order's total carries a fee only the proposal explains); a proposal without one is deleted **together with its materialized quote** — because deleting it alone would leave the cart UNLOCKED, and a qty change then wipes `custom_price`. The order names its proposal through **extension attributes**, not a core column, batch-loaded so the order grid does not N+1.
- **Read when**: Adding a foreign key anywhere near a core table (don't); implementing `delete()`/`deleteById()`; implementing re-enable (the cart may be GONE — re-materialize, don't assume it is there); wondering how an order finds its proposal; asked to purge/anonymise proposals (an ordered one cannot be deleted); tempted to add `salesproposal_id` to `sales_order`.

### ADR-012: Immutability is about the offer, not the transaction — and the verification pins the negotiated money
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 006-pricing-extensions (pricing-extensions)
- **Path**: `bolts/006-pricing-extensions/adr-012-immutability-is-about-the-offer-not-the-transaction.md`
- **Summary**: Two approved requirements would each have been fatal. FR-6 compared `quote.base_grand_total` (which carries tax and shipping) against the proposal total (which cannot, because tax needs an address that does not exist when an offer is written) — in any real store **every activation would have aborted**. And FR-7 blocked the two seams that ARE the checkout, so a customer could accept an offer and never pay for it. The verification now pins `base_subtotal + fees`; the guard blocks what changes the OFFER and allows what completes the PURCHASE. No schema change: the fee reaches the order through the quote's grand total, and its line is rendered from the proposal via the order_id linkage we already own.
- **Amended 2026-07-12 (bolt 006 integration tests)**: the ADR's original FR-8 scope claim — *"a rule offering free shipping still applies to a materialized quote"* — is **FALSE and has been reversed**. `no_discount` is not "no item discount"; it is core's single flag for **no cart-rule benefit at all**, and free shipping is one of them (`OfflineShipping\Model\Quote\Address\FreeShipping::isFreeShipping()` skips every `no_discount` item before `processFreeShipping()` is reached). **The decision: keep core's semantics** — a materialized proposal is the complete commercial agreement, and no automatic rule adds to it. **The cost, stated**: a customer holding a negotiated quote does NOT receive a site-wide free-shipping promotion an ordinary customer would receive. Caught by an integration test written straight from this document's own verification list.
- **Read when**: Writing the materializer's post-flight verification (bolt 007); choosing the cart lock guard's seams (bolts 010/011); tempted to "harden" the guard by blocking addresses, or to verify the whole grand total because it sounds stricter; wondering why the customer's final bill exceeds the proposal total; wondering why a negotiated cart does not get the free-shipping promotion; adding a column to a core table for the fee (you do not need one); deleting a proposal that has an order (you may not).

### ADR-011: Domain exceptions carry an error code; HTTP status is decided at the edge
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 004-proposal-management-api (proposal-management-api)
- **Path**: `bolts/004-proposal-management-api/adr-011-error-codes-in-the-domain-http-status-at-the-edge.md`
- **Summary**: The same services are called by REST, the Hyvä controller and the CLI, and only one has HTTP — so domain exceptions carry a stable `error_code` and a single webapi-area plugin maps them to 400/409/404. The 400-vs-409 split is a real contract: 400 means "your payload is wrong, do not retry"; 409 means "the payload was fine, the world moved".
- **Read when**: Adding a domain exception (it needs a mapping, or it silently becomes a 400); choosing an HTTP status for an error; adding or renaming an `error_code` (they are public API, additive-only); handling errors in the storefront controller (it wants the raw domain exception, not a webapi type).

### ADR-010: The actor is not a parameter — services resolve identity, they do not accept it
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 004-proposal-management-api (proposal-management-api)
- **Path**: `bolts/004-proposal-management-api/adr-010-the-actor-is-not-a-parameter.md`
- **Summary**: `TransitionContext::admin()` performs no authentication and cannot — so the service methods take no actor argument at all. Identity is resolved inside, from `UserContextInterface`, and an unresolvable identity is refused rather than logged as "unknown". An actor that cannot be passed cannot be forged.
- **Read when**: Adding a method to `ProposalManagement` or any service that transitions a proposal; tempted to add `$actor` "for testability" or for a CLI caller (use a named system entry point instead — the moment `?TransitionContext $actor = null` appears on `open()`, this ADR is void); building the guard's blocked-attempt actor (unit 004); writing tests that need an identity (mock `UserContextInterface`).

### ADR-009: Expiry is decided by a predicate and persisted by a cron — two mechanisms, one fact
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 003-proposal-domain (proposal-domain)
- **Path**: `bolts/003-proposal-domain/adr-009-expiry-decided-by-predicate-persisted-by-cron.md`
- **Summary**: The stored `expired` status is for *querying* (index-backed listings and sweeps); `ExpiryChecker` is for *deciding* (between expiry and the next cron tick, the row still says `open`, and a withdrawn price must not be purchasable in that window). The cron persists expiry through the StateMachine — never a direct UPDATE.
- **Read when**: Checking whether a proposal is expired anywhere (use `ExpiryChecker`, never `status === 'expired'`); implementing the enable pre-check or the guard; touching the cron sweep; wondering why expiry appears to be handled twice.

### ADR-008: Self-transitions are illegal; idempotency belongs to the service layer
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 003-proposal-domain (proposal-domain)
- **Path**: `bolts/003-proposal-domain/adr-008-no-self-transitions.md`
- **Summary**: `transition($p, $p->getStatus())` throws. A no-op self-transition would fire a real event and write a real audit line for a state change that never happened. FR-6's idempotent re-enable is handled by the materializer ("already activated ⇒ switch the cart back"), not by the machine pretending.
- **Read when**: You hit `InvalidTransitionException: activated → activated` (fix the caller, not the matrix); implementing re-enable idempotency; handling the expiration cron's race-loser; adding any status to the transition matrix.

### ADR-007: Events dispatch after commit; the audit trail fails soft
- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 003-proposal-domain (proposal-domain)
- **Path**: `bolts/003-proposal-domain/adr-007-dispatch-after-commit-audit-fails-soft.md`
- **Summary**: The event fires only after the repository commits, so observers never see a status that doesn't exist and a failed save announces nothing — accepting a small dual-write gap instead of building a transactional outbox. An unwritable audit log reports to the operational logger and is swallowed: a transition is not rolled back because a log line failed (the opposite would be right for a financial ledger).
- **Read when**: Adding an observer (they are for *reacting*; anything that must not be lost belongs inside the transaction); changing dispatch order in the state machine; asked whether the audit trail is guaranteed (it is best-effort); considering an outbox.
- **Amended 2026-07-12 (bolt 007 design gate)**: when a caller wraps the state machine in an OUTER transaction (the materializer's deactivate → build → link → verify → transition), the `salesproposal_activated` dispatch happens one statement before the outer `commit()` — a bounded deviation from strict dispatch-after-commit, accepted because atomicity of the materialization is the stronger constraint and the exposure window is the same final-commit gap this ADR already tolerates.

### ADR-006: `getList()` returns root-level fields only — listings never hydrate items
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 002-proposal-domain (proposal-domain)
- **Path**: `bolts/002-proposal-domain/adr-006-getlist-does-not-hydrate-items.md`
- **Summary**: Listing screens render name/status/expiry/total and never line items, so hydrating items per row would be a textbook N+1. List-sourced proposals have an empty `getItems()`; fetch a single proposal for its items. If items in a list are ever genuinely needed, batch-hydrate with one `WHERE proposal_id IN (...)` query — never a loop.
- **Read when**: Implementing or consuming `getList()` / `GET /V1/sales-proposals` / `GET /mine`; building the account-list UI; about to loop `get()` over a result page; writing API docs for list responses.

### ADR-005: Request-scope identity map is the whole caching strategy; no application-level cache
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 002-proposal-domain (proposal-domain)
- **Path**: `bolts/002-proposal-domain/adr-005-request-scope-identity-map-no-app-cache.md`
- **Summary**: The guard and fee collector call `getByQuoteId()` many times per request, so the repository keeps a per-request identity map (by id and by quote id, negatives cached, purged on every write). A cross-request cache is deliberately rejected: per-customer low-rate data, and five invalidation paths whose failure mode is showing a stale negotiated price.
- **Read when**: Tempted to add a Redis/app-level cache for proposal data; changing any repository write path (the purge rule must hold); reasoning about the guard's or fee collector's query cost; answering "why is there no cache here?".

### ADR-004: Separate webapi input DTOs — never bind `ProposalInterface` as a REST request body
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 001-proposal-domain (proposal-domain)
- **Path**: `bolts/001-proposal-domain/adr-004-webapi-input-dto-separation.md`
- **Summary**: Magento's `ServiceInputProcessor` maps a REST body onto every setter of the parameter type, so binding the aggregate contract would let a client POST its own `status`, `grand_total`, or `created_by_*`. REST routes bind dedicated request interfaces exposing only client-settable fields; everything else is derived server-side, and customer-plane reads assert ownership rather than trusting the `self` resource.
- **Read when**: Declaring ANY webapi.xml route or service method that takes a request body; adding a field to `ProposalInterface` (ask: is it now client-settable?); implementing create/addItems/enable or the `/mine` endpoints; writing API tests (a hostile-body test is required); reviewing anything that touches ownership or `self` resources.

### ADR-003: `MaterializerInterface` contract in the Api module to break API↔materialization circularity
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 001-proposal-domain (proposal-domain)
- **Path**: `bolts/001-proposal-domain/adr-003-materializer-contract-in-api-module.md`
- **Summary**: The customer enable route (unit 002) delegates to the materializer built later in unit 003. The contract is declared in `Vendor_SalesProposalApi`; unit 002 mocks it, and only bolt 009 gates on the concrete implementation.
- **Read when**: Implementing the enable endpoint or frontend enable controller; implementing `ProposalMaterializer` (bolt 007 — the interface shape is fixed here); changing any `MaterializerInterface` signature; wiring cross-unit service contracts.

### ADR-002: Custom fees stored as a `custom_fees` JSON column on the aggregate row
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 001-proposal-domain (proposal-domain)
- **Path**: `bolts/001-proposal-domain/adr-002-custom-fees-json-column.md`
- **Summary**: Fees are a value-object collection with no independent access path. They live as a JSON array column on `sales_proposal`, accessed only through the typed `Fee` value object — no child table, no JOIN.
- **Read when**: Writing db_schema.xml or models for the proposal aggregate; implementing the fee totals collector (unit 005); tempted to add a new table for proposal metadata (the answer is a column); any raw json_decode of fee data outside the model layer.

### ADR-001: DI preferences ship with their implementations, not as upfront stubs
- **Status**: accepted
- **Date**: 2026-07-11
- **Bolt**: 001-proposal-domain (proposal-domain)
- **Path**: `bolts/001-proposal-domain/adr-001-preferences-ship-with-implementations.md`
- **Summary**: Api interfaces are declared in bolt 001 but each di.xml preference lands in the bolt that ships its concrete class, keeping `setup:di:compile` green at every cut line with no stub code.
- **Read when**: Adding a di.xml preference or injecting an Api interface for the first time; wondering why an Api interface has no preference yet; sequencing bolts that introduce new service implementations (repository → bolt 002, management → 004, materializer → 007, guard → 010).
