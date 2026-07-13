---
stage: test
bolt: 010-cart-lock-guard
created: 2026-07-13T09:40:00Z
---

## Test Report: cart-lock-guard (bolt 010)

### Summary

| Suite | Result |
|---|---|
| Unit (guard core) | **39/39, 70 assertions** — `CartLockGuardTest` 17, `BlockedAttemptActorTest` 8, `GuardCartItemsTest` 3, `GuardCouponsTest` 2, `GuardStorefrontCartTest` 7, `GuardCartItemQtyTest` 2 |
| Integration (guard + seams) | **14/14, 57 assertions** — `Test\Integration\Model\CartLockGuardTest` 8/34, `Test\Integration\Plugin\CartLockSeamsTest` 6/23 |
| PSR-12 | clean |

Commands (run inside ddev, per protocol):

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist \
    app/code/Vendor/SalesProposal/Test/Unit/Model/CartLockGuardTest.php   (…and siblings)
ddev exec "cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration/Model/CartLockGuardTest.php"
ddev exec "cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Integration/Plugin/CartLockSeamsTest.php"
```

### The invariants, per funnel — what each test class proves

**The decision itself** (`Test\Unit\Model\CartLockGuardTest`, mirrored against the real repository in
`Test\Integration\Model\CartLockGuardTest`):

- **Only `activated` locks.** Every other status — and no proposal at all — is mutable
  (`testOnlyActivatedLocks` across the full status vocabulary; integration
  `testAnActivatedProposalLocksItsQuote` / `testAnOrderedProposalDoesNotLock`). The `ordered` case is
  the release-with-the-transaction rule of ADR-015 §1, proven against a persisted proposal.
- **The materialization window stays open** — the guard does not fire between quote creation and
  activation (`testTheGuardDoesNotFireDuringTheMaterializationWindow`), so the materializer never
  trips over its own lock.
- **Query budget is the repository's, and only the repository's** (ADR-005): a zero id issues no
  query at all, an unlinked quote costs exactly one lookup and the second ask is free
  (`testAZeroIdIssuesNoLockQuery`, `testAnUnlinkedQuoteIsQueriedOnceThenCached` — asserted with the
  connection profiler, not assumed).
- **A block is one event and one audit line, exactly once**, with all five FR-15 fields on the JSON
  line (`testABlockIsOneEventAndOneAuditLine`); a guest block is **recorded as `who: "unknown"`, never
  refused** (`testAGuestBlockIsRecordedAsUnknown`, unit `testAGuestBlockIsRecordedNotRefused`); an
  unwritable audit file **does not stop the lock** — fail-soft on the log, fail-loud on the lock
  (`testAnUnwritableAuditFileDoesNotStopTheLock`, unit
  `testADispatchFailureIsSwallowedButTheLockStillThrows`).
- **The actor trust boundary holds in non-throwing mode** (`BlockedAttemptActorTest`): admin,
  integration and customer identities resolve to their typed pair; a null, zero or unknown-type
  context degrades to the explicit `{guest, 0}` pair — never an exception, never a fabricated id.

**API item funnel** — `CartItemRepositoryInterface` (`CartLockSeamsTest` +
`GuardCartItemsTest`):

- `save()` (add and update) refused on a locked cart, permitted on an ordinary one
  (`testApiItemAddIsBlockedOnALockedCartAndPermittedOnAnOrdinaryOne`).
- **The price-integrity case, the point of the whole unit**: a bare qty update — no `custom_price` in
  the payload, exactly what reaches core's `Quote\Item\Updater` wipe at `:87-88` — is refused
  *before core runs*, and the reloaded item still carries the negotiated 80.00 and qty 2
  (`testTheItemSeamPreventsTheCustomPriceWipe`).
- `deleteById()` refused; the item remains on the locked cart (`testApiItemDeleteIsBlockedOnALockedCart`).

**API coupon funnel** — `CouponManagementInterface` (`CartLockSeamsTest` + `GuardCouponsTest`):

- `set()` and `remove()` both refused on a locked cart — `remove()` even when no coupon is present,
  because the lock precedes core's own coupon-state check; an ordinary cart is left to core's own
  verdict, never a lock exception (`testCouponSetAndRemoveAreBlockedOnALockedCart`).

**Storefront funnel** — `Checkout\Model\Cart`, the door FR-7's original list forgot
(`CartLockSeamsTest` + `GuardStorefrontCartTest`):

- `addProduct`, `updateItem`, `removeItem` all refused on a locked cart through the real cart model
  (`testStorefrontCartMutationsAreBlockedOnALockedCart`); the plugin unit test covers all five
  plugged methods including `addProductsByIds` and `updateItems`.
- The residual `Cart\UpdateItemQty` controller sub-seam delegates to a real, blocking guard reading
  the real session quote (`testTheResidualQtyControllerSeamDelegatesToABlockingGuard`).

### The ddd-02 verification list, item by item

| # | Exit check | Evidence |
|---|---|---|
| 1 | Item save blocked / normal passes | `testApiItemAddIsBlockedOnALockedCartAndPermittedOnAnOrdinaryOne` |
| 2 | custom_price survives the refused qty update | `testTheItemSeamPreventsTheCustomPriceWipe` |
| 3 | Item delete blocked / item remains | `testApiItemDeleteIsBlockedOnALockedCart` |
| 4 | Coupon set + remove blocked, ordinary cart left to core | `testCouponSetAndRemoveAreBlockedOnALockedCart` |
| 5 | Storefront add/update/remove blocked | `testStorefrontCartMutationsAreBlockedOnALockedCart` |
| 6 | Residual qty controller | `testTheResidualQtyControllerSeamDelegatesToABlockingGuard` |
| 7 | `ordered` does not lock | `testAnOrderedProposalDoesNotLock` |
| 8 | Zero/unlinked query budget | `testAZeroIdIssuesNoLockQuery`, `testAnUnlinkedQuoteIsQueriedOnceThenCached` |
| 9 | Checkout completes on a locked cart | **Owned by bolt 011, story 004** — the bolt plan assigns the address-and-shipping story (scope-reversed by ADR-012 into exactly this regression test) to 011; delivered there as `LockedCheckoutCompletionTest` (see 011's ddd-03) |
| 10 | Block = one event + one FR-15 JSON line | `testABlockIsOneEventAndOneAuditLine` |
| 11 | Guest/CLI actor recorded, not refused | `testAGuestBlockIsRecordedAsUnknown` |
| 12 | Fail-soft on the log, fail-loud on the lock | `testAnUnwritableAuditFileDoesNotStopTheLock` |
| 13 | `@throws` compatibility + REST 409 | `ProposalLockedException` extends the `ProposalException` → `LocalizedException` family (`ProposalExceptionHierarchyTest`); `RenderProposalErrors::MAPPING` line 59 maps it to HTTP 409 and sits on the framework-wide `ErrorProcessor`, so core cart routes render it too (`RenderProposalErrorsTest`). The live-HTTP proof belongs to the Test/Api plane, which runs with the API suite, not this bolt's stages. |
| 14 | One decision point | grep audit: `assertMutable` is implemented once (`Model/CartLockGuard.php`) and called only by the four seam plugins; `STATUS_ACTIVATED` appears outside the guard only in the state machine and the materializer — lifecycle logic, not mutability decisions. Every plugin body is a single delegate call. |

### One observation from the run

A single execution of `Test\Integration\Model\CartLockGuardTest` reported one failure that two
immediate re-runs could not reproduce (8/8 both times, 34 assertions). The suite shares
`var/log/sales_proposal_audit.log` with every other suite running against the same sandbox; the
audit-line-counting test is exact-once by design, so a concurrent writer from a parallel track's run
is the plausible cause. Noted rather than "fixed": serializing suite runs is the coordinator's
protocol, and weakening the exactly-once assertion to tolerate foreign lines would gut the invariant
it exists to pin.

### Success criteria (bolt.md)

- [x] Item seam: locked throws / normal passes — **including the price-integrity case** (items 1–3)
- [x] Coupon set/remove blocked on a locked quote (item 4)
- [x] `ProposalLockedException` satisfies the plugged methods' declared `@throws` (item 13)
