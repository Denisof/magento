---
stage: test
bolt: 015-proposal-domain
created: 2026-07-12T18:30:00Z
---

## Test Report: linkage integrity (bolt 015)

### Summary

| Suite | Result |
|---|---|
| Unit | **305/305** (297 SalesProposal + 8 Api) |
| Integration | **94/94** |
| API functional | **33/33** |
| PSR-12 / di:compile / setup:upgrade | green |

**432 tests.** No column was added to any core table; no foreign key into one.

### What this bolt fixed

**1. `order_id` had no index.** Every order → proposal lookup was a full table scan of every proposal
ever written. `SALES_PROPOSAL_ORDER_ID` added; `getByOrderId()` implemented with the same
request-cached, negative-cached identity map as `getByQuoteId()` — most orders in a store were never
negotiated, so the negative answer is the one that has to be cheap.

**2. The delete rule — and its security half.** A proposal that produced an order is **refused**
(the order's total carries a fee only the proposal explains). A proposal without an order is deleted
**together with its cart**: the guard decides lock state by asking `getByQuoteId()`, so deleting an
activated proposal alone would leave the cart **unlocked**, and one qty change then makes core's
`Quote\Item\Updater` wipe `custom_price`. **A single delete call would have dropped the negotiated
prices out of a live cart.** Proven against the real `quote` table, not a mock.

Deliberately asymmetric: Magento may delete the *quote* whenever it likes (`CleanExpiredQuotes` runs
on a schedule), and a proposal holding a dead link is harmless — so that case is not an error, and it
is tested.

**3. The order can name its offer** — `extension_attributes.sales_proposal_id` / `.sales_proposal`,
batch-loaded so a 50-order page costs **one** proposal query. No column on `sales_order`.

### A production bug the tests found

The EXPLAIN test failed with `key=PRIMARY`, and it was right to. The sweep's
`ORDER BY entity_id` left the sort **unserved by the index**, so MySQL answered by walking the primary
key through every proposal ever written to find the handful that had expired.

Measured on 2,000 rows (5% open), with fresh statistics:

| sweep query | plan |
|---|---|
| `ORDER BY entity_id` (old) | range on the index, **`Using filesort`** |
| `ORDER BY expires_at` (new) | range on the index, **no filesort** |

Sorting by `expires_at` lets `(status, expires_at)` serve the `WHERE` *and* the `ORDER BY` — and
"oldest expiry first" is the more meaningful order for a sweep anyway. Under adverse statistics the
old plan abandoned the index entirely, which is exactly what the test caught.

*(An `ANALYZE TABLE` in the test was tried first and rejected: it implicitly commits, which breaks the
framework's `@magentoDbIsolation` transaction. The fix belonged in production code, not the test.)*

### Process note

This bolt exists because the defects were found while designing **bolt 006**, whose stories cover the
fee collector, fee tax and SalesRule exclusion — none of this. Shipping it there would have put code
in a bolt no story asked for, and quietly grown the acceptance criteria of a story already marked
complete in a completed bolt. So it was replanned: a new story (`010-linkage-integrity`) in the unit
that owns the aggregate, and a new bolt to execute it. **Bolt 006 resumes at Stage 3 with its scope
intact.**

### Verdict

Bolt 015 complete. The links are indexed, the reverse lookup is cheap, an ordered proposal is history,
and a deleted proposal cannot leave an unlocked cart full of negotiated prices behind it.
