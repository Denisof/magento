---
stage: test
bolt: 001-proposal-domain
created: 2026-07-11T22:15:00Z
---

## Test Report: proposal-domain (bolt 001 — skeletons, contracts, ACL root)

### Summary

| Check | Result |
|---|---|
| Unit tests | **8/8 passed**, 14 assertions (`ProposalExceptionHierarchyTest`) |
| Integration tests | n/a — no persistence or behavior in a contracts-only bolt (bolt 002 onward) |
| PSR-12 (`phpcs --standard=PSR12 app/code/Vendor`) | **clean**, exit 0 (15 PHP files incl. tests) |
| `php -l` (all files) | pass |
| `bin/magento module:status` | both modules enabled; `SalesProposalApi` sequenced first |
| `bin/magento setup:upgrade` | **green** |
| `bin/magento setup:di:compile` | **green** — extension interfaces generated (6 files under `generated/code/Vendor/SalesProposalApi/Api/Data/`) |
| Code/standards review (specialist) | **no blocking findings** |
| Security review (specialist) | 2 HIGH — both are unit-002 implementation constraints, now recorded as ADR-004 + story acceptance criteria |

Coverage note: the ≥80% Model/Service coverage bar does not bind here — this bolt
ships interfaces plus four exception classes, and the exceptions are fully covered.

### What the unit tests actually pin

`ProposalExceptionHierarchyTest` covers the only executable behavior in the bolt, and
deliberately targets the two properties later units depend on:

1. **Family membership** (`ProposalException`, `InvalidTransitionException`,
   `ProposalLockedException` are all `LocalizedException`) — the cart lock guard
   (unit 004) throws through plugins on core service contracts whose declared
   `@throws` only permits that family. If this regressed, blocked-cart attempts would
   surface as HTTP 500 instead of an actionable domain error.
2. **Cause chaining** — every domain exception preserves `getPrevious()`. The audit
   trail (FR-15) is only as good as the cause it records.
3. **`ProposalValidationException` error codes** — `terms_not_accepted`,
   `unknown_sku`: a translated `Phrase` for humans, a stable token for clients,
   with the cause chained and the message interpolated.

### Acceptance Criteria Validation

**Story 001-module-skeletons**
- ✅ `registration.php`, `module.xml`, `composer.json` for both modules
- ✅ `<sequence>` guarantees Api loads before the implementation (verified via `module:status`)
- ✅ `setup:upgrade` green with both modules enabled
- ✅ `.gitignore` present from the first commit (the repo had none — added)

**Story 002-di-preferences-and-acl-root**
- ✅ Full contract surface: 4 data interfaces, 4 service interfaces, 4 exceptions
- ✅ All `ddd-01` aggregate fields exposed, including `terms_accepted_at`, `activated_at`, `getFees()`, `materialized_quote_id`, `order_id`, `created_by_id`/`created_by_type` (independently confirmed by the standards reviewer against the domain model)
- ✅ ACL umbrella root `Vendor_SalesProposal::proposal` under `Magento_Backend::admin`, no premature children
- ✅ di.xml carries **no preferences**, per ADR-001 — verified intentional, `di:compile` green regardless
- ✅ `MaterializerInterface` declared in the Api module per ADR-003, unblocking unit 002

### Issues Found (and what was done)

**1. `setup:di:compile` failed on first run — fixed in this bolt.**
Magento's `TypeProcessor` reads the *docblock*, not the native return type, when
generating extension interfaces: `Method's return type must be specified using
@return annotation. See ...ProposalInterface::getExtensionAttributes()`. Added
explicit `@return`/`@param` annotations to `getExtensionAttributes()`/
`setExtensionAttributes()` on both data interfaces. This is a genuine framework
constraint that overrides the project's "no redundant `@return`" rule — every future
`Api/Data` interface needs it.

**2. [HIGH, security review] Mass assignment via data-interface setters — deferred to unit 002 by design, not left open.**
`ServiceInputProcessor` populates *every* setter of a webapi method's parameter type
from the JSON body. Binding `ProposalInterface` to a route would let a caller POST
`{"status":"activated","grand_total":0.01,"created_by_type":"admin"}` and forge a
pre-activated proposal with a fake total and creator — bypassing the state machine
(FR-3) and poisoning the audit trail (FR-15) at its source. Not fixable at the
contract layer (the repository needs those setters to hydrate entities).
**Action taken**: ADR-004 records the mitigation (dedicated `ProposalCreateRequestInterface`/
`ProposalItemRequestInterface`, server-side derivation of protected fields, totals
recomputed not trusted, `force="true"` in webapi.xml as a second layer), and binding
acceptance criteria — including a required hostile-body API test — were added to unit
002 stories 001, 002 and 005.

**3. [HIGH, security review] IDOR on the customer plane — same treatment.**
The `self` resource proves only that *a* customer is authenticated, not that they own
proposal #123. Wiring `GET /mine/:id` straight to `ProposalRepositoryInterface::get()`
would let any customer enumerate IDs and read other customers' negotiated prices and
PO references. **Action taken**: ADR-004 §4 plus an acceptance criterion on story 005
requiring a customer-scoped service method that asserts ownership and returns **404**
(not 403 — a 403 confirms the ID exists).

**4. [doc] Stale line in `ddd-02-technical-design.md`** claimed the Api module needs
`magento/framework` only; the code correctly requires `magento/module-quote` because
ADR-003 places the `CartInterface`-typed contracts here. Design doc corrected.

### Recommendations (carried forward)

- Unit 002 must implement ADR-004 before any route goes live; the hostile-body API
  test is the regression guard.
- Every future `Api/Data` interface: explicit `@return` on `getExtensionAttributes()`.
- Bolt 002's `db_schema.xml` uses `entity_id` as the PK (`sales_order` precedent), with
  `sales_proposal_item.proposal_id` as the FK — settled during this bolt.

### Verdict

Bolt 001 complete. Both modules install, compile, and pass standards in the real
2.4.7 stack; the contract surface is confirmed complete against the domain model by an
independent reviewer; and the two security findings are converted into enforceable
constraints on the unit that can actually fix them, rather than left as prose.
