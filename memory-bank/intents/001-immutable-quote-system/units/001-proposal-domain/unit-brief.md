---
unit: 001-proposal-domain
intent: 001-immutable-quote-system
unit_type: module
phase: inception
status: complete
created: '2026-07-11T20:35:00Z'
updated: '2026-07-13T15:03:02Z'
---

# Unit Brief: Proposal Domain

> **Revision 2 (CP2 approved 2026-07-13).** The `activated` status splits into
> `enabled` (this proposal's materialized cart is the customer's active cart; at most
> one per customer) ⇄ `accepted` (terms signed, binding, cart kept but inactive).
> Stories 011 (state-machine/matrix/events/vocabulary rename incl. `enabled_at`) and
> 012 (schema rename + status data patch) — bolt 018. Matrix: `draft → open →
> enabled`, `enabled ⇄ accepted`, `enabled → ordered`; revoked (draft/open), expired
> (open) unchanged.

## Purpose

Foundational shared kernel of the Sales Proposal aggregate: module skeletons and DI
wiring for `Vendor_SalesProposalApi` + `Vendor_SalesProposal`, the 2-table schema,
models and repository (SearchCriteria, identity map, quote-linkage lookup), the
lifecycle state machine, typed domain events, the audit-trail observer, and the
expiration cron. Every other unit builds on this one.

## Scope

### In Scope
- `registration.php`, `module.xml` (with sequence: Api before implementation),
  `composer.json` for both backend modules; proper `.gitignore` posture
- di.xml interface→implementation preferences; acl.xml umbrella root resource
  `Vendor_SalesProposal::proposal` (children added by unit 002)
- `db_schema.xml`: `sales_proposal` + `sales_proposal_item` with all indexes
  (customer_id+status, materialized_quote_id, expires_at+status)
- Data models + resource models + collections implementing Api/Data interfaces
- `ProposalRepositoryInterface` impl: get, getList(SearchCriteria), save, delete,
  deleteById; request-scope identity map; `getByQuoteId()` linkage lookup (shared
  source of truth for units 003/004/005)
- `StateMachine`: draft→open→activated→ordered, revoked (draft/open), expired (open);
  `InvalidTransitionException`; sole writer of the status field
- Typed event payload objects + dispatch per transition (FR-14 event list)
- Audit observer: structured JSON lines to `var/log/sales_proposal_audit.log`
- Expiration cron (UTC, indexed batch) + read-time expiry derivation

### Out of Scope
- Management services and REST routes (unit 002)
- Materialization, guard plugins, totals collectors (units 003/004/005)
- Any frontend (unit 007)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-3 | Lifecycle state machine with events + audit per transition | Must |
| FR-4 | Full repository contract + identity map | Must |
| FR-10 | Expiration: cron + read-time derivation, UTC | Must |
| FR-14 | Typed domain events (7 events) | Must |
| FR-15 | Audit trail: JSON lines, who/what/when/IP/result | Must |
| — | Module skeletons, di.xml preferences, acl root, linkage lookup (foundation, specialist-flagged) | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| Proposal | Sales offer aggregate root | id, name, customer_id, store_id, status, currency_code, customer_reference, expires_at, terms_accepted_at, activated_at, custom_fees (JSON: label/amount/tax_class[]), grand_total, materialized_quote_id, order_id, created_by_id, created_by_type, timestamps |
| ProposalItem | Line with negotiated price | id, proposal_id, sku, qty, negotiated_price (base currency), sort_order, row_total |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| Repository CRUD | Persistence contract | entity / SearchCriteria | entity / search results |
| getByQuoteId | Lock/linkage lookup | quote_id | Proposal or null (request-cached) |
| StateMachine::transition | Sole status writer | proposal, target status | persisted transition + event + audit |
| Expiration sweep | Cron batch transition | now (UTC) | expired proposals + events |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 10 |
| Must Have | 10 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-module-skeletons | Backend module skeletons + sequence | module | Must | Planned |
| 002-di-preferences-and-acl-root | DI preferences + ACL umbrella root | module | Must | Planned |
| 003-proposal-db-schema | Declarative schema, 2 tables + indexes | model | Must | Planned |
| 004-proposal-models-and-resources | Entities, resource models, collections | model | Must | Planned |
| 005-proposal-repository | Repository + identity map + getByQuoteId | module | Must | Planned |
| 006-lifecycle-state-machine | State machine + transition matrix | module | Must | Planned |
| 007-domain-events | Typed payloads + dispatch | module | Must | Planned |
| 008-audit-trail-observer | JSON audit log observer | module | Must | Planned |
| 009-expiration-cron | Cron + read-time expiry derivation | cron | Must | Planned |
| 010-linkage-integrity | order_id index, getByOrderId, conditional delete + quote cascade, order reference | module | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| — | Foundation unit |

### Depended By
| Unit | Reason |
|------|--------|
| 002-proposal-management-api | Contracts, repository, state machine |
| 003-checkout-materialization | Aggregate + linkage + state machine |
| 004-cart-lock-guard | getByQuoteId lock lookup, events |
| 005-pricing-extensions | Proposal item/fee data |
| 007-proposal-frontend-hyva | Transitively via 002/003/004 |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| MySQL (Magento DB) | Aggregate persistence | Low |

---

## Technical Context

### Suggested Technology
Magento 2.4.7 declarative schema; service contracts in `SalesProposalApi\Api`;
PSR-3 dedicated audit logger via virtualType handler; `store_id` scoping.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| Event manager | Event | `salesproposal_*` dispatches |
| Cron | Scheduled | crontab.xml group |

### Data Storage
| Data | Type | Volume | Retention |
|------|------|--------|-----------|
| sales_proposal / sales_proposal_item | SQL | Low-mid | Permanent |
| Audit log | JSON lines file | Append-only | Log rotation (ops) |

---

## Constraints

- No FKs into core tables; linkage via plain indexed columns
- Status written ONLY by StateMachine (project standard: single state service)
- Every query pattern index-backed in db_schema.xml; audit log separate from
  operational log; strict types, PSR-12, constructor DI (project CLAUDE.md)

---

## Success Criteria

### Functional
- [ ] Full legal/illegal transition matrix unit-tested (`InvalidTransitionException`)
- [ ] Repository integration tests: CRUD + getList filters/pagination/sort
- [ ] Cron flips overdue proposals; read-time derivation blocks stale enables
- [ ] Every transition dispatches exactly one typed event + one audit JSON line

### Non-Functional
- [ ] Proposal load ≤ 2 queries; repeat `get()`/`getByQuoteId()` in-request → 0 queries
- [ ] Expiration sweep index-backed batch

### Quality
- [ ] ≥80% unit coverage on Model/Service; PHPUnit green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 001-proposal-domain | ddd | 001, 002 | Skeletons + wiring |
| 002-proposal-domain | ddd | 003, 004, 005 | Schema + persistence |
| 003-proposal-domain | ddd | 006, 007, 008, 009 | Lifecycle + observability |
| 015-proposal-domain | ddd | 010 | Linkage integrity (replan — ADR-013) |

---

## Notes

`MaterializerInterface` contract lives in `SalesProposalApi` (defined here in story
002 wiring scope) so unit 002 can compile/mock against it before unit 003's concrete
implementation lands — specialist-recommended circularity resolution.
