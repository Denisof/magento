---
id: 012-status-rename-migration
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: model
status: deferred
priority: must
created: 2026-07-13T15:03:02Z
assigned_bolt: null
implemented: false
deferred: 2026-07-13T16:10:00Z — user decision at bolt 018 Stage 2 checkpoint: no data
  migration for existing rows right now. The db_schema.xml column rename
  (activated_at → enabled_at) moved into story 011; the status data patch + per-row
  audit stays specified here for whenever real data must be carried over. Until then,
  pre-existing 'activated' rows require a documented manual UPDATE (the state machine
  reports them as corrupt, by design).
depends_on: [003-proposal-db-schema, 011-lifecycle-split-state-machine]
---

# Story: 012-status-rename-migration

> **Revision 2.** The `activated` → `enabled`/`accepted` split (story 011) must also be
> true for data already in the table and for the schema itself. Pre-production: a
> breaking rename with a data patch, no API versioning shim (CP1 rev2-D).

## User Story

**As a** developer deploying the revised lifecycle
**I want** existing proposal rows and the schema to speak the new vocabulary after `setup:upgrade`
**So that** no row ever carries a status the state machine does not recognize (which it reports as corrupt)

## Acceptance Criteria

- [ ] **Given** `db_schema.xml`, **When** the schema is declared, **Then** the `activated_at` column is renamed `enabled_at` losslessly (declarative rename via `onCreate="migrateDataFrom(activated_at)"`), and the whitelist is regenerated
- [ ] **Given** existing rows with status `activated`, **When** the data patch runs, **Then** a row whose `materialized_quote_id` points to a quote that is currently the owning customer's **active** quote becomes `enabled`, and every other `activated` row becomes `accepted` — batched SQL inside the resource-model/patch layer, no loading of full collections
- [ ] **Given** the patch has run, **When** any customer is inspected, **Then** they have at most one `enabled` proposal (the patch itself cannot mint two, since Magento keeps one active quote per customer; asserted in the integration test)
- [ ] **Given** a re-run (`setup:upgrade` twice), **When** the patch is applied again, **Then** it is a no-op (standard patch registry semantics; no `activated` rows remain to remap)
- [ ] **Given** the audit log contract (FR-15), **When** the patch remaps rows, **Then** it writes one structured audit line per remapped proposal (who: system/migration, what: vocabulary migration old→new, when, result) — migration is a state-affecting action and must not be invisible to the trail

## Technical Notes

- `Setup/Patch/Data/MigrateActivatedStatusVocabulary` implementing `DataPatchInterface` (+ `PatchVersionInterface` not needed — new module history); direct SQL permitted inside the patch with a justifying comment (project standard)
- Active-quote check joins `quote.is_active = 1` on `materialized_quote_id` and `quote.customer_id = sales_proposal.customer_id` — read-only reference to the core table, no FK (ADR-013 posture unchanged)
- The patch depends on the schema rename (declare `getDependencies()` accordingly)
- Integration test: seed rows in old vocabulary (raw SQL fixture, since the new constants no longer produce `activated`), run patch, assert the mapping matrix and idempotency
- Cross-referenced FRs: FR-3 (migration), FR-15 (audit)

## Dependencies

### Requires
- 003-proposal-db-schema (the table being migrated), 011-lifecycle-split-state-machine (the new vocabulary)

### Enables
- Deployment of every other revision-2 story on an environment holding pre-revision data

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `activated` row whose materialized quote was deleted by `CleanExpiredQuotes` | No active-quote match → `accepted` (correct: binding, cart gone, re-materialized on next re-enable — ADR-013 path) |
| `activated` row whose quote exists but is inactive | `accepted` |
| Two `activated` rows for one customer, one cart active | Active-linked row → `enabled`, other → `accepted` |
| Fresh install (no rows) | Patch no-ops; schema rename creates `enabled_at` directly |
