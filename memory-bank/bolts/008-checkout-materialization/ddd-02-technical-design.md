---
stage: design
bolt: 008-checkout-materialization
created: 2026-07-13T08:15:00Z
---

## Technical Design: checkout-materialization, lifecycle completion (bolt 008)

Every claim about core below is verified against the installed 2.4.7 in `vendor/magento/`, with
`file:line`, per this project's rule that a claim about core is only as good as the line it points at.

### Architecture Pattern

**One new branch in the existing coordinator, one new collaborator, one observer.** No new module
surface, no schema change, no new events. The re-enable is a branch of `materialize()` — not a second
service — because the caller (bolt 009's `enable()`, bolt 013's controller) must not know whether a
proposal is being activated for the first time; FR-6 gives them one verb. The order closure is an
observer — not a plugin — because it *reacts* to a completed fact (ADR-007's dividing line) and must
never be able to fail the checkout that produced it.

### The core seams, with line references

**Where the observer hangs.** `Magento\Quote\Model\QuoteManagement::placeOrder()` dispatches
`checkout_submit_all_after` with `['order' => $order, 'quote' => $quote]`
(`vendor/magento/module-quote/Model/QuoteManagement.php:473`) — *after* `submit()` has returned, which
means after the order save transaction committed and after core deactivated the quote. Both storefront
one-page checkout and REST/GraphQL checkout funnel through `placeOrder()`, so one subscription covers
every plane this module cares about. Multishipping dispatches the same event with an `'orders'` ARRAY
(`vendor/magento/module-multishipping/Model/Checkout/Type/Multishipping.php:867`); the observer reads
both shapes defensively. `sales_order_place_after` was rejected: it fires inside `Order::place()`,
during the submit transaction, when the order may have no entity_id yet and a slow observer holds the
order tables' locks.

**Why the observer never throws.** By the time the event fires, payment is captured and the order row
is committed. An exception here would surface an error page over a *successful* purchase — the worst of
both worlds. So the whole body is wrapped: any failure (including the expected
`InvalidTransitionException` when an at-least-once event delivery replays against an already-`ordered`
proposal) is logged to the operational channel with a full context array and swallowed **deliberately
and documented** — this is the story's own resilience requirement ("throw only where failing the
transition is acceptable"), not a violation of the no-swallow rule: the exception is not re-wrapped, it
is terminally handled at the outermost boundary of a fire-and-forget reaction, with the cause preserved
in the log context. Recovery for the (never-observed-in-tests) genuine failure case is operational: the
log line carries proposal, order and quote ids.

**The switch path.** `CartRepositoryInterface::getActiveForCustomer()`
(`vendor/magento/module-quote/Api/CartRepositoryInterface.php:64`) finds the cart to deactivate
(`NoSuchEntityException` ⇒ nothing to deactivate, `QuoteRepository.php:194-196`); `setIsActive(false)`
+ `save()`, then `setIsActive(true)` + `save()` on the materialized quote — the same primitive core
itself uses in `QuoteManagement::assignCustomer` (`QuoteManagement.php:339-340`). Both saves run inside
one `ResourceConnection` transaction owned by the materializer, so an interleaved failure cannot leave
the customer cartless. `CartRepository::save()` re-collects totals (`SaveHandler.php:146`); on a linked,
locked cart this reproduces the verified numbers (fee collector sees the linkage — request-cached,
ADR-005; salesrule exclusion holds — bolt 006), and the integration test asserts identical
`base_subtotal`, fee segment and item custom prices after the switch rather than trusting the argument.

**The already-active no-op.** If the materialized quote *is* the active cart, `switchTo()` returns
before touching anything — no deactivation churn, no save, no totals collect. Story 004's "pure no-op
success" is literal.

**The gone-cart detection.** `CartRepositoryInterface::get($quoteId)` throws `NoSuchEntityException`
when `CleanExpiredQuotes` has removed the row — caught and translated to the re-materialize path. A
null `materialized_quote_id` on an `activated` proposal (impossible by construction, since the state
machine only activates after the link is saved — but defensive) takes the same path: rebuild and
relink, converging the anomaly instead of dying on it.

**The re-materialize path** is bolt 007's transaction minus the transition:
`QuoteBuilder::buildFor()` → relink + `ProposalRepository::save()` (which purges the stale negative
`getByQuoteId` answer for the *new* id) → `TotalVerifier::verify()` → commit. No status write: the
proposal is already `activated`, and ADR-008 forbids pretending otherwise. Pre-flight is
`assertCanRematerialize()` — gates 3–5 only (currency `Store.php:835` via snapshot comparison,
tax-exclusive `Tax\Model\Config::priceIncludesTax` `Config.php:169`, MSI salability) — because status
and expiry are first-activation questions (ADR-009: `ExpiryChecker::isExpired()` is true only while
`open`; an accepted offer does not lapse out of its own cart).

**Rollback hygiene, extended.** Bolt 007's `onRollback()` nulled the in-memory linkage. On a failed
re-materialization the DB row still holds the OLD (dangling) quote id after rollback, so nulling would
desynchronize the other way. The hook now restores the exact pre-attempt value and invalidates the
NEW quote id from the identity map (`ProposalRepository::invalidate()`), leaving memory and database in
agreement in both paths.

**The closing transition.** `StateMachine::transition($proposal, STATUS_ORDERED, $context)` — the
matrix already allows `activated → ordered` (`StateMachine.php:49`), `stamp()` writes
`order_id` from `$context->getOrderId()` (`StateMachine.php:181-183`), and the dispatch carries
`ProposalOrderedPayload` with quote and order ids (`StateMachine.php:217-224`). The observer adds
nothing to this machinery; it only finally supplies the context. Actor:
`TransitionContext::customer($proposal->getCustomerId(), [META_ORDER_ID => $order->getEntityId()])` —
the proposal's customer, always present, the identity the lock guard admitted to checkout (ADR-010's
named-entry-point pattern; the observer has no trustworthy `UserContextInterface` of its own).

### Class inventory

| Class | Change | Responsibility |
|---|---|---|
| `Model/Materializer/ProposalMaterializer` | modified | the `activated` branch: switch / re-materialize routing, both transactions, extended rollback hygiene |
| `Model/Materializer/CartSwitcher` | new | deactivate-kept + activate; the one home of "which cart is active" |
| `Model/Materializer/ActivationPreflight` | modified | `assertCanRematerialize()` = gates 3–5, audited refusals |
| `Model/Materializer/QuoteBuilder` | modified | delegates its private deactivation to `CartSwitcher` (one implementation) |
| `Observer/OrderPlacedObserver` | new | resolve proposal by quote id, close via state machine, never throw |
| `etc/events.xml` | modified | one `<event name="checkout_submit_all_after">` block |

### Sequence: the branch (in the coordinator)

```php
// materialize(int $proposalId): CartInterface — signature unchanged (ADR-003)
$proposal = $this->proposalRepository->get($proposalId);
if ($proposal->getStatus() === ProposalInterface::STATUS_ACTIVATED) {
    $quote = $this->loadMaterializedQuote($proposal);          // null when gone (ADR-013)
    return $quote !== null
        ? $this->switchBack($proposal, $quote)                 // transaction: CartSwitcher::switchTo
        : $this->rematerialize($proposal);                     // gates 3–5, build→relink→verify
}
// … bolt-007 first-activation path, unchanged …
```

Cyclomatic complexity stays under the bar: `materialize()` routes, the three private methods each do
one thing, `CartSwitcher` is ~40 lines.

### Error vocabulary

No new codes. The re-materialize path reuses the bolt-007 refusals (`currency_mismatch`,
`tax_inclusive_not_supported`, `sku_not_salable`, `total_mismatch`, `materialization_failed`); the
switch path can only fail infrastructurally (`materialization_failed`, cause chained). The observer
maps nothing — it logs.

### Security

- The observer trusts only committed facts: the order row and the indexed linkage. Nothing
  client-supplied reaches it.
- Re-enable performs no ownership check of its own — ownership is the enable endpoint's job (bolt 009,
  `OwnershipValidator`), and the materializer keeps trusting that boundary exactly as bolt 007 did.
- The re-activated cart is locked the moment it is active again: the lock is derived from the
  proposal's `activated` status (ADR-015), not from anything this bolt sets or could forget to set.

### NFR / performance

- Ordinary checkout pays **one indexed query** (`getByQuoteId`, negative-cached per request) — the
  fast-exit the story demands.
- The switch path costs two quote saves inside one transaction; the no-op path costs zero writes.
- Re-materialization costs exactly one first materialization.

### Verification list (Stage 5 exit checks)

Integration (new `ReEnableTest`, `OrderPlacedObserverTest` beside the bolt-007 class):

1. **Double-enable creates no second quote** (story 004 AC3): materialize, then materialize again —
   same quote id returned, one quote row for the customer, `materialized_quote_id` unchanged, status
   still `activated`, exactly ONE `salesproposal_activated` payload observed across both calls.
2. **Deterministic switch** (AC2): after activation, a regular cart becomes the active cart; re-enable
   deactivates it (kept, `is_active=0`) and re-activates the materialized quote.
3. **No-op when already active** (edge): second enable with the materialized cart already active
   changes nothing and succeeds.
4. **Money untouched by the switch** (AC5): item custom prices, `base_subtotal`, fee segment and
   `base_grand_total` byte-identical before/after the switch.
5. **Gone cart ⇒ re-materialize + relink** (corrected AC, ADR-013): delete the materialized quote the
   way the cron would; re-enable builds a fresh quote, `materialized_quote_id` points at it, the
   ADR-012 equality verifies, status still `activated`, no activation event fired.
6. **Order closes the lifecycle** (story 005 AC1/AC2): real checkout on a materialized quote
   (`CartManagementInterface::placeOrder` with checkmo + flatrate) — proposal `ordered`, `order_id`
   set, one `salesproposal_ordered` payload with the order id, order `base_subtotal + fees ==
   proposal.grand_total`, `base_grand_total` = that + shipping (+ tax where configured).
7. **The lock releases naturally** (AC3): after placement the quote is inactive and
   `CartLockGuardInterface::assertMutable()` no longer refuses it — no unlock code exists to test.
8. Unit: observer no-ops for unlinked quotes (repository asked once, machine never), reads both event
   shapes, never rethrows (anomaly logged with context); switcher no-op/deactivate/activate matrix;
   materializer routing (activated+cart ⇒ switch, activated+gone ⇒ rematerialize with gates 3–5 and no
   transition, open ⇒ bolt-007 path untouched); preflight `assertCanRematerialize` skips gates 1–2.
9. PHPCS PSR-12 green; whole-module unit + integration suites green.
