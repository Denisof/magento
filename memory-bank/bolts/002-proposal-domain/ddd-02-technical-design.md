---
stage: design
bolt: 002-proposal-domain
created: 2026-07-11T22:35:00Z
---

## Technical Design: proposal-domain — persistence core (bolt 002)

### Architecture Pattern

Standard Magento persistence stack, aggregate-scoped:

```text
ProposalRepositoryInterface (Api, bolt 001)
        │  preference (ships HERE, per ADR-001)
        ▼
Model\ProposalRepository ──── identity map (request scope)
        │
        ├── Model\Proposal (AbstractModel, implements ProposalInterface)
        │      └── fees: custom_fees JSON ⇄ FeeInterface[] (decoded once — ADR-002)
        │      └── items: ProposalItemInterface[]
        │
        ├── Model\ResourceModel\Proposal        (_init 'sales_proposal', 'entity_id')
        ├── Model\ResourceModel\Proposal\Collection
        ├── Model\ResourceModel\ProposalItem    (_init 'sales_proposal_item', 'item_id')
        └── Model\ResourceModel\ProposalItem\Collection
```

The repository is the **only** way in or out of the aggregate. Items never have their
own repository — they are loaded and saved with their root.

### Data Model — `etc/db_schema.xml`

`sales_proposal`:

| Column | xsi:type | Notes |
|---|---|---|
| `entity_id` | int, identity, unsigned, nullable=false | PK |
| `name` | varchar(255), nullable=false | |
| `customer_id` | int unsigned, nullable=false | plain column — **no FK** |
| `store_id` | smallint unsigned, nullable=false | |
| `status` | varchar(20), nullable=false, default `draft` | |
| `currency_code` | varchar(3), nullable=false | base-currency snapshot |
| `customer_reference` | varchar(255), nullable | |
| `expires_at` | timestamp, nullable | UTC |
| `terms_accepted_at` | timestamp, nullable | UTC |
| `activated_at` | timestamp, nullable | UTC |
| `custom_fees` | **json**, nullable | `xsi:type="json"` — verified first-class in 2.4.7 (`framework/Setup/Declaration/Schema/etc/types/texts/json.xsd`) |
| `grand_total` | decimal(20,4), nullable=false, default 0 | recomputed server-side |
| `materialized_quote_id` | int unsigned, nullable | guard lookup key |
| `order_id` | int unsigned, nullable | |
| `created_by_id` | int unsigned, nullable=false | |
| `created_by_type` | varchar(32), nullable=false | admin / integration / customer |
| `created_at` | timestamp, default CURRENT_TIMESTAMP | |
| `updated_at` | timestamp, default CURRENT_TIMESTAMP, on_update | |

Indexes (names per Magento convention):
- `SALES_PROPOSAL_CUSTOMER_ID_STATUS` — (customer_id, status) → account listing
- `SALES_PROPOSAL_MATERIALIZED_QUOTE_ID` — (materialized_quote_id) → guard lock check
- `SALES_PROPOSAL_STATUS_EXPIRES_AT` — **(status, expires_at)** → expiration cron.
  Equality column first, deliberately: the cron asks `status='open' AND expires_at <= NOW()`.
  Open proposals are a small, roughly constant slice; the set of rows whose expiry has
  passed grows for as long as the store exists. Measured on 50k rows (5% open):
  status-first examines **2,392 rows at 100% filtered**; expires_at-first examines
  **24,612 at 10%**. (Corrected in Stage 5 after the performance review.)

**Timestamp caveat (design decision)**: MySQL permits only one `CURRENT_TIMESTAMP`
DEFAULT/ON UPDATE pair per table in older versions; 5.6+/8.0 allow more, but Magento's
declarative schema emits them per column. `created_at` uses default CURRENT_TIMESTAMP;
`updated_at` uses default CURRENT_TIMESTAMP + on_update. The three domain timestamps
(`expires_at`, `terms_accepted_at`, `activated_at`) are plain nullable timestamps
written explicitly by the domain in UTC — never DB-defaulted. This keeps the domain the
author of its own time semantics (FR-10 stores/compares UTC).

`sales_proposal_item`:

| Column | xsi:type | Notes |
|---|---|---|
| `item_id` | int, identity, unsigned, nullable=false | PK |
| `proposal_id` | int unsigned, nullable=false | FK → sales_proposal.entity_id, **CASCADE** |
| `sku` | varchar(64), nullable=false | plain column — no FK into catalog |
| `qty` | decimal(12,4), nullable=false | |
| `negotiated_price` | decimal(20,4), nullable=false | base currency |
| `sort_order` | int, nullable=false, default 0 | |
| `row_total` | decimal(20,4), nullable=false, default 0 | derived |

Index: `SALES_PROPOSAL_ITEM_PROPOSAL_ID` (also the FK's index).
The **only** FK in the design: `SALES_PROPOSAL_ITEM_PROPOSAL_ID_SALES_PROPOSAL_ENTITY_ID`,
onDelete=CASCADE.

`etc/db_schema_whitelist.json` is generated (`setup:db-declaration:generate-whitelist`)
and committed in the same commit — required or later schema changes silently no-op.

### Layer Design

**`Model\Proposal extends AbstractModel implements ProposalInterface`**
- `_init(ResourceModel\Proposal::class)`
- Typed getters/setters over `getData()/setData()` using `ProposalInterface` constants.
- Fee bridging (ADR-002 — the single decode point):
  - `getFees(): FeeInterface[]` — decodes `custom_fees` JSON via injected
    `Magento\Framework\Serialize\Serializer\Json`, maps to `Fee` value objects through
    an injected `FeeInterfaceFactory`, memoized on the instance.
  - `setFees(array $fees): ProposalInterface` — encodes back to JSON.
  - Raw JSON never leaves this class. A malformed/legacy value yields `[]` rather than
    throwing during hydration (a corrupt row must not make a proposal unreadable — the
    validation layer, not the loader, rejects bad fee input).
- `getItems()/setItems()` — items hydrated by the repository (see below), not lazily by
  the model (keeps the query count explicit and the model free of a resource lookup).

**`Model\Fee implements FeeInterface`** — plain value object (label, amount,
tax_class_id); no AbstractModel, no persistence of its own.

**`Model\ProposalItem extends AbstractModel implements ProposalItemInterface`** —
`_init(ResourceModel\ProposalItem::class)`; typed accessors; `row_total` is written by
the domain, never accepted from a caller (ADR-004).

**Resource models / collections** — conventional `_init(table, pk)` and
`_init(model, resourceModel)`. No custom SQL in this bolt (the project standard allows
direct SQL only inside resource models with a justifying comment; none is needed here).

**`Model\ProposalRepository implements ProposalRepositoryInterface`**

Constructor deps: `ResourceModel\Proposal`, `ProposalFactory`,
`ResourceModel\ProposalItem`, `ProposalItemFactory`,
`ResourceModel\ProposalItem\CollectionFactory`,
`ResourceModel\Proposal\CollectionFactory`, `CollectionProcessorInterface`,
`ProposalSearchResultsInterfaceFactory`.

- `get(int $id)`: identity-map hit → return; else load root, then hydrate items via ONE
  item-collection query filtered by `proposal_id`, sorted by `sort_order` then `item_id`
  (deterministic — the story's sort-collision edge case). Empty model ⇒
  `NoSuchEntityException`. Total: **2 queries**, then 0 on repeat.
- `getByQuoteId(int $quoteId)`: quote-map hit → return (**including a cached `null`**);
  else one indexed lookup on `materialized_quote_id`. Returns `?ProposalInterface`.
- `getList(SearchCriteriaInterface)`: `CollectionProcessorInterface` applies
  filters/sorts/paging; returns `ProposalSearchResultsInterface` with accurate
  `total_count`.
  *Design note*: item hydration inside `getList` is deliberately **not** performed —
  listing pages (FR-5 account list) render root-level fields only, and hydrating items
  per row would be the N+1 the NFR forbids. Documented on the method; callers needing
  items call `get()`.
- `save(ProposalInterface)`: transaction → save root; diff items (delete removed, save
  new/changed); recompute `row_total` per item and `grand_total` (items + fees) so a
  caller can never persist a total it invented (ADR-004); **invalidate both identity
  maps for that entity**, then re-register. Failures → `CouldNotSaveException` with the
  original exception chained as `$cause`.
- `delete`/`deleteById`: `NoSuchEntityException` if absent; items cascade at DB level;
  **both maps invalidated**. Failures → `CouldNotDeleteException`, cause chained.

**Identity map**: two private arrays on the repository instance
(`array<int, ProposalInterface> $byId`, `array<int, ?ProposalInterface> $byQuoteId`).
Magento DI makes the repository a per-request singleton, so instance state *is* request
scope — no separate cache backend, no cross-request staleness, no invalidation strategy
to own (the deliberate no-app-cache decision, APPROACH §9).
Invalidation rule, stated once: **any write path (save, delete, deleteById) purges both
maps for the affected entity before returning.** A stale instance must never be served.

### di.xml (this bolt — ADR-001)

```xml
<preference for="Vendor\SalesProposalApi\Api\ProposalRepositoryInterface"
            type="Vendor\SalesProposal\Model\ProposalRepository"/>
<preference for="...Api\Data\ProposalInterface"              type="...Model\Proposal"/>
<preference for="...Api\Data\ProposalItemInterface"          type="...Model\ProposalItem"/>
<preference for="...Api\Data\FeeInterface"                   type="...Model\Fee"/>
<preference for="...Api\Data\ProposalSearchResultsInterface" type="...Model\ProposalSearchResults"/>
```

Management / materializer / guard preferences remain absent (their bolts ship them).

### Corrections applied during implementation (Stage 4)

Three type-system realities the design missed; all verified against the running stack:

1. **`ProposalSearchResultsInterface` needs its own class**, not
   `Magento\Framework\Api\SearchResults`. Our contract declares native return types
   (`getItems(): array`); the generic class's accessors are untyped, and an untyped
   inherited method cannot implement a typed interface method — `getList()` would
   TypeError. `Model\ProposalSearchResults` is a 2-method subclass of `SearchResults`,
   which is exactly what core does for its own typed search-result contracts.
2. **Models extend `AbstractExtensibleModel`** (itself an `AbstractModel`), because the
   data interfaces extend `ExtensibleDataInterface` — bare `AbstractModel` cannot
   satisfy `get/setExtensionAttributes()`.
3. **`Proposal::setEntityId($entityId)` takes no native param type.**
   `AbstractModel::setEntityId($entityId)` is untyped, and narrowing a parameter in an
   override is a fatal error (di:compile caught it). The param stays untyped (widening
   is legal), the value is cast to `int` inside, and the docblock records why.

Also: `ProposalItemFactory` was dropped from the repository constructor — nothing there
constructs items (they arrive from callers and from the item collection), so injecting
it would be dead code. And `custom_fees` is stored as SQL `NULL` when there are no fees,
not `[]`.

### Deliberately deferred to bolt 003 (not a gap)

**Domain events and the audit trail are NOT in this bolt.** The repository persists what
it is given; it does not decide that a *domain action* occurred. FR-14/FR-15 attach
events and audit records to **state transitions**, and the StateMachine that owns those
transitions ships in bolt 003 (stories 006/007/008) — dispatching from the repository
instead would fire on every incidental `save()` (a name correction, a totals recompute)
and would flood the audit log with non-events while attributing them to no actor.

Concretely, bolt 003 adds: `_eventPrefix`/`_eventObject` on the models, the typed event
payloads, the dispatch inside `StateMachine::transition()`, and the audit observer.
Until then, "no events" is a cut line, in the same way `di.xml` has no management
preference yet (ADR-001).

### Security Design

- Nothing in this bolt is reachable from HTTP — no routes, no ACL change.
- ADR-004 is honored structurally: `save()` recomputes `row_total`/`grand_total`, so
  even if a later layer were careless, invented totals cannot reach the database.
- No FK into core tables; no direct SQL; no `ObjectManager`.

### NFR Implementation

| NFR | Design |
|---|---|
| Proposal read ≤ 2 queries | root + one item collection; repeat reads = 0 (identity map) |
| Guard lock check ≤ 1 query, 0 on repeat | `getByQuoteId()` on the `materialized_quote_id` index, negative results cached |
| Account listing index-backed, no N+1 | `(customer_id, status)` index; `getList` deliberately does not hydrate items |
| Expiration sweep index-backed | `(expires_at, status)` index (consumed by bolt 003) |
| Documented cache invalidation | Identity map is request-scope with an explicit purge-on-write rule |

### Verification (Stage 4/5 exit checks)

1. `setup:upgrade` creates both tables; `db_schema_whitelist.json` committed
2. `EXPLAIN` on the three query patterns shows index use (asserted in integration tests)
3. Integration: CRUD; `getList` filter/sort/paginate matrix; **query-count assertions**
   for the ≤2-query load, the identity-map hit (0 queries), and the cached-null
   `getByQuoteId`
4. Integration: delete cascades items; save-then-get returns fresh (not stale) data
5. Unit: identity-map invalidation, exception wrapping/chaining, fee JSON round-trip
6. `phpcs --standard=PSR12` clean; `setup:di:compile` green
