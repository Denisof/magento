---
stage: model
bolt: 008-checkout-materialization
created: 2026-07-13T08:05:00Z
---

## Static Model: checkout-materialization, lifecycle completion (bolt 008)

Bolt 007 built the one-way door: `open → activated`, a verified cart or zero trace. This bolt makes the
door safe to walk through twice and gives the corridor an exit. Two stories, two seams bolt 007
deliberately left clean:

- **004 idempotent re-enable** — `materialize()` on an already-`activated` proposal converges instead of
  refusing: the existing materialized cart is switched back to being the customer's active cart, or —
  when Magento's own quote cleanup has deleted it — a fresh cart is re-materialized and relinked.
- **005 order-placed observer** — the moment an order is placed from a materialized quote, the proposal
  moves `activated → ordered` through the state machine, records `order_id`, and the lock (derived from
  `activated`, ADR-015) releases with no unlock step, because there is nothing to unlock.

### Prior decisions in force (read before changing anything here)

- **ADR-008** — self-transitions are illegal, and *idempotency belongs to the service layer*. The ADR
  names this exact bolt: "FR-6's idempotent re-enable is handled by the materializer ('already
  activated ⇒ switch the cart back'), not by the machine pretending." So the re-enable path never calls
  `StateMachine::transition()` — there is no `activated → activated` edge, and no event may pretend a
  transition happened.
- **ADR-013** — links are plain indexed columns, and **the cart may be GONE**:
  `Magento\Sales\Cron\CleanExpiredQuotes` deletes quotes on a schedule, so "the cart is still there" is
  not an assumption the re-enable flow may make. The story's CORRECTED acceptance criteria (2026-07-12)
  supersede its original edge-case table on exactly this point: a missing linked quote is
  **re-materialized and relinked**, not reported as a data anomaly.
- **ADR-009** — expiry is decided by `ExpiryChecker`, and the predicate is true **only while the
  proposal is `open`**. An `activated` proposal is an *accepted* offer: acceptance happened before the
  deadline, and the deadline has done its work. Re-enable therefore does NOT re-check expiry — the
  story's original edge-case row suggesting otherwise predates the corrected ACs, and re-checking would
  make an accepted agreement silently lapse out of its own cart. (The state machine's expiry backstop
  only ever guarded *activation*, deliberately.)
- **ADR-012** — the negotiated money is `base_subtotal + fees`, verified in base currency. The
  re-materialize path re-runs the full verification; the switch path runs none, because the cart it
  reactivates was verified when it was built and has been immutable (bolt 010's guard) ever since.
- **ADR-010** — the actor is resolved, never passed. The observer is the one caller with no
  `UserContextInterface` worth trusting (checkout fires it in whatever context placed the order), so it
  attributes the closure to the proposal's own customer — the only person the guard allows to check the
  locked cart out — via `TransitionContext::customer()`, the same named-entry-point pattern the cron
  uses with `TransitionContext::system('cron')`.
- **ADR-007 (as amended)** — events after commit. `checkout_submit_all_after` is dispatched by core
  *after* the order transaction has committed (`QuoteManagement.php:473`), so the observer's transition
  — a nested save of its own — fires `salesproposal_ordered` after both commits. No new deviation.
- **ADR-005** — the `getByQuoteId()` lookup the observer makes is the identity-mapped, negative-cached
  one; an ordinary order pays one indexed query, a re-read pays nothing.

### The shape of the two operations

```text
materialize(proposalId):                          # the bolt-007 signature, unchanged (ADR-003)
    proposal ← repository.get(proposalId)
    if proposal.status == activated:              # ← the branch this bolt adds
        quote ← cartRepository.get(proposal.materialized_quote_id)   # miss ⇒ null
        if quote exists:
            ── SWITCH (story 004, transaction) ──
            no-op if it is already the active cart
            else: deactivate the current active cart (kept), quote.is_active ← 1, save
            return quote                          # no preflight, no verify, no transition, no event
        else:
            ── RE-MATERIALIZE (story 004 corrected AC, ADR-013) ──
            preflight gates 3–5 only               # currency, tax-exclusive, salability
            transaction: build → relink materialized_quote_id → verify → commit
            return quote                          # status stays activated; no transition, no event
    else:
        (bolt-007 path, byte-for-byte: preflight gates 1–5, build, link, verify, transition)

on checkout_submit_all_after(order, quote):       # story 005
    proposal ← repository.getByQuoteId(order.quote_id)
    if none: return                               # fast exit — nearly every order in the store
    stateMachine.transition(proposal, ORDERED,
        TransitionContext::customer(proposal.customer_id, {order_id: order.entity_id}))
                                                  # machine stamps order_id, saves, dispatches
    any failure: logged with full context, never rethrown — the order already exists
```

### Entities

- **ProposalMaterializer** (existing coordinator) — gains the `activated` branch. Its contract sentence
  grows one clause: *builds a verified locked cart, converges an already-activated one, or leaves zero
  trace*. Still the only owner of the transaction boundary.
- **CartSwitcher** (new, `Model/Materializer/CartSwitcher`) — the single home of the deactivate-kept /
  activate move. Story 004's switch path uses it to make the materialized quote the active cart;
  `QuoteBuilder` delegates its existing deactivation to it, so "how a cart stops being active" has one
  implementation, not two. Service contracts only (`CartRepositoryInterface`), no direct SQL.
- **OrderPlacedObserver** (new, `Observer/OrderPlacedObserver`) — reads the order(s) defensively off
  the event (`order` from `QuoteManagement.php:473`, `orders` from `Multishipping.php:867`), resolves
  the proposal by quote id, delegates the close to the state machine. It never writes a status field,
  never dispatches a lifecycle event itself, and never throws into a completed checkout.
- **Proposal** (unchanged) — this bolt writes `order_id` onto it, but only through the state machine's
  existing `stamp()` (`activated → ordered` reads `context.getOrderId()`), and `materialized_quote_id`
  on the re-materialize path, through the repository, exactly as first activation does.

### Value Objects

- **TransitionContext::customer(customerId, {order_id})** (existing) — the closure's actor. The
  proposal's own `customer_id` rather than the order's: always present, and it is the identity the
  cart lock guard admitted to checkout in the first place.
- **The active-cart invariant** (conceptual): at any moment the customer has at most one active cart,
  and after a re-enable it is deterministically the enabled proposal's materialized cart. Repeated and
  interleaved enables converge on the same state (story 004's determinism NFR).

### Domain Events

- **salesproposal_ordered** (existing, bolt 003) — dispatched by the state machine on
  `activated → ordered`, carrying `ProposalOrderedPayload(proposalId, actorType, actorId, occurredAt,
  quoteId, orderId)`. The audit observer already subscribes; the JSON line is free.
- **Re-enable dispatches NO event — a recorded decision, not an omission.** The story is explicit ("no
  duplicate activation event fires") and ADR-008 explains why: an event for a state change that never
  happened is the audit trail lying. A cart-activation switch changes *which cart is active*, not any
  fact the proposal aggregate records. The switch and the re-materialization are written to the
  **operational** log (info and warning respectively — a vanished cart is worth noticing) with full
  context; the audit trail stays a record of domain state changes and blocked attempts only. If a
  future compliance requirement wants re-enables in the audit file, that is a new event type and a
  one-block events.xml change, not a repurposed activation event.
- The observer's failure path dispatches nothing and rolls back nothing: the order is real, the anomaly
  is logged (`InvalidTransitionException` on a duplicate event delivery is expected noise of an
  at-least-once world — the first delivery won, the proposal is `ordered`, the log says so).

### Domain Services

**`ProposalMaterializer`** — branch added; collaborators gained: `CartSwitcher`,
`CartRepositoryInterface` (to load the linked quote). Rollback hygiene extended: a failed
re-materialization restores the proposal's ORIGINAL (dangling) linkage in memory and invalidates the
new quote id from the identity map, so the object never claims a link the database does not hold.

**`ActivationPreflight`** — gains `assertCanRematerialize()`: gates 3–5 (currency snapshot,
tax-exclusive store, MSI salability), each still audited as a blocked attempt on refusal. Gates 1–2
(status, expiry) are first-activation questions and do not apply — the status *is* `activated`, and
expiry is decided only for `open` (ADR-009, above). One decision home, two entry points, no copies.

**`CartSwitcher`** — `switchTo(CartInterface $quote, int $customerId): void` (no-op when already
active; otherwise deactivate-kept then activate) and `deactivateCurrent(int $customerId): void` (the
move `QuoteBuilder` previously owned privately). The `CartRepository::save()` it calls re-collects
totals (`SaveHandler.php:146`) — harmless by construction on the switch path, because the linkage is in
place, the fee collector reproduces the same segment, and the salesrule exclusion holds; the
integration test asserts byte-identical money anyway rather than trusting this paragraph.

**`StateMachine`** (untouched) — `activated → ordered` already validates, stamps `order_id`, saves and
dispatches. This bolt only finally calls it.

### Repository Interfaces

No new repository, no schema change. Used: `ProposalRepositoryInterface::{get, getByQuoteId, save}`,
`CartRepositoryInterface::{get, getActiveForCustomer, save}`. `sales_proposal.order_id` and its index
exist since bolt 002.

### Ubiquitous Language

- **Re-enable**: calling enable on a proposal that is already `activated`. Converges; never duplicates.
- **Switch**: making the existing materialized cart the active cart again. A cart-activation concern,
  not a lifecycle transition.
- **Re-materialize**: rebuilding a vanished materialized cart for a still-`activated` proposal —
  the full build + verify, minus the transition.
- **Close**: `activated → ordered` on order placement. The lifecycle's only exit that isn't a refusal.
- **The lock releases naturally**: nothing unlocks a cart. The proposal leaves `activated`, and the
  guard — which derives the lock from `activated` (ADR-015) — simply stops finding a reason to refuse.

### Story Coverage

- ✅ **004-idempotent-re-enable**: the `activated` branch — switch path (`CartSwitcher`, no-op when
  already active, deterministic single active cart, prices/fees untouched), re-materialize path
  (ADR-013 corrected AC: rebuild, relink, re-verify, no transition), double-enable convergence, no
  state-machine involvement, no duplicate event.
- ✅ **005-order-placed-observer**: `OrderPlacedObserver` on `checkout_submit_all_after`, fast no-op for
  unlinked quotes, `activated → ordered` exclusively via the state machine (stamps `order_id`,
  dispatches `salesproposal_ordered` exactly once, audited), resilient failure posture, totals-match
  integration proof. The story's added ACs (order extension attributes, batch loading, ordered-delete
  refusal) were shipped by `Plugin/Order/AttachProposal` and the repository delete rule in earlier
  bolts and are re-verified by their existing tests, not re-implemented here.

### Deliberately NOT in this bolt

- The REST enable endpoint (bolt 009) — it calls `materialize()` and inherits both paths.
- Guard seams for the re-activated cart (bolts 010/011 own enforcement; the lock derives from
  `activated`, so a re-enabled cart is locked without this bolt lifting a finger).
- Credit memo / cancellation reopening a proposal — the lifecycle ends at `ordered` (story 005 out of
  scope; `ordered` allows no exit in the matrix).
- Multishipping end-to-end coverage — the observer reads the `orders` array shape defensively, but
  Multishipping is documented out of scope intent-wide.
