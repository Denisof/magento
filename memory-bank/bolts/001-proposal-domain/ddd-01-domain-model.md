---
stage: model
bolt: 001-proposal-domain
created: 2026-07-11T21:05:00Z
---

## Static Model: proposal-domain

Scope note: this is the static model of the **Sales Proposal bounded context** —
the shared kernel all seven units build on. Bolt 001 realizes its contracts
(interfaces, module skeletons, DI preferences); bolts 002–003 realize persistence
and behavior. Later bolts reference this artifact rather than re-modeling.

### Bounded Context

**Sales Proposal** — a sales offer document composed by the sales side with
negotiated prices, presented to a customer, and converted into a native Magento
quote only at acceptance. Deliberately NOT a cart: it holds no pricing/tax logic of
its own; Magento remains the checkout engine. The context touches core Magento at
exactly two seams (ProposalMaterializer → quote; CartLockGuard ← quote mutations).

### Entities

- **Proposal** (aggregate root): `entity_id` (PK — Magento `sales_order` precedent;
  the contract exposes `getEntityId()`, and `sales_proposal_item.proposal_id` is the
  FK back to it), `name`, `customer_id`, `store_id`,
  `status` (ProposalStatus), `currency_code` (integrity snapshot of website base
  currency at creation), `customer_reference` (PO, optional — replaces
  CustomerReference micro-table), `expires_at` (UTC, optional — replaces
  ExpiredQuote), `terms_accepted_at` (UTC, nullable — replaces TermsAndConditions),
  `activated_at` (UTC, nullable), `grand_total` (base currency, fee-inclusive),
  `materialized_quote_id` (nullable linkage), `order_id` (nullable, set on
  `ordered`), `created_by` (CreatedBy), `created_at`, `updated_at`, items[], fees[].
  Business rules: items/fees mutable ONLY in `draft`; `grand_total` recomputed on
  every draft mutation and immutable afterwards; status written exclusively by the
  StateMachine; expiry is derived at read time (`open` + `expires_at` past ⇒
  effectively expired) so display/guard never lag the cron; enabling constitutes
  T&C acceptance — `terms_accepted_at` is stamped from an explicit
  `accept_terms: true` before materialization, `activated_at` on the
  open→activated transition.
- **ProposalItem**: `item_id`, `proposal_id`, `sku`, `qty` (decimal 12,4 > 0),
  `negotiated_price` (base currency, ≥ 0), `sort_order`, `row_total`.
  Business rules: SKU must exist and be a simple product (v1); negotiated price is
  a base-currency value — display conversion happens only at materialization.

### Value Objects

- **ProposalStatus**: enum `draft | open | activated | ordered | revoked | expired`
  — equality by value; no free-form strings cross the API boundary.
- **Fee**: `label`, `amount` (base currency, ≥ 0), `tax_class_id` — immutable line
  on the aggregate, multiple per proposal, stored as the `custom_fees` JSON column
  on `sales_proposal` (APPROACH §3 — no separate table).
- **CreatedBy**: polymorphic pair `created_by_id` + `created_by_type`
  (`admin | integration | customer`) — identifies the sales-plane actor.

### Aggregates

- **Proposal** (root) — members: ProposalItem[], Fee[]. Boundary: everything the
  legacy design spread over 6–8 micro-tables (immutability flag, expiration, T&C,
  PO reference, custom fees, item sorting) is a field of this aggregate.
  Invariants:
  1. Items/fees change only while `status = draft`
  2. `grand_total` equals Σ(item row totals) + Σ(fees) (+ fee tax at
     materialization verification time)
  3. `materialized_quote_id` set ⇔ status ∈ {activated, ordered}
  4. `order_id` set ⇔ status = ordered
  5. Persistence in 2 tables (`sales_proposal`, `sales_proposal_item`); load ≤ 2
     queries; no FKs into core tables (plain indexed linkage columns)
  6. `terms_accepted_at` and `activated_at` set ⇔ status ∈ {activated, ordered} —
     no activation without recorded T&C acceptance

### Domain Events (typed payload objects — no raw arrays)

- **salesproposal_created**: trigger: aggregate persisted in `draft` — payload:
  proposal_id, customer_id, created_by
- **salesproposal_opened**: trigger: draft → open — payload: proposal_id
- **salesproposal_activated**: trigger: open → activated (materialization verified)
  — payload: proposal_id, quote_id
- **salesproposal_ordered**: trigger: activated → ordered — payload: proposal_id,
  quote_id, order_id
- **salesproposal_revoked**: trigger: draft/open → revoked — payload: proposal_id,
  actor
- **salesproposal_expired**: trigger: open → expired (cron or read-time) — payload:
  proposal_id, expires_at
- **salesproposal_modification_blocked**: trigger: CartLockGuard refuses a mutation
  — payload: quote_id, proposal_id, operation, actor
  (dispatched by unit 004; payload class owned here with the other event types)

Each StateMachine transition dispatches its event exactly once; the audit observer
subscribes to all of them (domain emits, audit listens).

### Domain Services

- **StateMachine** (`SalesProposal\Model\StateMachine`): operations:
  `transition(Proposal, ProposalStatus $to)`; sole writer of `status`; validates
  against the legal-transition matrix (draft→open→activated→ordered; revoked from
  draft/open; expired from open); throws `InvalidTransitionException` (chained
  cause where applicable); dispatches the transition's event; dependencies:
  repository, event manager.
- **ExpirationService** (cron entry + read-time derivation): operations:
  `expireOverdue()` (indexed batch, UTC), `isEffectivelyExpired(Proposal)`;
  dependencies: repository, StateMachine, clock.
- **AuditLogger** (observer over domain events): writes one structured JSON line
  per event to `var/log/sales_proposal_audit.log` — who (`created_by`/customer),
  what, when (ISO 8601), IP, result; dedicated PSR-3 channel (virtualType),
  separate from the operational log.

### Repository Interfaces (SalesProposalApi\Api)

- **ProposalRepositoryInterface**: entity: Proposal — methods: `get(int)`,
  `getList(SearchCriteriaInterface)`, `save(ProposalInterface)`,
  `delete(ProposalInterface)`, `deleteById(int)`,
  `getByQuoteId(int): ?ProposalInterface` (single lock/linkage source of truth for
  units 003/004/005). Request-scope identity map: repeated `get()`/`getByQuoteId()`
  within one request issue no additional query.

### Contracts declared in this bolt (Api module surface)

- Data: `ProposalInterface`, `ProposalItemInterface`,
  `ProposalSearchResultsInterface` (+ Fee/CreatedBy as typed accessors)
- Services: `ProposalRepositoryInterface`, `ProposalManagementInterface`
  (implemented by unit 002), `MaterializerInterface` (implemented by unit 003 —
  declared here so unit 002 compiles/mocks against it), `CartLockGuardInterface`
  (implemented by unit 004)
- Exceptions: `ProposalException` (domain base, `LocalizedException` family) ←
  `InvalidTransitionException`, `ProposalValidationException`,
  `ProposalLockedException` (base in the `LocalizedException` family keeps plugin
  `@throws` compatibility; APPROACH §9 hierarchy)
- ACL: umbrella root `Vendor_SalesProposal::proposal` (children added by unit 002)
- Module sequence: `Vendor_SalesProposalApi` loads before `Vendor_SalesProposal`

### Ubiquitous Language

- **Proposal**: the immutable sales offer aggregate (never called "quote" in code —
  "quote" means the native Magento cart entity)
- **Open**: proposal published to the customer, awaiting activation
- **Enable / Activate**: customer accepts → materialization into a native quote
- **Acceptance**: enabling IS the T&C acceptance act — explicit `accept_terms`
  flag, timestamped as `terms_accepted_at`, audited (who/when/IP)
- **Materialization**: building the native Magento quote from an open proposal
- **Materialized quote**: the native quote under lock, linked via
  `materialized_quote_id`
- **Lock / Locked**: the immutability of a materialized quote, decided solely by
  CartLockGuard
- **Sales plane / Customer plane**: the two REST auth surfaces (admin/integration
  vs customer `self`)
- **Expiry derivation**: computing expired-ness at read time instead of trusting
  the cron flag

### Story Coverage

- ✅ 001-module-skeletons: module boundary, load sequence, context ownership
- ✅ 002-di-preferences-and-acl-root: full contract list + preference targets + ACL
  root (the DI wiring realizes the interfaces enumerated above)
- (Forward context for bolts 002/003: entities, invariants, events, services)
