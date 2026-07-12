---
stage: model
bolt: 010-cart-lock-guard
created: 2026-07-12T23:15:00Z
---

## Static Model: cart-lock-guard (bolt 010)

One sentence carries this whole unit: **a materialized quote may be paid for, but not re-negotiated.**
The guard is the single place that decides which of those a given operation is, and the failure mode
it is built against is not a wrong decision — it is a *forgotten door*. A quote is mutable through a
dozen core seams; miss one and the negotiated prices leak out of it, most quietly through core's
`Quote\Item\Updater`, which drops `custom_price` the instant a quantity moves without a price in the
same payload (`Model/Quote/Item/Updater.php:87-88`: `elseif ($item->hasData('custom_price')) { unset… }`).

This bolt ships the decision service, its two named API-plane seams (items/qty, coupons), the
storefront cart-item seam that FR-7's list silently omits, and the observability that makes every
refusal a compliance record. Bolt 011 adds the remaining planes (addresses/shipping, login merge,
admin order-create).

### The one rule, and where it comes from (ADR-012)

Immutability is about the **offer**, not the **transaction**. ADR-012 corrected FR-7's original seam
list, and that correction is the spine of this design:

| The guard **blocks** — it changes the offer | The guard **allows** — it completes the purchase |
|---|---|
| add / update / remove an item, change a qty | enter a shipping address, choose a carrier |
| set / remove a coupon | assign a billing address |
| (bolt 011) merge a guest cart into a locked one | pay / place the order |
| (bolt 011) admin edits a customer's locked cart | |

Nothing an allowed operation touches can reach a negotiated price: item prices are pinned by
`setCustomPrice()` and defended by the item seam below, and an address moves only tax (statutory) and
carriage (chosen by the customer) — both of which sit outside the proposal's `grand_total` *by
definition* (ADR-012, FR-6). A locked cart whose owner cannot pay for it is not immutable; it is
broken, and the FR-7 acceptance criteria demand a test that a customer **can** check out on a locked
cart. "Stricter" is not a synonym for "safer": re-adding the address seams would be the stricter-
sounding option and the wrong one.

### Prior decisions in force

- **ADR-005** — the repository's request-scope identity map is the *whole* caching strategy. The guard
  asks `getByQuoteId()` and gets a request-cached answer whose **negative is cached too**. Every
  ordinary cart in the shop — the overwhelming majority — pays exactly one indexed query per request,
  and none on repeat. The guard adds **no cache of its own** (see the "no second cache" decision in
  ddd-02); adding one would be a second invalidation problem whose failure mode is a stale lock.
- **ADR-010** — identity is resolved in one trust-boundary class from `UserContextInterface`, never
  passed in. But that class *refuses* an unresolvable identity, and the block audit must *record* a
  guest/unknown actor rather than refuse it. ADR-010's own "Read when" anticipated this: "building the
  guard's blocked-attempt actor (unit 004)". The guard needs a **non-throwing** actor resolution — a
  design point, detailed in ddd-02.
- **ADR-012** — the offer/transaction rule above; the reason the address seams are *not* here.
- **ADR-013** — the guard decides lock state by asking `getByQuoteId()`, which is precisely why a
  deleted proposal must take its cart with it: the repository already cascades that delete, so there
  is never a locked cart with no offer behind it, and never an *un*locked materialized cart. The guard
  relies on that invariant and does not re-check it.

### Entities

This unit **owns no entity and no table**. It reads one aggregate through one method.

- **Proposal** (read-only here; owned by unit 001): the guard reads `getStatus()` and
  `getEntityId()` off the proposal returned by `ProposalRepositoryInterface::getByQuoteId(int)`.
  It never writes it. Lock state is *derived*, never stored — there is no `is_locked` flag on the
  quote, by design (ADR-013): a flag can drift from the aggregate that owns the truth, and a lookup
  cannot.

- **Quote** (core, read-only): identified to the guard by its **integer id only**. The lock decision
  needs nothing else off the quote — the id is the key into `getByQuoteId()`. (This drives the
  interface-signature decision in ddd-02: the guard takes `int $quoteId`, not `CartInterface`, so the
  id-only seams — `CouponManagement::set($cartId)`, `deleteById($cartId, …)` — need not load a whole
  quote just to read its id.)

### Value Objects

- **Lock decision** — implicit, not a class: the boolean answer to "is this quote a *live locked
  cart*?" It is `true` **iff** `getByQuoteId($quoteId)` returns a proposal whose status is
  `activated`. It is a value derived on every call, cached only at the query layer (ADR-005), never
  materialized as state on the guard.

- **Operation** — a closed vocabulary of seam names (`cart_item_save`, `cart_item_delete`,
  `coupon_set`, `coupon_remove`, `storefront_add`, `storefront_update`, `storefront_remove`). It is a
  **fixed enum defined by the guard, never raw request input** (story 003 security AC): the operation
  string lands in the compliance audit log, and an unbounded attacker-controlled field in a compliance
  log is wrong even when the formatter escapes it. Each seam passes its own constant; the guard turns
  the constant into the actionable message and the audit "what".

### Aggregates

None owned. The guard is a *domain service that reads across the Proposal aggregate boundary* through
the aggregate's only door, the repository — the same door the fee collector and the materializer use.

### Domain Events

- **`salesproposal_modification_blocked`** (already defined, bolt 003 —
  `Model/Event/ProposalModificationBlockedPayload.php`). Trigger: the guard decides to refuse.
  Payload (typed, no raw arrays, FR-14): `proposal_id`, `actor_type`, `actor_id`, `occurred_at`,
  `quote_id`, `operation`. Dispatched **at the guard's single choke point**, immediately before the
  `ProposalLockedException` is thrown — never per-plugin. That placement is what makes "exactly once
  per block" *structural* rather than a thing each of the six-plus plugins must remember: one refusal,
  one dispatch, one throw that ends the operation. A seam added in bolt 011, or next year, inherits the
  guarantee for free because it dispatches nothing itself.

  The existing `AuditTrailObserver` is already subscribed to this event in `etc/events.xml:28`, and
  `AuditRecordBuilder` already maps it to a `result: blocked` JSON line with all five FR-15 fields
  (who / what / when / ip / result). **Bolt 010 wires the dispatch; it reuses the entire audit stack
  unchanged.**

### Domain Services

**`CartLockGuard implements CartLockGuardInterface`** — the sole lock-decision point.

`assertMutable(int $quoteId, string $operation): void` does exactly this, and nothing a caller can
shortcut:

1. A `0`/absent quote id → return (mutable). No lookup against a non-key; a brand-new unsaved cart
   wastes no query (story 001 edge case).
2. `proposal = getByQuoteId($quoteId)` (ADR-005, request-cached, negative cached). `null` → return
   (mutable) — this is the answer for every ordinary cart, and it is free after the first ask.
3. `proposal.status !== activated` → return (mutable). An **`ordered`** proposal still points at its
   (now inactive) quote, so `getByQuoteId()` returns it; it must **not** lock — the lock releases
   naturally with the quote's lifecycle at order placement (story 001 edge case: "guard decision
   derives from proposal *state*, not mere linkage"). `activated` is the only status a live locked
   cart can be in — the state machine reaches `materialized_quote_id` only via `open → activated`, and
   `activated`'s only exit is `→ ordered` — so no expiry check is needed here (an `activated` proposal
   cannot be expired; ADR-009's `ExpiryChecker` governs `open → expired` only).
4. Otherwise the cart is locked: build the blocked-attempt payload with a **best-effort** actor
   (ADR-010, non-throwing), **dispatch** `salesproposal_modification_blocked`, then **throw**
   `ProposalLockedException` with a context-aware, actionable message naming the operation and the
   proposal. Dispatch is wrapped so an observability failure cannot turn a block into a success **or**
   swallow the block (story 003): the lock exception is thrown regardless.

Dependencies: `ProposalRepositoryInterface` (lookup), an **actor resolver in non-throwing mode**
(who), `Magento\Framework\Event\ManagerInterface` (dispatch), `Magento\Framework\Stdlib\DateTime\DateTime`
(the `occurred_at` the audit line and event must agree on — read once, as the state machine does).

**Statelessness is a property, not an accident.** The guard holds no field that survives a call. The
NFR "≤1 lock-lookup query per request" is met entirely by the repository's identity map, so the guard
needs no instance cache — and a service with no state cannot carry one request's lock decision into
the next under a long-lived runtime (queue consumer, application server). This directly contradicts a
late acceptance criterion on story 001 that asks the guard to implement `ResetAfterRequestInterface`
and clear "that cache"; the honest resolution is that *there is no cache to clear* — the reset already
lives on the repository, which owns the only cache (ADR-005). Flagged for the gate.

### Repository Interfaces

None introduced. The guard **consumes** `ProposalRepositoryInterface::getByQuoteId(int): ?ProposalInterface`
(unit 001), which already exists, is indexed by `materialized_quote_id`, and request-caches both hits
and misses.

### The completeness argument — why few plugins cover many planes

A per-controller plugin list is how a seam gets forgotten. The design instead plugs the **narrowest
choke point each plane funnels through**, and proves the funnel from core source:

1. **API plane — one plugin per service contract covers customer + guest + admin + internal.**
   Every REST cart-item route binds to `Magento\Quote\Api\CartItemRepositoryInterface`
   (`webapi.xml`: `/V1/carts/mine/items`, `/V1/carts/:cartId/items`, `/V1/guest-carts/:cartId/items`),
   and the **guest wrapper delegates to that same interface** —
   `Model/GuestCart/GuestCartItemRepository` holds a `CartItemRepositoryInterface` and forwards to it
   after resolving the masked id. Likewise `GuestCouponManagement` forwards to
   `CouponManagementInterface`. So a **before-plugin on the two interfaces** intercepts REST-customer,
   REST-guest, admin-token and any internal PHP caller in one class each — not one per route.

2. **Storefront plane — the forgotten door.** The Luma/Hyvä cart page does **not** use those
   interfaces. `Checkout\Controller\Cart\{Add, Addgroup, UpdatePost, Delete}` and
   `Checkout\Controller\Sidebar\{RemoveItem, UpdateItemQty}` funnel through
   `Magento\Checkout\Model\Cart::{addProduct, addProductsByIds, updateItems, updateItem, removeItem}`,
   which calls `Quote::addProduct/updateItem/removeItem` **directly** — and `Quote::updateItem` is the
   path to `Quote\Item\Updater` and the `custom_price` wipe. FR-7's seam list names none of these, yet
   FR-16 promises "enforcement is server-side". A before-plugin on `Checkout\Model\Cart` is the
   storefront's choke point; it is the same *cart-item* concern as story 002 and belongs in this bolt.
   One controller, `Cart\UpdateItemQty`, is an outlier that mutates the session quote's item
   *directly* (`$item->setQty()`) and bypasses `Checkout\Model\Cart` too — a residual sub-seam
   itemised in ddd-02.

3. **Guest tokens on a materialized cart — decided, not hand-waved.** A materialized quote belongs to
   a *logged-in* customer (`customer_id` set, `customer_is_guest = 0`). A guest token addresses a cart
   by *masked* id via `quote_id_mask`, and no masked-id row is minted for a customer-owned cart, so the
   guest routes cannot ordinarily reach a locked quote. The guard covers them regardless — the plugin
   sits on the shared interface, so a guest route that somehow presents a real locked quote id is
   refused identically. Coverage is by construction, not by trusting the token plane.

4. **Out of scope, documented (not forgotten):** GraphQL cart mutations
   (`Magento\QuoteGraphQl\Model\Resolver\{AddProductsToCart, UpdateCartItems, RemoveItemFromCart,
   ApplyCouponToCart}` — partly via the repository, partly their own path) and Multishipping. Known
   bypasses with an extension path in ARCHITECTURE.md (FR-7, ADR-012). The project ships no GraphQL
   storefront; naming the exact resolvers is what turns "out of scope" into "a known door we chose not
   to lock yet".

### Invariants this bolt establishes

1. **One decision point.** No plugin, controller or observer inlines a lock check; all delegate to
   `CartLockGuard::assertMutable()` in ≤3 lines (project architecture rule; story 001 AC).
2. **Lock is derived, never stored.** State comes from the proposal's status via `getByQuoteId()`,
   never from a flag on the quote — so it cannot drift, and deleting the proposal (ADR-013) releases
   it automatically.
3. **`activated` locks; `ordered` does not.** The transaction, once placed, is free to finish.
4. **Every block is one event and one audit line, exactly once**, dispatched at the choke point.
5. **Every ordinary cart pays one cached negative answer and nothing else** — no lock is a
   non-event, and a guard that taxed the whole shop to protect a few carts would be a bug.
6. **A blocked attempt is never silently a success**, and an observability failure never blocks a
   legitimate purchase nor hides a block (fail-soft on the log, fail-loud on the lock).

### Ubiquitous Language

- **Locked cart** — a materialized quote whose proposal is `activated`. The only thing the guard locks.
- **Seam** — a core method through which a quote can be mutated; the place a plugin sits.
- **Choke point** — the narrowest seam a whole plane of callers funnels through; where one plugin
  replaces many.
- **Mutation plane** — a family of callers reaching the cart the same way: REST API, storefront,
  admin, GraphQL.
- **Offer vs. transaction** — what was negotiated (items, qty, price, fees; blocked) vs. how it is
  paid for (address, carrier, payment; allowed). The line ADR-012 drew.
- **Best-effort actor** — the non-throwing identity used for a *block* record: a real actor when one
  resolves, an explicit guest/unknown otherwise — never a refusal, never a fabricated id.

### Story Coverage

- ☐ **001-cart-lock-guard-service**: `CartLockGuard` decision (mutable / `activated`-locks /
  `ordered`-frees / null-and-0 mutable), `ProposalLockedException` (exists), operation enum, stateless
  (no second cache), best-effort actor. The single choke point stories 002/003 hook.
- ☐ **002-cart-item-and-coupon-seams**: before-plugins on `CartItemRepositoryInterface::save/deleteById`
  and `CouponManagementInterface::set/remove` (API plane, incl. guest via delegation) **plus** the
  storefront `Checkout\Model\Cart` cart-item seam and the `Cart\UpdateItemQty` residual.
- ☐ **003-blocked-attempt-events-audit**: dispatch `salesproposal_modification_blocked` at the choke
  point; reuse `AuditTrailObserver` / `AuditRecordBuilder` / audit channel unchanged; operation from
  the fixed enum; actor from session/token, never caller-supplied.
</content>
</invoke>
