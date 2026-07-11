---
last_updated: 2026-07-11T22:45:00Z
total_decisions: 6
---

# Decision Index

This index tracks all Architecture Decision Records (ADRs) created during Construction bolts.
Use this to find relevant prior decisions when working on related features.

## How to Use

**For Agents**: Scan the "Read when" fields below to identify decisions relevant to your current task. Before implementing new features, check if existing ADRs constrain or guide your approach. Load the full ADR for matching entries.

**For Humans**: Browse decisions chronologically or search for keywords. Each entry links to the full ADR with complete context, alternatives considered, and consequences.

---

## Decisions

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
