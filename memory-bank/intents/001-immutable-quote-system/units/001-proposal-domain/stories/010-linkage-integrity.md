---
id: 010-linkage-integrity
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-12T17:15:00Z'
assigned_bolt: 015-proposal-domain
implemented: true
depends_on:
  - 005-proposal-repository
---

# Story: 010-linkage-integrity

## User Story

**As a** system that must never lose a negotiated price
**I want** the proposal's links to the quote and the order to be complete, indexed, and impossible to
break by deletion
**So that** a locked cart can never be orphaned into an unlocked one, and an order can always name the
offer it came from

## Context (why this story exists after unit 001 was "done")

Raised during bolt 006's design (ADR-013). Three defects in what shipped:

1. **`order_id` has no index.** Any order → proposal lookup is a full table scan of every proposal ever
   written.
2. **`delete()` is unconditional.** Deleting an `activated` proposal makes the guard's `getByQuoteId()`
   return `null`, so the customer's materialized cart **is no longer locked** — a quantity change then
   wipes `custom_price` through core's `Quote\Item\Updater`. One call drops the negotiated prices out
   of a live cart.
3. **The link is one-way.** An order carries a `base_grand_total` containing a negotiated fee, and
   cannot name the offer that explains it.

## Acceptance Criteria

- [ ] **Given** `db_schema.xml`, **When** the schema is inspected, **Then** `order_id` carries a
  `SALES_PROPOSAL_ORDER_ID` index — and there is still **no foreign key into any core table**
  (`CleanExpiredQuotes` deletes quotes on a schedule: an FK would cascade that cron into deleting
  proposals, or fail and break quote cleanup store-wide)
- [ ] **Given** `getByOrderId(int)`, **When** called for a negotiated order, **Then** the proposal comes
  back in ≤1 indexed query; for an ordinary order it returns `null`; **both** answers are cached for the
  request (most orders were never negotiated — the negative answer is the one that must be cheap)
- [ ] **Given** a proposal with an `order_id`, **When** `delete()`/`deleteById()` is called, **Then** it
  is **REFUSED** (`CouldNotDeleteException`) and the row survives
- [ ] **Given** a proposal with a materialized quote and no order, **When** it is deleted, **Then** the
  proposal **and its quote** are deleted together — leaving no cart to unlock
- [ ] **Given** a draft/open/revoked/expired proposal with neither quote nor order, **When** deleted,
  **Then** it is deleted normally
- [ ] **Given** an order read through `OrderRepositoryInterface`, **When** it came from a proposal,
  **Then** it carries `extension_attributes.sales_proposal_id` and `.sales_proposal`; an ordinary order
  carries neither (not empty values); **and a page of 50 orders costs ONE proposal query, not 50**
- [ ] **Given** the whole change, **When** reviewed, **Then** **no column was added to any core table**

## Technical Notes

- Third identity map (`$byOrderId`) mirroring `getByQuoteId` exactly: `array_key_exists` (a cached
  `null` is a hit), purge on every write, cleared in `_resetState()` (ADR-005).
- The delete guard keys on the **linkage columns**, not on a status list — a status added to the
  lifecycle later cannot open a hole by being forgotten in an array.
- The quote cascade uses `CartRepositoryInterface::delete()`, inside the same transaction as the
  proposal delete; a quote that is already gone is not an error (Magento may have cleaned it).
- `AttachProposal` plugin on `OrderRepositoryInterface`: `afterGet` + **batch-loading** `afterGetList`
  (one `order_id IN (...)` query per page — the admin grid renders up to 200 rows).
- Reverse direction needs no rule: Magento may delete the *quote* at any time; the proposal keeps a dead
  link and there is no cart to unlock. That is why re-enable must **re-materialize** (unit 003 story 004).

## Dependencies

### Requires
- 005-proposal-repository (the repository and identity map this extends)

### Enables
- 005-order-placed-observer (unit 003 — sets `order_id`, then consumes `getByOrderId`)
- 001-cart-lock-guard-service (unit 004 — the guard whose decision the cascade protects)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Delete a proposal whose quote Magento already cleaned | Proposal deleted; the missing quote is not an error |
| Delete an `activated` proposal with a live cart | Proposal and cart both deleted — no unlocked cart, no wiped prices |
| `getByOrderId` for an order that was never negotiated | `null`, cached; repeat calls cost nothing |
| An order-grid page of 200 orders, 3 of them negotiated | One proposal query total |

## Out of Scope

- The order observer that *sets* `order_id` (unit 003, bolt 008)
- Rendering the fee line on the order (unit 005 / bolt 006)
- Any column on `sales_order` (explicitly forbidden — ADR-013)
