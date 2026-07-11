---
last_updated: 2026-07-11T21:35:00Z
total_decisions: 3
---

# Decision Index

This index tracks all Architecture Decision Records (ADRs) created during Construction bolts.
Use this to find relevant prior decisions when working on related features.

## How to Use

**For Agents**: Scan the "Read when" fields below to identify decisions relevant to your current task. Before implementing new features, check if existing ADRs constrain or guide your approach. Load the full ADR for matching entries.

**For Humans**: Browse decisions chronologically or search for keywords. Each entry links to the full ADR with complete context, alternatives considered, and consequences.

---

## Decisions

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
