---
bolt: 001-proposal-domain
created: 2026-07-11T22:10:00Z
status: accepted
superseded_by: null
---

# ADR-004: Separate webapi input DTOs — never bind `ProposalInterface` as a REST request body

## Context

Raised by the security review of bolt 001 (Stage 5), before any route exists — the
cheapest possible moment to decide.

`ProposalInterface` is a full aggregate contract: it necessarily exposes setters for
`status`, `grand_total`, `materialized_quote_id`, `order_id`, `terms_accepted_at`,
`activated_at`, `created_by_id`, `created_by_type`, `entity_id`. Magento's
`ServiceInputProcessor` deserializes a REST request body by calling **every** matching
setter on the service method's parameter type. So if unit 002 wires
`ProposalManagementInterface::create(ProposalInterface $proposal)` as a webapi route,
the request body is mapped straight onto the aggregate.

Concrete attack: an integration holding only `Vendor_SalesProposal::create` POSTs

```json
{"name":"x","customer_id":5,"status":"activated","grand_total":0.01,
 "created_by_id":1,"created_by_type":"admin"}
```

and persists a pre-activated proposal with a forged total and a forged creator
identity — bypassing the FR-3 state machine (which is supposed to be the *only*
writer of `status`) and poisoning the FR-15 audit trail at its source. The same
applies to `ProposalItemInterface::setRowTotal()` / `setProposalId()` on the items
route (corrupt totals, or graft an item onto another customer's proposal).

The docblock on `setStatus()` ("callers outside the state machine must not use this")
is documentation. It stops nothing.

## Decision

1. **REST input types are dedicated request interfaces, not the aggregate.** Unit 002
   declares `ProposalCreateRequestInterface` and `ProposalItemRequestInterface` in
   `Vendor_SalesProposalApi\Api\Data` exposing **only** client-settable fields:
   - create: `name`, `customer_id`, `store_id`, `customer_reference`, `expires_at`, `fees[]`
   - item: `sku`, `qty`, `negotiated_price`, `sort_order`
   Everything else is derived server-side and is not addressable from a request body.
2. **Server derives, never trusts**: `created_by_id`/`created_by_type` come from
   `UserContextInterface`; `status` only from the `StateMachine`; `row_total` and
   `grand_total` are recomputed from `qty × negotiated_price` (+ fees) — a
   client-supplied total is ignored, not validated; `terms_accepted_at`/`activated_at`
   are stamped by the enable flow; `materialized_quote_id`/`order_id` by the
   materializer/observer.
3. **Defense in depth**: `webapi.xml` additionally declares
   `<data><parameter name="..." force="true">` overrides for the customer-scoped
   fields, so even a future signature slip cannot honor a hostile body.
4. **Ownership is a service-layer decision, never `self` alone.** `self` proves only
   "some customer is authenticated" — not that they own proposal #123. Customer-plane
   reads (`GET /mine/:id`) must not bind straight to `ProposalRepositoryInterface::get()`;
   they go through a customer-scoped method that asserts
   `proposal.getCustomerId() === userContext.getUserId()` and throws
   `NoSuchEntityException` (404, not 403 — a 403 confirms the ID exists) on mismatch.

`ProposalInterface` stays exactly as it is: it is the *domain/response* contract, and
the repository legitimately needs those setters to hydrate entities.

## Rationale

The vulnerability is not in the aggregate contract — it is in *reusing* it as an input
type. Splitting input from aggregate is the standard mitigation (Magento's own
`mass-assignment` security guidance) and costs two small interfaces.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Reuse `ProposalInterface` as input, strip protected fields in the service | No new interfaces; schema reuse in API docs | The allow-list lives in service code and must be updated every time a field is added — a field added in year 2 is silently client-settable; reviewers cannot see the boundary from the contract | Fails open on the most likely future mistake |
| Reuse the aggregate but rely solely on `force="true"` in webapi.xml | Declarative, no code | Only protects fields someone remembered to list; a new field defaults to writable; nothing protects non-REST callers | Same fail-open shape; kept only as a second layer |
| Remove the protected setters from `ProposalInterface` | Strongest possible | The repository/state machine need them to hydrate and mutate entities; would force reflection or a parallel internal interface | Breaks the persistence layer to fix an API-layer problem |

## Consequences

### Positive

- The set of client-writable fields is visible in one interface a reviewer can read
- Adding an aggregate field is safe by default: it is *not* client-settable unless
  someone deliberately adds it to a request interface
- Recomputing totals server-side means a hostile or buggy client cannot skew money

### Negative

- Two extra interfaces plus a mapping step (request DTO → aggregate) in unit 002
- API docs must describe the request shape separately from the response shape (this
  is arguably a feature)

### Risks

- Someone later adds a convenience route binding the aggregate directly → mitigated by
  the acceptance criteria now written into unit 002's stories (001, 002, 004, 005) and
  by API tests that POST a hostile body (`status`, `grand_total`, `created_by_*`) and
  assert the persisted proposal ignored every one of them.

## Related

- **Stories**: 001-create-proposal-service, 002-draft-item-management, 003-service-validation-errors, 004-sales-plane-rest-routes, 005-customer-mine-endpoints (unit 002)
- **Requirements**: FR-1, FR-2, FR-3 (state machine is sole status writer), FR-5, FR-12, FR-15; NFR Security (validate at service layer; no cross-customer access)
- **Previous ADRs**: ADR-003 (contract placement — the request interfaces live in the Api module too)
