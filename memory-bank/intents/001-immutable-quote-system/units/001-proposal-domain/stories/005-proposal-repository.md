---
id: 005-proposal-repository
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 002-proposal-domain
implemented: true
depends_on:
  - 004-proposal-models-and-resources
---

# Story: 005-proposal-repository

## User Story

**As a** developer
**I want** a full `ProposalRepositoryInterface` implementation with a request-scope identity map and a `getByQuoteId()` linkage lookup
**So that** every unit (management API, materializer, cart-lock guard) shares one persistence contract and repeated in-request lookups cost zero queries

## Acceptance Criteria

- [ ] **Given** the repository, **When** integration tests exercise `get`, `save`, `delete`, and `deleteById`, **Then** each fulfills the contract: `save` persists and returns the entity, `get` of a missing ID throws `NoSuchEntityException`, `delete`/`deleteById` remove the aggregate (items cascade), and delete of a missing ID throws `NoSuchEntityException`
- [ ] **Given** `getList(SearchCriteriaInterface)`, **When** called with filters (`customer_id`, `status`), page size/current page, and sort orders, **Then** results, `total_count`, and ordering are correct (integration-tested per FR-4), using the `CollectionProcessorInterface` pipeline
- [ ] **Given** a proposal already loaded in the current request, **When** `get()` is called again with the same ID, **Then** no additional SQL query is issued (identity map hit — asserted via query-count in an integration test per FR-4)
- [ ] **Given** `getByQuoteId(int $quoteId)`, **When** called for a materialized quote, **Then** the linked proposal is returned via the indexed `materialized_quote_id` column in ≤1 query, `null` is returned when no proposal links to the quote, and a repeat call in the same request issues no query (request-cached, including cached null results)
- [ ] **Given** `save()` or the identity map, **When** an entity is saved or deleted, **Then** the identity map entry (by ID and by quote ID) is updated/invalidated so no stale instance is ever served within the request

## Acceptance Criteria (added — ADR-013, 2026-07-12)

- [ ] **Given** a proposal with an `order_id`, **When** `delete()` or `deleteById()` is called, **Then** it is REFUSED with `CouldNotDeleteException` and the row survives — the order's `base_grand_total` carries the proposal's fee, whose explanation lives only on the proposal
- [ ] **Given** a proposal with a materialized quote and NO order, **When** it is deleted, **Then** the proposal AND its quote are deleted together. This is a SECURITY rule: the guard decides lock state via `getByQuoteId()`, so deleting an `activated` proposal alone would leave the customer's cart *unlocked*, and a qty change then wipes `custom_price` through core's `Quote\Item\Updater` — one call that drops the negotiated prices out of a live cart
- [ ] **Given** a draft/open/revoked/expired proposal with neither quote nor order, **When** it is deleted, **Then** it is deleted normally
- [ ] **Given** `getByOrderId(int $orderId)`, **When** called, **Then** it returns the linked proposal via the indexed `order_id` column in ≤1 query, returns `null` for an ordinary (never-negotiated) order, and caches BOTH answers for the request — most orders in a store were never negotiated, so the negative answer is the one that must be cheap
- [ ] **Given** the schema, **When** inspected, **Then** `order_id` carries the `SALES_PROPOSAL_ORDER_ID` index and there is still **no foreign key into any core table** (ADR-013: `CleanExpiredQuotes` deletes quotes on a schedule; an FK would cascade that cron into our proposals or break it)

## Technical Notes

- Implements `Vendor\SalesProposalApi\Api\ProposalRepositoryInterface` (story 002 preference); `getByQuoteId(): ?ProposalInterface` is part of the contract — shared source of truth for units 003/004/005 (materializer linkage, guard lock lookup)
- Identity map = plain in-memory arrays keyed by entity ID and by quote ID on the repository instance (repositories are shared singletons per request in Magento DI); explicit invalidation on save/delete — this is the documented invalidation strategy required by project cache standards
- Cache negative `getByQuoteId()` results too (guard calls it on every cart operation; NFR: guard lock check ≤1 query per request, 0 on repeat)
- `getList` via injected `CollectionProcessorInterface` + `SearchResultsInterfaceFactory`; declare a `ProposalSearchResultsInterface` in the Api module
- Aggregate hydration: load proposal row + one items-collection query (≤2 queries total per NFR); items exposed on the proposal data interface
- Persistence failures wrapped in `CouldNotSaveException` / `CouldNotDeleteException` with the original exception chained as `$cause` — never swallowed, never `__($e)`
- Unit tests for identity-map behavior and exception paths; integration tests for CRUD + SearchCriteria matrix, same commit

## Dependencies

### Requires
- 004-proposal-models-and-resources

### Enables
- 006-lifecycle-state-machine (persists transitions through the repository)
- 009-expiration-cron (loads/saves expiring proposals through the contract)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `get()` after `deleteById()` in the same request | `NoSuchEntityException` — identity map entry was invalidated, not served stale |
| `getList` with a filter on an unknown field | Handled by collection processor semantics; no SQL error leaks to the caller |
| `getByQuoteId()` for a quote that was never materialized | Returns `null` (not an exception); result cached so repeat checks are free |
| Concurrent request saves the same proposal (map is per-request) | Identity map is request-scoped by design — cross-request staleness is resolved by fresh load per request; no shared-state cache introduced |

## Out of Scope

- Ownership/ACL checks on lookups (service layer of unit 002)
- Any status-changing logic — repository persists what it is given; transitions belong to the StateMachine (story 006)
- Cross-request/application-level caching (deliberate decision: request scope only)
