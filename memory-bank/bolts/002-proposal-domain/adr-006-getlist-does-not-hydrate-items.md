---
bolt: 002-proposal-domain
created: 2026-07-11T22:45:00Z
status: accepted
superseded_by: null
---

# ADR-006: `getList()` returns root-level fields only — listings never hydrate items

## Context

`ProposalRepositoryInterface::getList(SearchCriteria)` backs two visible surfaces:
the sales-plane `GET /V1/sales-proposals?searchCriteria=` and the customer account list
(`GET /mine`, and the Hyvä "My Proposals" page). Both render a *table* of proposals:
name, status badge, expiry, grand total. Neither renders line items.

The obvious implementation — for each proposal in the result page, load its items — is
an N+1: a 50-row page becomes 51 queries. The performance NFR explicitly forbids N+1
("use collections and batch lookups"), and the aggregate design exists precisely to
kill JOIN fan-out.

But `ProposalInterface::getItems()` exists on every proposal object, so a caller that
receives a list *can* call it and reasonably expect items to be there.

## Decision

`getList()` returns proposals hydrated with **root-level fields and fees only**.
`getItems()` on a list-sourced proposal returns an empty array. The behavior is
documented on the interface method and in API_DOCUMENTATION.md: **list responses do not
include items; fetch a single proposal (`get()` / `GET /V1/sales-proposals/:id`) for
its items.**

`get()` and `getByQuoteId()` return the fully hydrated aggregate (root + items + fees).

## Rationale

The listing use cases genuinely do not need items, and `grand_total` is denormalized on
the root row exactly so a list can show money without touching items. Making the common
case (a list page) pay for data nobody renders would be the fan-out this design set out
to remove.

Fees stay hydrated in listings because they are a column on the root row (ADR-002) —
they cost nothing extra. This asymmetry is a *consequence* of the storage decision, not
an inconsistency: what is cheap to load is loaded.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Hydrate items per row in `getList()` | Uniform object shape; caller never surprised | Textbook N+1 (51 queries for a 50-row page); violates the performance NFR; punishes the most-used screen in the module | The defect the design exists to avoid |
| Batch-hydrate items for the whole page (one `WHERE proposal_id IN (...)` query) | Uniform shape, only +1 query | Still loads and serializes item data no listing renders; a 50-proposal page with 20 items each ships ~1000 unused rows over REST; encourages callers to treat list responses as full aggregates | Rejected as the default — but this is the exact upgrade path if a real use case appears (see Consequences) |
| A separate lightweight "summary" data interface for lists | Explicit — the type itself says "no items" | A second proposal-shaped type in the API surface, plus mapping; the REST response schema diverges from the entity | Cost outweighs the clarity gain for one nullable relation |
| Lazy-load items on first `getItems()` call | Transparent to callers | A getter that silently issues SQL, once per row, when a template loops the list — an invisible N+1 that only shows up under load | Hidden query cost is worse than an explicit contract |

## Consequences

### Positive

- Account listing and admin list stay index-backed and N+1-free (NFR met)
- The list query cost is independent of how many items proposals contain
- REST list payloads stay small

### Negative

- A caller can hold a `ProposalInterface` whose `getItems()` is empty even though the
  proposal has items — a genuine sharp edge, mitigated only by documentation
- Any future UI wanting an item preview in the list must call `get()` per row (which it
  must not do in a loop) or trigger the batch-hydration upgrade below

### Risks

- Someone "fixes" the empty items by looping `get()` inside a list template → mitigated
  by this ADR, by the documented method contract, and by the integration test that
  asserts a **query count** for `getList()` (a per-row `get()` would break it loudly).
- **Upgrade path if the requirement changes**: batch-hydrate with a single
  `WHERE proposal_id IN (page ids)` collection query — one extra query, still no N+1.
  Do that, not the loop.

## Related

- **Stories**: 005-proposal-repository (unit 001); 004-sales-plane-rest-routes, 005-customer-mine-endpoints (unit 002); 002-my-proposals-account-section (unit 007)
- **Requirements**: FR-4 (getList/SearchCriteria), FR-5 (account listing); NFR Performance (account listing index-backed, no N+1 across page)
- **Previous ADRs**: ADR-002 (fees on the root row — why fees *are* hydrated in listings), ADR-005 (identity map)
