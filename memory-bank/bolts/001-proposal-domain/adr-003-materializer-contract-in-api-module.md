---
bolt: 001-proposal-domain
created: 2026-07-11T21:35:00Z
status: accepted
superseded_by: null
---

# ADR-003: `MaterializerInterface` contract lives in the Api module to break the API↔materialization circularity

## Context

FR-12 puts the customer enable route (`POST /V1/sales-proposals/mine/:id/enable`)
in unit 002 (proposal-management-api), which owns the consolidated webapi.xml/acl.xml
surface. But enabling delegates to the materializer built in unit 003
(checkout-materialization), which itself depends on unit 001's domain. Naively this
makes 002 and 003 mutually blocking, or forces the enable route into unit 003 —
splitting the `/mine/*` route family and ACL ownership across two modules.

## Decision

Declare `MaterializerInterface::materialize(int $proposalId): CartInterface` in
`Vendor_SalesProposalApi` (bolt 001). Unit 002 implements
`ProposalManagementInterface::enable()` as a ≤3-line delegation (ownership → terms
acceptance → `materializer->materialize()`), compiling and unit-testing against a
mock. Only bolt 009 (the enable route's integration/API tests) is gated on unit 003
shipping the concrete `ProposalMaterializer`.

## Rationale

The Api module is the natural home for cross-unit contracts — that is exactly what
it exists for. The circular *unit* dependency reduces to a one-directional *bolt*
dependency (009 requires 008), and route/ACL consolidation stays intact
(`resource-accessibility` convention: one webapi.xml per domain surface).

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Move enable route into unit 003 | No cross-unit gate | Splits `/mine/*` routes and ACL across two modules; unit 002's "full REST surface" deliverable incomplete on its own | Breaks webapi/ACL consolidation convention (specialist-confirmed) |
| Unit 002 depends on unit 003 wholesale | Simple mental model | Inverts value-first build order (API core before checkout integration); makes every 002 bolt wait on materialization | One endpoint would hold the whole API unit hostage |
| Event-based decoupling (enable dispatches, 003 observes) | Zero compile-time coupling | Enable must return the activated proposal synchronously and propagate materializer errors (stock, currency, total mismatch) with error codes — request/response semantics, not fire-and-forget | Wrong pattern for a synchronous command with a result |

## Consequences

### Positive

- Units 002 and 003 build in parallel after unit 001
- The enable service's unit tests pin the delegation contract (ownership-denied
  never reaches the materializer) years before anyone re-reads this
- Third parties can re-implement materialization behind the same contract

### Negative

- One deliberately tiny bolt (009) exists solely as the integration gate
- The interface's shape is fixed early; a signature change post-003 touches two units

### Risks

- Contract drift (003's implementation needs a param the interface lacks) →
  caught at bolt 007's design stage; the interface can still evolve then because no
  external consumer exists before 009.

## Related

- **Stories**: 002-di-preferences-and-acl-root (unit 001), 006-enable-endpoint-delegation (unit 002), 001-materializer-quote-build (unit 003)
- **Standards**: CLAUDE.md "cross-cutting decisions in ONE service; callers delegate in ≤3 lines"
- **Previous ADRs**: ADR-001 (preferences ship with implementations — the materializer preference lands in bolt 007)
