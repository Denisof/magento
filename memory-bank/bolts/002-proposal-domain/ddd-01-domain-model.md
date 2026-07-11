---
stage: model
bolt: 002-proposal-domain
created: 2026-07-11T22:25:00Z
---

## Static Model: proposal-domain — persistence core (bolt 002)

The bounded context's static model was established in
`bolts/001-proposal-domain/ddd-01-domain-model.md` and is not restated. This artifact
models the **persistence view**: how the aggregate is stored, hydrated, and served,
and which invariants the persistence layer itself is responsible for.

### Prior decisions in force (decision index)

- **ADR-001** — the `ProposalRepositoryInterface` preference ships in THIS bolt,
  together with its implementation. No other preferences are added.
- **ADR-002** — fees are a `custom_fees` JSON column on the aggregate row, decoded
  exactly once, in the model layer, into `FeeInterface` value objects.
- **ADR-004** — `ProposalInterface`'s setters exist for hydration and the domain; they
  are NOT a webapi input surface. Nothing in this bolt may make the aggregate
  bindable to a request body.

### Aggregate persistence shape

**`sales_proposal`** (aggregate root row — one row is one proposal; every legacy
micro-table feature is a column here):

| Column | Type | Domain meaning |
|---|---|---|
| `entity_id` | int PK | identity (`sales_order` precedent, settled in bolt 001) |
| `name` | varchar(255) | human label |
| `customer_id` | int, indexed | owner — plain column, **no FK into `customer_entity`** |
| `store_id` | smallint | scope |
| `status` | varchar(20), indexed w/ customer_id | state machine value; StateMachine is its only writer |
| `currency_code` | varchar(3) | base-currency snapshot (integrity check at materialization) |
| `customer_reference` | varchar(255) null | ← replaces `CustomerReference` module |
| `expires_at` | timestamp null, UTC, indexed w/ status | ← replaces `ExpiredQuote` module |
| `terms_accepted_at` | timestamp null, UTC | ← replaces `TermsAndConditions` module |
| `activated_at` | timestamp null, UTC | stamped on open→activated |
| `custom_fees` | json null | ← replaces `CustomFee` module (ADR-002) |
| `grand_total` | decimal(20,4) | fee-inclusive; recomputed server-side, never client-supplied |
| `materialized_quote_id` | int null, indexed | ← replaces `ImmutableQuote` module; the guard's lock lookup key |
| `order_id` | int null | set on activated→ordered |
| `created_by_id` / `created_by_type` | int / varchar(32) | polymorphic actor (admin / integration / customer) |
| `created_at` / `updated_at` | timestamp | audit basics |

**`sales_proposal_item`** (aggregate member — never loaded or saved independently of
its root):

| Column | Type | Domain meaning |
|---|---|---|
| `item_id` | int PK | identity |
| `proposal_id` | int FK → `sales_proposal.entity_id`, CASCADE | the ONLY foreign key in the design |
| `sku` | varchar(64) | product reference — plain column, no FK into catalog |
| `qty` | decimal(12,4) | > 0 |
| `negotiated_price` | decimal(20,4) | base currency, ≥ 0 — the value the whole system exists to protect |
| `sort_order` | int | ← replaces `QuoteItemSorting` module |
| `row_total` | decimal(20,4) | derived (`qty × negotiated_price`), recomputed, never trusted from input |

**Consolidation, quantified**: six legacy micro-table modules (ImmutableQuote,
ExpiredQuote, TermsAndConditions, CustomerReference, CustomFee, QuoteItemSorting —
8–10 tables with JOIN fan-out) become **2 tables**, and a full proposal read is
**2 queries** (root row + items collection).

### Invariants owned by the persistence layer

1. **Aggregate integrity**: items are only ever loaded/saved/deleted through the root.
   Deleting a proposal cascades to its items (DB-enforced).
2. **No FKs into core tables**: `customer_id`, `store_id`, `materialized_quote_id`,
   `order_id`, `sku` are plain indexed columns. Core Magento data may be pruned or
   replaced without breaking this aggregate — and the module never constrains core.
3. **Index-backed reads**: every query pattern the system performs has an index —
   `(customer_id, status)` for account listing, `(materialized_quote_id)` for the
   guard's per-request lock check, `(expires_at, status)` for the cron sweep.
4. **Derived values are computed, never accepted**: `row_total` and `grand_total` are
   recomputed on write (ADR-004 attack surface).
5. **Fees decode once**: the `custom_fees` JSON is deserialized into `FeeInterface`
   value objects inside the model; no raw JSON escapes the model layer.

### Repository semantics (domain contract, not implementation)

`ProposalRepositoryInterface` (declared in bolt 001) is the **only** persistence entry
point for the aggregate. Its domain-level semantics:

- `get(int $id)` — returns the hydrated aggregate (root + items + fees); a missing ID
  is `NoSuchEntityException`, never null. **Idempotent within a request**.
- `getByQuoteId(int $quoteId)` — the linkage lookup shared by the materializer (unit
  003), the cart lock guard (unit 004), and the fee collector (unit 005). Returns
  `null` for an unlinked quote — *not* an exception, because "this cart is a normal
  cart" is the common, expected answer, not an error.
- `getList(SearchCriteriaInterface)` — filter/sort/paginate, `total_count` accurate.
- `save` / `delete` / `deleteById` — whole-aggregate operations; persistence failures
  are wrapped in `CouldNotSaveException`/`CouldNotDeleteException` **with the original
  exception chained**.

### Identity map (the "no caching" weakness, answered)

A request-scope identity map on the repository — two plain maps, by `entity_id` and by
`materialized_quote_id`, populated on load and **invalidated on save/delete**.

Why it is a domain concern and not an optimization detail: the cart lock guard calls
`getByQuoteId()` on *every* cart mutation attempt, and the fee collector calls it on
every `collectTotals()` — potentially many times per request for the same quote. The
map is what makes the NFR ("guard lock check ≤ 1 query per request, 0 on repeat")
achievable without introducing a cross-request cache that would need an invalidation
strategy we deliberately decided not to own.

**Negative results are cached too** — "this quote has no proposal" is the answer the
guard gets on every ordinary cart in the store; re-querying it each time would tax
every normal checkout in the shop to protect the rare locked one.

Scope is exactly one request. No cross-request cache, by decision (APPROACH §9:
per-customer, low-read-rate data; a cache layer would add invalidation complexity for
no measurable win).

### Ubiquitous Language (additions for this bolt)

- **Hydration**: building the aggregate (root + items + decoded fees) from rows.
- **Identity map**: the per-request "already loaded" registry; the reason a repeat
  lookup costs nothing.
- **Linkage**: the `materialized_quote_id` column tying a proposal to its native quote
  — the single fact the guard, materializer, and fee collector all ask about.

### Story Coverage

- ✅ 003-proposal-db-schema: the two tables, their columns, indexes, FK policy
- ✅ 004-proposal-models-and-resources: models/resource models/collections, fee decode
- ✅ 005-proposal-repository: contract semantics, identity map, exception wrapping
