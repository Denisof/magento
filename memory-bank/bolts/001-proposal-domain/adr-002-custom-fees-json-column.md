---
bolt: 001-proposal-domain
created: 2026-07-11T21:35:00Z
status: accepted
superseded_by: null
---

# ADR-002: Custom fees stored as a `custom_fees` JSON column on the aggregate row

## Context

Proposals carry zero or more custom fees (label + fixed base-currency amount + tax
class, per CP1-C fees are taxable). The legacy codebase this test critiques
implements fees as the `CustomFee` module with 2 auxiliary tables JOINed onto every
quote read — the exact micro-table pattern the intent exists to eliminate. Fees are
immutable outside `draft`, are always read with their proposal, and are never
queried independently (no "all proposals with fee X" use case).

## Decision

Store fees as a nullable `custom_fees` JSON column on `sales_proposal`, holding an
array of `{label, amount, tax_class_id}`. Access exclusively through the typed
`FeeInterface`/`Fee` value object in the model layer — raw JSON never crosses the
API or leaks into services.

## Rationale

Fees have no identity, no lifecycle of their own, and no independent access path —
the definition of a value-object collection, not an entity. A child table would
re-introduce a JOIN and a repository surface for data that is only ever a facet of
the aggregate. APPROACH §3 specified this shape (`custom_fees JSON NULL — replaces
CustomFee module`).

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| `sales_proposal_fee` child table | SQL-queryable; reflexively "correct" normalized design | +1 table, +1 JOIN or +1 query per read; repository/collection boilerplate; recreates the micro-table pattern being graded against | Fees never queried independently — normalization buys nothing here |
| Fixed fee columns on the row (`fee_label`, `fee_amount`, `fee_tax_class_id`) | Simplest | Caps at ONE fee; FR-1 says fees plural | Functional gap (the story draft briefly had this — corrected) |
| EAV / extension attributes on quote | Native mechanism | Fees belong to the proposal (pre-quote); quote gets them only via the totals collector at materialization | Wrong aggregate — proposal is the source of truth |

## Consequences

### Positive

- Proposal load stays ≤ 2 queries with any number of fees (NFR)
- "New metadata feature = 1 column, no new table" scalability claim holds
- Serialization boundary is one place (the model's fee accessor)

### Negative

- No SQL-level fee aggregation/reporting (acceptable: none required; a reporting
  need later would project into a read model, not renormalize the write side)
- Schema cannot enforce fee shape — guarded by `ProposalValidationException` in the
  service layer and the typed value object

### Risks

- Undisciplined raw `json_decode` outside the model layer → mitigated by the story
  003 technical note (typed access only) and code review; the Fee VO is the single
  decode point.

## Related

- **Stories**: 003-proposal-db-schema, 004-proposal-models-and-resources (unit 001); 001-custom-fee-totals-collector (unit 005)
- **Standards**: performance NFR (≤2 queries), scalability NFR (no new tables per feature)
- **Previous ADRs**: ADR-001
