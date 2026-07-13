---
stage: test
bolt: 011-cart-lock-guard
created: 2026-07-13T12:30:00Z
---

## Test Report: cart-lock-guard, the remaining planes (bolt 011)

### Summary

| Suite | Result |
|---|---|
| Unit (full module) | **461/461, 1130 assertions** (SalesProposal) + **8/8, 14 assertions** (SalesProposalApi) — includes the 18 new bolt-011 tests: `GuardCartMergeTest` 3, `GuardCustomerCartTest` 9, `SkipMergeIntoLockedQuoteTest` 6, plus 4 new operation rows in `CartLockGuardTest`'s message table |
| Integration (full module) | **149/149, 888 assertions** — includes the 12 new bolt-011 tests: `LoginMergeGuardTest` 6/47, `AdminOrderCreateSeamTest` 5/26, `LockedCheckoutCompletionTest` 1/14 |
| PSR-12 | clean (`vendor/bin/phpcs --standard=PSR12` over both modules, no output) |
| `setup:di:compile` | clean ("Generated code and dependency injection configuration successfully.") |

Commands (inside ddev, per protocol):

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposal/Test/Unit
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposalApi/Test/Unit
ddev exec "cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration"
```

### The invariants, per story

**Story 005 — login merge** (`LoginMergeGuardTest`, `GuardCartMergeTest`,
`SkipMergeIntoLockedQuoteTest`):

- **The real login flow never merges a guest cart into a locked quote.** `customer_login` →
  `loadCustomerQuote()` → the skip observer, end to end: the locked quote's line is still qty 2 at
  the negotiated 80.00, the session lands on the locked quote, the login does not error, and the
  skipped merge is exactly one audited `cart_merge` block whose actor is the just-logged-in customer
  (`testLoginNeverMergesAGuestCartIntoALockedQuote`). Both carts deliberately share one SKU: core's
  merge sums quantities, so "did the merge happen" is one number — 2 survived, 5 would have meant
  leakage.
- **The guest cart's disposition is pinned, not assumed**: detached — never merged, and never
  destroyed by us; invoked the way the login flow invokes it, the guest cart still exists intact and
  is simply no longer the session quote
  (`testTheGuestCartIsDetachedIntactNotMergedAndNotDestroyedByUs`).
- **The observer is invisible to the ordinary shop**: an unlocked saved quote still merges exactly as
  stock Magento — guest qty 3 folds into saved qty 1 giving 4
  (`testAnUnlockedSavedQuoteStillMergesExactlyAsStockMagento`); an empty guest cart at login on a
  locked quote errors nothing (`testAnEmptyGuestCartOnALockedQuoteLoginSucceeds`).
- **The plugin backstops every programmatic caller**: `merge()` with a locked TARGET throws
  `ProposalLockedException` through the real interceptor and the locked quote is unchanged
  (`testAProgrammaticMergeIntoALockedQuoteThrows`); a locked SOURCE does not block, and the source is
  proven unchanged after the merge rather than assumed
  (`testALockedSourceMergesIntoAnUnlockedTargetAndSurvivesUnchanged`). The unit tests pin the plugin
  guards the target's id, never the source's, and the observer's whole decision table — including
  that an infrastructure error propagates while only the lock's exception FORM becomes flow control.

**Story 006 — admin order create** (`AdminOrderCreateSeamTest`, `GuardCustomerCartTest`):

- **All three sidebar verbs are refused on a locked customer cart** through the real
  `AdminOrder\Create` interceptor: remove-from-cart, empty-cart, move-into-cart — each leaves the
  locked cart byte-identical (`testRemovingFromALockedCustomerCartIsRefusedAndAuditedAsTheAdmin`,
  `testEmptyingALockedCustomerCartIsRefused`, `testMovingAnItemIntoALockedCustomerCartIsRefused`).
- **The block carries the ADMIN actor through the unchanged pipeline** — `who: admin:7`,
  `result: blocked`, operation from the fixed enum, one line (the first test above). No admin-only
  logging path exists; `BlockedAttemptActor` needed no change (it already mapped
  `USER_TYPE_ADMIN`, and adminhtml registers `AdminSessionUserContext` into the composite).
- **No over-block**: the same removal on an UNLOCKED customer cart actually removes
  (`testAnUnlockedCustomerCartBehavesExactlyAsStock`), and ordering FOR the customer stays fully
  possible — pulling the locked cart's line into the admin order succeeds, the working quote gains
  it, and the locked cart keeps it (`testPullingLockedCartItemsIntoTheOrderIsNotBlocked`): the pull
  degrades to a copy, exactly the offer/transaction split. The unit tests pin the routing half: only
  the `cart` destination/source and the `empty_customer_cart` flag ever reach the guard; order,
  wishlist and flagless sidebar data never do.

**Story 004 — checkout completion, scope reversed by ADR-012** (`LockedCheckoutCompletionTest`):

- **The whole checkout succeeds on a locked quote**: `ShippingInformationManagementInterface::
  saveAddressInformation` (address + carrier), `BillingAddressManagementInterface::assign`,
  `PaymentMethodManagementInterface::set`, `CartManagementInterface::placeOrder` — and after every
  single step the item still carries `custom_price` 80.00 and qty 2, reloaded past every cache. The
  placed order's line carries the negotiated base price and quantity. This is the tripwire that
  keeps the address/payment seams out of the guard: re-blocking them fails this test before it
  strands a customer. It also pays bolt 010's deferred verification item 9.

### The ddd-02 verification list, item by item

| # | Exit check | Evidence |
|---|---|---|
| 1 | Locked login: no merge, intact quote, audited | `testLoginNeverMergesAGuestCartIntoALockedQuote` |
| 2 | Unlocked login: stock merge untouched | `testAnUnlockedSavedQuoteStillMergesExactlyAsStockMagento` |
| 3 | Empty guest / no saved quote: no error, no false block | `testAnEmptyGuestCartOnALockedQuoteLoginSucceeds`; observer unit table (`testNoGuestQuoteMeansNothingToDo`, `testNoSavedQuoteMeansTheGuardIsNeverAsked`) |
| 4 | Programmatic merge: locked target throws, locked source passes unchanged | `testAProgrammaticMergeIntoALockedQuoteThrows`, `testALockedSourceMergesIntoAnUnlockedTargetAndSurvivesUnchanged` |
| 5 | Admin verbs blocked on locked / stock on unlocked | the three refusal tests + `testAnUnlockedCustomerCartBehavesExactlyAsStock` |
| 6 | Admin ordering for the customer still works; pull degrades to copy | `testPullingLockedCartItemsIntoTheOrderIsNotBlocked` (the submit-time transferred-item removal funnels into the guarded `removeItem(…, 'cart')` inside core's own catch-and-log, `Create.php:2107` — delegation pinned in unit) |
| 7 | Admin block audited with admin actor | `testRemovingFromALockedCustomerCartIsRefusedAndAuditedAsTheAdmin` |
| 8 | Checkout completes, price intact per step | `LockedCheckoutCompletionTest` |
| 9 | One decision point, PHPCS, suites, compile | grep audit: `assertMutable` still implemented once and called only by the six plugins + one observer; no new class compares a proposal status; PSR-12 clean; both suites green; `setup:di:compile` clean |

### Two findings worth keeping

**The compiled-DI trap.** The workspace had been `setup:di:compile`d earlier in the day, and both the
main app and the integration framework consume `generated/metadata` when it exists — so the new
`Quote::merge` and `AdminOrder\Create` plugins were silently ABSENT from the compiled plugin lists
(and the pre-compiled `Quote\Interceptor` had no `merge()` override at all) until the tree was
recompiled. Symptom to remember: the plugin class exists, the di.xml entry exists, unit tests pass —
and `PluginList::getNext()` returns null. Remedy: re-run `setup:di:compile` (done; clean), and clear
the integration sandbox's `var/cache` + generated interceptors for the newly plugged types.

**The customer-assignment trap, pinned in the test helpers.** A quote re-derives `customer_id` from
its customer data object on save: a bare `setCustomerId(1)` persists NULL, and `getForCustomer()` /
`getCustomerCart()` then find nothing — which silently turns a "login merges into the locked quote"
test into a test of nothing. Both integration helpers assign through `assignCustomer()` with the
real customer entity and say why in a comment.

### Success criteria (bolt.md)

- [x] Per-seam integration tests: locked throws / normal passes (items 1–5)
- [x] Login-merge test: guest cart + locked customer quote → no merge, audited block (item 1)
- [x] Checkout completes on a locked quote — payment path never intercepted (item 8)
