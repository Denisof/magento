---
stage: design
bolt: 010-cart-lock-guard
created: 2026-07-12T23:45:00Z
---

## Technical Design: cart-lock-guard (bolt 010)

### Architecture pattern

**Interception at semantic seams, one decision service, observability at the choke point.** The guard
is a domain service; enforcement is a set of stateless before-plugins that each resolve a quote id and
delegate in ≤3 lines. Nothing about "is this locked" lives in a plugin — that is the project's
"cross-cutting decision in one service" rule, and it is what lets bolt 011 add three more seams
without touching the decision or the audit path.

Two rules decide *where* a plugin may sit:

- **Plug the narrowest choke point a whole plane funnels through** — a service contract, not a
  controller — so a route added by core tomorrow is covered without a code change (completeness by
  funnel, not by enumeration).
- **Plug a *semantic* seam, never the persistence layer.** `CartRepositoryInterface::save($quote)` is
  the universal choke point for *every* quote write — item change, address change, shipping method,
  payment, `collectTotals()` persistence — and precisely because it cannot tell an offer change from a
  transaction step, a plugin there would block checkout (ADR-012). The guard blocks at the seams that
  *mean* "change the offer" and nowhere else.

### Layer structure

```text
┌───────────────────────────────────────────────────────────────────────┐
│ Presentation / seams (Plugin/)                                          │
│   API:        CartItemRepositoryInterface, CouponManagementInterface    │  ≤3 lines each,
│   Storefront: Checkout\Model\Cart (+ Cart\UpdateItemQty residual)       │  delegate-only
├───────────────────────────────────────────────────────────────────────┤
│ Domain service                                                          │
│   CartLockGuard::assertMutable(int quoteId, string operation)           │  the ONE decision
│     ├─ ProposalRepositoryInterface::getByQuoteId  (ADR-005 cache)       │
│     ├─ BlockedAttemptActor (non-throwing actor, ADR-010)                │
│     ├─ Event\ManagerInterface  → salesproposal_modification_blocked     │
│     └─ throw ProposalLockedException (error_code PROPOSAL_LOCKED)        │
├───────────────────────────────────────────────────────────────────────┤
│ Observability (REUSED, unchanged)                                       │
│   AuditTrailObserver → AuditRecordBuilder → salesProposalAudit channel  │
├───────────────────────────────────────────────────────────────────────┤
│ Infrastructure (unit 001)                                               │
│   ProposalRepository identity map, materialized_quote_id index          │
└───────────────────────────────────────────────────────────────────────┘
```

### The seam inventory (from installed core, `file:line`)

**Blocked in this bolt.** Each row is a `before`-plugin returning `null` (arguments unchanged) after a
single delegate call; the mutation is refused before core runs.

| # | Plane | Seam to plug (interface / class :: method) | Core source `file:line` | Quote id from | Operation |
|---|---|---|---|---|---|
| 1 | API item | `Magento\Quote\Api\CartItemRepositoryInterface::save` | `module-quote/Api/CartItemRepositoryInterface.php:33` (impl `Model/Quote/Item/Repository.php:92`) | `(int)$cartItem->getQuoteId()` | `cart_item_save` |
| 2 | API item | `…CartItemRepositoryInterface::deleteById` | `…Api/CartItemRepositoryInterface.php:44` (impl `Repository.php:114`) | `(int)$cartId` | `cart_item_delete` |
| 3 | API coupon | `Magento\Quote\Api\CouponManagementInterface::set` | `module-quote/Api/CouponManagementInterface.php:35` (impl `Model/CouponManagement.php:47`) | `(int)$cartId` | `coupon_set` |
| 4 | API coupon | `…CouponManagementInterface::remove` | `…Api/CouponManagementInterface.php:45` (impl `Model/CouponManagement.php:80`) | `(int)$cartId` | `coupon_remove` |
| 5 | Storefront | `Magento\Checkout\Model\Cart::addProduct` | `module-checkout/Model/Cart.php:380` | `(int)$subject->getQuote()->getId()` | `storefront_add` |
| 5b| Storefront | `…Checkout\Model\Cart::addProductsByIds` | `Cart.php:433` | same | `storefront_add` |
| 6 | Storefront | `…Checkout\Model\Cart::updateItems` | `Cart.php:517` | same | `storefront_update` |
| 6b| Storefront | `…Checkout\Model\Cart::updateItem` | `Cart.php:716` | same | `storefront_update` |
| 7 | Storefront | `…Checkout\Model\Cart::removeItem` | `Cart.php:583` | same | `storefront_remove` |

**Covered transitively (no extra plugin):**

- REST-guest items → `Model/GuestCart/GuestCartItemRepository` forwards to the interface at row 1/2
  (holds `CartItemRepositoryInterface`, delegates after masked-id resolution).
- REST-guest coupons → `Model/GuestCart/GuestCouponManagement` forwards to the interface at row 3/4.
- Sidebar/minicart → `Checkout\Controller\Sidebar\{RemoveItem,UpdateItemQty}` route through
  `Checkout\Model\Sidebar::{removeQuoteItem→cart->removeItem, updateQuoteItem→cart->updateItems}`
  (`module-checkout/Model/Sidebar.php:101,116`) — i.e. rows 6/7.
- All customer/guest/admin REST cart-item and coupon routes in `module-quote/etc/webapi.xml`
  (`:173-252`, `:400-438`) resolve their service class from the di preference, so the interface plugin
  intercepts them all.

**Residual sub-seam (decision required — see open questions):**

- `Magento\Checkout\Controller\Cart\UpdateItemQty::execute` mutates the checkout-session quote item
  **directly** — `$item->setQty($qty)` on the item fetched from `checkoutSession->getQuote()`
  (`module-checkout/Controller/Cart/UpdateItemQty.php:96,~133`) — bypassing both the repository *and*
  `Checkout\Model\Cart`. It does **not** wipe `custom_price` (it never reaches `Quote\Item\Updater`),
  so the damage is a changed negotiated *quantity*, not a corrupted price — but it is still an offer
  change and FR-16 promises server-side enforcement. It has no service seam; covering it needs a thin
  before-plugin on the controller's `execute()`.

**Blocked list explicitly NOT in this bolt (bolt 011, ADR-012):**
`Quote::merge` + `load_customer_quote_before` observer; `AdminOrder\Create`. **Allowed, never plugged
(ADR-012):** `ShippingInformationManagementInterface::saveAddressInformation`,
`BillingAddressManagementInterface::assign`, all payment/order-placement. **Out of scope, documented:**
GraphQL resolvers, Multishipping.

### The danger this bolt exists to stop, in core source

`Magento\Quote\Model\Quote\Item\Updater::update()` (`module-quote/Model/Quote/Item/Updater.php:71`):

```php
if (isset($info['custom_price'])) {
    $this->setCustomPrice($info, $item);
} elseif ($item->hasData('custom_price')) {   // line 87
    $this->unsetCustomPrice($item);           // line 88 — the negotiated price is gone
}
```

A qty update that does not re-send `custom_price` — which is *every* ordinary qty update, from
`CartItemRepository::save` (PUT `/items/:itemId`) and from `Checkout\Model\Cart::updateItem/updateItems`
— reaches line 88 and drops the negotiated price back to catalog. This is why the item seam is
load-bearing beyond immutability, and why it must exist on **both** the API and storefront planes:
covering only the repository leaves the storefront qty box as a one-click price reset.

### The decision service

```php
final class CartLockGuard implements CartLockGuardInterface
{
    public function __construct(
        private ProposalRepositoryInterface $proposalRepository,
        private BlockedAttemptActor $actor,          // non-throwing, ADR-010
        private ManagerInterface $eventManager,
        private DateTime $dateTime
    ) {}

    public function assertMutable(int $quoteId, string $operation): void
    {
        if ($quoteId === 0) {
            return;                                  // unsaved cart: no lookup against a non-key
        }
        $proposal = $this->proposalRepository->getByQuoteId($quoteId);   // ADR-005: cached, negatives too
        if ($proposal === null
            || $proposal->getStatus() !== ProposalInterface::STATUS_ACTIVATED) {
            return;                                  // ordinary cart, or an ordered (finished) one
        }
        $this->recordBlock($proposal, $quoteId, $operation);   // dispatch, best-effort actor, fail-soft
        throw new ProposalLockedException($this->message($operation, $proposal));
    }
}
```

- **`NoSuchEntityException`** from the lookup is a "no proposal" answer and already returns `null`
  inside `getByQuoteId()` (it does not throw for a miss); an *infrastructure* error is not caught here
  and propagates chained — never swallowed into a silent "mutable" (story 001 edge case).
- **`recordBlock()`** builds `ProposalModificationBlockedPayload(proposalId, actorType, actorId,
  occurredAt, quoteId, operation)` and dispatches `salesproposal_modification_blocked`, wrapped in
  `try/catch`: a dispatch/observer failure is logged to the operational channel and swallowed, then the
  `ProposalLockedException` is thrown regardless. The block holds even if the audit cannot be written
  (story 003 edge case; mirrors ADR-007's fail-soft, inverted priority — the lock is the thing that
  must not fail).
- **`occurredAt`** is read once from `DateTime::gmtDate()` → ISO-8601 UTC, exactly as the state machine
  does, so the event and its audit line cannot disagree about *when*.

**Signature change — `int $quoteId`, not `CartInterface` (refines the bolt-001 `@api` interface).**
The committed `CartLockGuardInterface::assertMutable(CartInterface $quote, string $operation)` forces
the id-only seams (`CouponManagement::set($cartId)`, `deleteById($cartId, $itemId)`) to load a full
`CartInterface` via `CartRepository::getActive()` purely to read its id — an extra query on *every*
call, including the ordinary carts ADR-005 works to keep free. The lock decision needs only the id
(the key into `getByQuoteId()`), so the interface should take `int $quoteId`. No implementation or
plugin consumes the old signature yet (the impl ships in this bolt), so the change is free now and
never again. Flagged for the gate as an `@api` refinement + ADR candidate.

### The plugins (shape; each is the whole class body of interest)

```php
// Plugin\Quote\GuardCartItems  — on CartItemRepositoryInterface
public function beforeSave(CartItemRepositoryInterface $s, CartItemInterface $cartItem): array
{
    $this->guard->assertMutable((int)$cartItem->getQuoteId(), CartLockOperation::CART_ITEM_SAVE);
    return [$cartItem];
}
public function beforeDeleteById(CartItemRepositoryInterface $s, $cartId, $itemId): array
{
    $this->guard->assertMutable((int)$cartId, CartLockOperation::CART_ITEM_DELETE);
    return [$cartId, $itemId];
}

// Plugin\Quote\GuardCoupons  — on CouponManagementInterface  (set + remove, coupon_set/coupon_remove)
// Plugin\Checkout\GuardStorefrontCart  — on Checkout\Model\Cart
public function beforeUpdateItem(Cart $s, $itemId, $requestInfo = null, $updatingParams = null): void
{
    $this->guard->assertMutable((int)$s->getQuote()->getId(), CartLockOperation::STOREFRONT_UPDATE);
}   // + beforeAddProduct / beforeAddProductsByIds / beforeUpdateItems / beforeRemoveItem
```

All are **stateless**, never mutate `$subject`, never plug a same-module class (project rule). Before-
plugins so the mutation is refused before core runs. `return null` / arg-array form per method.

### `CartLockOperation` — the fixed vocabulary

A `final class` of `public const` string values in **`SalesProposalApi`** (the plugins live in the
domain module and pass them; the guard is defined in Api). Values: `CART_ITEM_SAVE='cart_item_save'`,
`CART_ITEM_DELETE='cart_item_delete'`, `COUPON_SET='coupon_set'`, `COUPON_REMOVE='coupon_remove'`,
`STOREFRONT_ADD='storefront_add'`, `STOREFRONT_UPDATE='storefront_update'`,
`STOREFRONT_REMOVE='storefront_remove'`. The guard maps each to an actionable customer message; the
audit "what" carries the constant verbatim. **Never** request input (story 003 security AC).

### Best-effort actor (`BlockedAttemptActor`, ADR-010)

`ActorResolver::resolve()` **refuses** an unresolvable identity — correct for a *state transition*
(a change nobody can be held to must not happen), wrong for a *block record* (FR-15 wants the attempt
recorded even by a guest). So a sibling resolver reads the same `UserContextInterface` and returns a
best-effort actor **without throwing**: a real `{type,id}` when one resolves (admin / integration /
customer), and an explicit `{ACTOR_GUEST_or_UNKNOWN, 0}` otherwise. `AuditRecordBuilder::who()` already
renders an empty/zero actor as `unknown` (`Model/Audit/AuditRecordBuilder.php:80`), so a guest block
becomes `who: "unknown"` rather than a dropped or fabricated record. This keeps identity resolution in
one trust boundary (ADR-010) while giving the observability path the non-refusing variant ADR-010's
"Read when" already promised this unit.

### Error surface — already wired, no new mapping

`ProposalLockedException extends ProposalException extends LocalizedException`, so it satisfies the
`@throws LocalizedException` contract of every plugged core method (project constraint; the reason the
exception is in that family). It surfaces over REST as **HTTP 409** with
`error_code = PROPOSAL_LOCKED` through the existing framework-wide around-plugin
`Plugin\Webapi\RenderProposalErrors::aroundMaskException` (`MAPPING` at
`Plugin/Webapi/RenderProposalErrors.php:59`), which sits on `Framework\Webapi\ErrorProcessor` and
therefore covers **core** cart routes too, not only the module's own. 409 is right: the payload was
valid, the world (a locked cart) forbade it — a client should re-read, not blindly retry (ADR-011).
The storefront path keeps the raw `LocalizedException` (no webapi plugin in the frontend area), which
`Checkout\Model\Cart`'s callers already turn into a `messageManager` error — the actionable message
lands in the cart page unchanged. **Bolt 010 adds no error-mapping code.**

### Security design

- **Trust boundary**: actor derived from session/token via `UserContextInterface`, never caller data
  (story 003; ADR-010). `operation` from the fixed enum, never request input (story 003 injection AC).
- **Cross-plane parity**: the interface plugins cover customer / guest / admin / internal identically
  because they sit on the shared contract, not on an auth-specific route — a customer cannot reach
  another customer's locked cart because the seam is keyed by quote id, and the guard's answer depends
  only on the proposal that claims that quote.
- **Guest-token reach**: a materialized quote is customer-owned (`customer_is_guest=0`, no
  `quote_id_mask` row), so guest routes cannot ordinarily address it; if one presents a real locked
  quote id anyway, it is refused by the same plugin. Coverage by construction.
- **No new ACL, no new route, no schema.** This unit adds behavior to existing seams only.

### NFR implementation

- **≤1 lock query/request** — met entirely by `getByQuoteId()`'s identity map (ADR-005); the guard
  holds no cache, so there is nothing to keep coherent and nothing to reset. An ordinary cart's block
  path never runs; it pays one cached negative answer for the whole request.
- **No N+1** — the guard touches one aggregate by indexed key; no listing, no loop.
- **Zero cost for the whole shop** — every non-proposal cart short-circuits at step 2 with a cached
  negative; the dispatch/actor/message machinery runs only on an actual block.

### Files

```text
Vendor/SalesProposalApi/
├── Api/CartLockGuardInterface.php            signature → assertMutable(int $quoteId, string $operation)
└── Api/Data/CartLockOperation.php  (or Api/CartLockOperation.php)   the fixed operation enum

Vendor/SalesProposal/
├── etc/di.xml                                preference CartLockGuardInterface → CartLockGuard;
│                                             the four plugins below
├── Model/CartLockGuard.php                   the decision service (stateless)
├── Model/Actor/BlockedAttemptActor.php       non-throwing best-effort actor (ADR-010 sibling)
├── Plugin/Quote/GuardCartItems.php           before save / deleteById  (rows 1–2)
├── Plugin/Quote/GuardCoupons.php             before set / remove       (rows 3–4)
├── Plugin/Checkout/GuardStorefrontCart.php   before add/update/remove  (rows 5–7)
├── Plugin/Checkout/GuardCartItemQty.php      (residual — pending gate)  Cart\UpdateItemQty
└── Test/Unit/… + Test/Integration/…
```

(`ProposalLockedException`, `ProposalModificationBlockedPayload`, `AuditTrailObserver`,
`AuditRecordBuilder`, `events.xml:28`, `RenderProposalErrors` — **already exist**, reused unchanged.)

### Verification (Stage 4/5 exit checks — an integration author can run these literally)

1. **Item save blocked / normal passes.** On a quote materialized from an `activated` proposal,
   `CartItemRepositoryInterface::save()` (add and PUT-update) throws `ProposalLockedException` and the
   cart is unchanged; on an ordinary quote it behaves exactly as core. (Covers `/V1/carts/mine/items`
   POST + `/items/:itemId` PUT, and the same via guest wrapper.)
2. **The price-integrity case — the point of the whole unit.** A PUT qty update on the locked item
   (no `custom_price` in the payload) is refused *before* `Quote\Item\Updater::update()` runs, so
   `custom_price` survives. Assert the negotiated `base_price` is intact after the attempt. Prove the
   danger is real by removing the plugin and watching the price drop to catalog.
3. **Item delete blocked / normal passes.** `deleteById()` throws on the locked quote (item remains),
   passes on an ordinary quote; `deleteById` with a non-existent item on an *ordinary* quote still
   yields core's own `NoSuchEntityException` (the plugin masks nothing).
4. **Coupon set + remove blocked / normal passes.** `CouponManagementInterface::set()` and `remove()`
   both throw on the locked quote — including `remove()` on a locked quote that carries no coupon (the
   lock precedes core's coupon-state check) — and behave as core on an ordinary quote.
5. **Storefront item mutation blocked / normal passes.** Through `Checkout\Model\Cart`:
   `addProduct`, `updateItems`, `updateItem`, `removeItem` (and thus the cart page + minicart
   controllers, incl. `Sidebar\RemoveItem`) all throw on the locked quote and pass on an ordinary one.
   Assert the qty-update path also preserves `custom_price` (same wipe, storefront door).
6. **Residual qty controller** (if the gate accepts it into 010): `Cart\UpdateItemQty` on a locked
   quote does not change the negotiated qty; on an ordinary quote it does.
7. **`ordered` proposal does not lock.** A quote whose proposal is `ordered` (order placed, quote
   inactive) is treated as mutable by `assertMutable()` — the lock releases with the transaction.
8. **Null/zero and unlinked.** `assertMutable(0, …)` returns without a query; an unlinked quote id
   returns after one cached negative lookup; a second call in the same request issues no further query
   (assert query count).
9. **Checkout still completes on a locked cart** (the ADR-012 regression guard, exercised here even
   though the address seams land in bolt 011): saving shipping information, choosing a carrier,
   assigning billing and placing the order all succeed on a locked quote — a checkout that cannot
   complete is a failure of this unit, not a success.
10. **Block observability, exactly once.** Each block dispatches `salesproposal_modification_blocked`
    exactly once and writes exactly one parseable JSON line to `var/log/sales_proposal_audit.log` with
    all five FR-15 fields (`who`, `what.operation` from the enum + `quote_id`/`proposal_id`, `when`
    ISO-8601, `ip`, `result: blocked`). Two distinct blocked ops in one request → two events, two lines.
11. **Guest/CLI actor recorded, not refused.** A block with no resolvable identity still produces the
    event and audit line with `who: "unknown"` (and `ip: "cli"` where there is no client), never a
    dropped record and never a fabricated id.
12. **Fail-soft on the log, fail-loud on the lock.** With the audit channel unwritable, the block
    still throws `ProposalLockedException` and the logging failure is reported operationally with its
    cause chained (assert the exception still propagates).
13. **`@throws` compatibility.** `ProposalLockedException` propagates through each plugged core method
    without violating its declared `@throws LocalizedException`; over REST it renders as **409** with
    `error_code = PROPOSAL_LOCKED` on a *core* cart route.
14. **One decision point.** A static/grep check: `CartLockGuard` is the only class deciding lock
    state; every plugin is ≤3 lines and delegates. `di:compile`, `setup:upgrade`, PHPCS green; the
    existing suite stays green.

### ADR candidates (not written here; do not edit decision-index.md)

1. **The guard covers the storefront `Checkout\Model\Cart` plane, which FR-7's seam list omits** —
   server-side enforcement (FR-16) requires it, and it is the same `custom_price`-wipe door as the API
   item seam. Worth an ADR because it *expands story 002's literal seam list* and names a class of
   bypass (semantic seam vs. persistence seam vs. controller) that bolt 011 and any future seam work
   must reason from. Includes the `Cart\UpdateItemQty` residual decision.
2. **`assertMutable(int $quoteId, …)` supersedes the `CartInterface` signature** on a shipped `@api`
   interface — small but public, and justified by the ADR-005 cost of loading a quote to read its id.
3. **The blocked-attempt actor is resolved in a non-throwing mode** distinct from `ActorResolver`'s
   refusing resolution — a deliberate, bounded second door in the ADR-010 trust boundary, for
   observability only (never for a state change).
</content>
