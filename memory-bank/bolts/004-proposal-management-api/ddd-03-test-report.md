---
stage: test
bolt: 004-proposal-management-api
created: 2026-07-12T11:30:00Z
---

## Test Report: proposal-management-api — services & validation (bolt 004)

### Summary

| Check | Result |
|---|---|
| Unit tests | **249/249 passed**, 658 assertions |
| Integration tests | **88/88 passed**, 514 assertions (41 existing + 47 new) |
| PSR-12 | clean, exit 0 |
| `setup:upgrade` / `setup:di:compile` | green |
| Security review | 4 findings — **all fixed** |
| Standards review | 2 findings — **both fixed** |
| Integration testing | **1 genuine regression found — in a fix from this same bolt** |

### The guards, proven by mutation rather than assertion

Every architectural rule this bolt introduces was verified by **reverting the fix and confirming the
test fails** — not by reading the test and believing it:

| Fix reverted | Test | Result |
|---|---|---|
| sales-plane check removed | customer refused on all 5 operations | 6 failures — the customer's `save`/`transition` actually fired |
| blocked-event dispatch removed | non-draft mutation is audited | 2 failures |
| tax-class rule unwired | fee tax class validated | 2 failures |
| distinct website-mismatch message restored | messages are identical | 1 failure |
| `mb_strlen` → `strlen` | reference length | 1 failure, on the multibyte set only |
| zero-tax-class guard removed | an untaxed fee is accepted | error at the `get()` call |
| trace hard-coded to null | dev-mode stack trace | 1 failure on the developer-mode set |

**The most instructive one.** With a distinct website-mismatch message restored, the *pre-existing*
test still passed — because it only compared `error_code`s. **The code was never the leak; the
sentence was.** That is why the new test asserts the two messages are identical character-for-character.

### Issues found and fixed

**1. [HIGH] The service layer authorized nothing.** Every method resolved the actor only to *attribute*
the action, never to *authorize* it. Bolt 005's ACL was the sole thing standing between a
customer-typed caller and `create()` — where they could set `customer_id` to **anyone** — or `revoke()`
on **any** proposal. An ACL is a configuration file, and a configuration file is one careless
`resource="self"` away from that. I had written in this bolt's own domain model that *"the service must
be safe regardless of who calls it"* and then not enforced it. `assertSalesPlane()` now refuses a
customer on create/addItems/removeItem/open/revoke, in the service that performs the operation, where
the rule holds whichever route or controller reaches it.

**2. [MEDIUM] A customer-enumeration oracle.** The website-mismatch and missing-customer branches shared
an `error_code` but not a message. A sales actor scoped to one website could walk the id space and learn
which customers exist on the others. Both branches now answer identically.

**3. [MEDIUM] Fee `tax_class_id` was accepted unvalidated** — a nonexistent id would have surfaced much
later as a broken total in unit 005's collector, on a proposal a customer was trying to accept.

**4. [MEDIUM] Blocked mutations were not audited.** CLAUDE.md admits no exception: *every* blocked
action is logged. "Who tried to add a line after the customer had already been sent the offer?" is
precisely what the trail exists to answer. `ProposalModificationBlockedPayload` was widened (`quoteId`
is now nullable — it serves both a locked cart and a non-draft proposal) and `assertDraft` dispatches it.

**5. [LOW] Unbounded `customer_reference`** → a driver exception (500) instead of a clean 400.

**6. [LOW] Dev-mode stack traces** were withheld only for *our* exceptions — a debuggability regression
unique to this module's errors.

### The regression this bolt introduced, and caught

Fix #3 broke something real. **`TaxClassRepositoryInterface::get(0)` throws** — because 0 is Magento's
canonical "None": the *absence* of a tax class, not a reference to one, with deliberately no row in
`tax_class`. So the new rule rejected every untaxed fee — the waived pallet deposit, the handling charge
a merchant does not tax — and rejected `Fee`'s own constructor default while it was at it. An untaxed
fee is an ordinary negotiated outcome, and it had become unexpressible through the API.

**The unit tests could not see it**: they mocked tax class 2 vs 999. Only exercising the *real* tax
table caught it. Zero now short-circuits before the repository is asked.

While fixing it, a second rule was added that the security review had also implied: a fee must be taxed
under a **product** class. Magento's tax classes come in two kinds and both are plain integers, so
passing the customer class (id 3 in a stock install) where a product class belongs is a one-character
mistake — accepted quietly, it would surface as a fee `CommonTaxCollector` cannot act on.

### Acceptance Criteria Validation

**001-create-proposal-service** — ✅ create persists `draft` with the store's base currency snapshot and
`created_by_*` from the resolved actor; **`salesproposal_created` is dispatched after the save and an
audit line appears** — the FR-15 hole this bolt was built to close, proven end-to-end:

```json
{"who":"admin:7","what":{"event":"salesproposal_created","proposal_id":26416,"customer_id":1},
 "when":"2026-07-12T10:10:49+00:00","ip":"cli","result":"success"}
```

open/revoke delegate to the StateMachine (DB status + audit line prove the machine, not the service,
dispatched); `InvalidTransitionException` propagates unswallowed.

**002-draft-item-management** — ✅ items persist with server-recomputed totals (a `row_total` smuggled
into the raw data bag is ignored: the row holds the computed 250.0000); same SKU twice upserts to one
line preserving `item_id`; all five non-draft statuses give 409 `proposal_not_draft` **and** a blocked
audit line, with the DB unchanged.

**003-service-validation-errors** — ✅ every rule has a failing-path test and its boundary: qty 0
rejected, **price 0 accepted** (a 100% negotiated discount is legal), fee 0 accepted, `expires_at`
exactly-now rejected. Against the real stack: unknown customer, cross-website customer, unknown store,
unknown SKU, **virtual and configurable products** rejected as `product_type_not_supported`. Batch SKU
lookup: 50 items cost one product query.

### Known gap, recorded deliberately

**A sales-plane refusal writes no audit line**, while a non-draft refusal does. The audit trail is
*proposal*-scoped by construction — every record names a proposal — and a customer refused at `create()`
has no proposal to name. Recording only the subset that happens to have an id would look like coverage
without being it. The primary defense is bolt 005's ACL, which answers 403 and is logged by the webapi
layer; this service-level check is a backstop for a misconfigured route. Noted for IMPROVEMENTS.md
rather than half-solved.

### Verdict

Bolt 004 complete. The trust boundary is real: identity cannot be supplied (ADR-010), server-derived
fields cannot be set (ADR-004), and a customer cannot perform a sales-plane operation no matter which
route reaches the service. Six review findings and one self-inflicted regression were fixed before a
single REST route exists to expose any of it.
