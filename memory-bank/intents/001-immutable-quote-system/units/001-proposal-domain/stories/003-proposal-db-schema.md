---
id: 003-proposal-db-schema
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: model
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 002-proposal-domain
implemented: true
depends_on:
  - 001-module-skeletons
---

# Story: 003-proposal-db-schema

## User Story

**As a** developer
**I want** a declarative schema defining the 2-table Sales Proposal aggregate with all query patterns index-backed
**So that** the 8–10 legacy micro-tables collapse into one aggregate and every read path (listing, guard lookup, expiration sweep) hits an index

## Acceptance Criteria

- [ ] **Given** `Vendor_SalesProposal/etc/db_schema.xml`, **When** `bin/magento setup:upgrade` runs, **Then** tables `sales_proposal` and `sales_proposal_item` are created and `setup:db-declaration:generate-whitelist` output is committed alongside
- [ ] **Given** `sales_proposal`, **When** its columns are inspected, **Then** they match the domain model entity: `entity_id` (PK), `name`, `customer_id`, `store_id`, `status`, `currency_code`, `customer_reference` (nullable — replaces CustomerReference), `expires_at` (nullable, UTC — replaces ExpiredQuote), `terms_accepted_at` (nullable, UTC — replaces TermsAndConditions), `activated_at` (nullable, UTC), `custom_fees` (JSON, nullable — array of `{label, amount, tax_class_id}`, replaces CustomFee), `grand_total`, `materialized_quote_id` (nullable), `order_id` (nullable), `created_by_id`, `created_by_type`, `created_at`, `updated_at`
- [ ] **Given** `sales_proposal_item`, **When** its columns are inspected, **Then** they match the unit brief: `item_id` (PK), `proposal_id` (FK to `sales_proposal.entity_id`, CASCADE delete), `sku`, `qty`, `negotiated_price` (base currency, decimal 20,4), `sort_order`, `row_total`
- [ ] **Given** the declared indexes, **When** `EXPLAIN` is run on the unit's three query patterns, **Then** each uses an index: composite `(customer_id, status)` for account listing, `(materialized_quote_id)` for the guard/linkage lookup, composite `(status, expires_at)` for the expiration sweep — equality column first, since open proposals are a small stable slice while the already-expired set grows forever (measured 10× fewer rows examined; see bolt 002 test report)
- [ ] **Given** the schema, **When** foreign keys are inspected, **Then** there are NO foreign keys into core Magento tables (`customer_entity`, `quote`, `sales_order`, `store`) — `customer_id`, `store_id`, `materialized_quote_id`, `order_id` are plain indexed columns; the only FK is the intra-aggregate `sales_proposal_item.proposal_id → sales_proposal.entity_id`

## Technical Notes

- Declarative schema only (Magento 2.4.7) — no InstallSchema/UpgradeSchema; commit `etc/db_schema_whitelist.json` in the same commit
- Column types: `status` as `varchar(20)` (state machine values: draft/open/activated/ordered/revoked/expired), monetary columns `decimal(20,4)` unsigned where appropriate, `expires_at`/timestamps as `timestamp` stored in UTC (FR-10), `created_at` default `CURRENT_TIMESTAMP`, `updated_at` on-update
- `created_by_type` is the polymorphic discriminator (`admin` / `integration` / `customer`) paired with `created_by_id` per intent constraints
- `materialized_quote_id` gets a plain (non-unique at schema level; uniqueness enforced by domain flow) index — the guard's ≤1-query lock check depends on it (NFR: guard lock check ≤1 query)
- `qty` as `decimal(12,4)` for Magento qty convention even though v1 is simple products
- `custom_fees` as a JSON column (multiple fees per proposal, APPROACH §3) — accessed only through the typed `Fee` value object / data interface, never raw-decoded outside the model layer; `terms_accepted_at`/`activated_at` stamped by the enable flow and StateMachine respectively (domain model invariant 6)
- Index naming per Magento convention (`SALES_PROPOSAL_CUSTOMER_ID_STATUS`, etc.); table comments and column comments required by declarative schema validation

## Dependencies

### Requires
- 001-module-skeletons

### Enables
- 004-proposal-models-and-resources (resource models map to these tables)
- 009-expiration-cron (relies on the `(status, expires_at)` index)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `setup:upgrade` re-run on an installed schema | Idempotent — declarative diff finds no changes, no errors |
| Proposal deleted with items present | `ON DELETE CASCADE` on `sales_proposal_item.proposal_id` removes items atomically |
| Proposal with `expires_at = NULL` (no expiry) | Valid row; expiration sweep predicate (`expires_at <= NOW() AND status = open`) never matches NULL |
| Two proposals pointing at the same `materialized_quote_id` | Schema permits it (plain index); domain flow (unit 003 materializer) is responsible for never producing it — documented in the schema comment |

## Out of Scope

- Data patches / seed data (none needed)
- Models, resource models, collections reading these tables (story 004)
- Any additional column for future metadata features (added per-feature later — 1 column, no new table, per NFR scalability target)
