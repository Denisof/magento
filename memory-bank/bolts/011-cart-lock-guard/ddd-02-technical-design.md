---
stage: design
bolt: 011-cart-lock-guard
created: 2026-07-13T10:10:00Z
---

## Technical Design: cart-lock-guard, the remaining planes (bolt 011)

### Architecture pattern

Unchanged from bolt 010 (ADR-015): stateless before-interception at the narrowest **semantic** seam
of each plane, one decision service, observability at the guard's choke point. This bolt adds two
plugins and one observer; it adds no service, no event, no schema, no cache. The two placement rules
still decide everything: plug the funnel a whole plane passes through, and never plug the
persistence layer — `CartRepository::save()` runs for the login flow's *legitimate* re-saves and for
every admin checkout step, and cannot tell those from an offer change.

### The seam inventory (from installed core, `file:line`)

**Blocked in this bolt.**

| # | Plane | Seam (class :: method) | Core source | Quote id from | Operation |
|---|---|---|---|---|---|
| 8 | Any (programmatic incl. login backstop) | `Magento\Quote\Model\Quote::merge` | `module-quote/Model/Quote.php:2413` | `(int)$subject->getId()` — the **target** | `cart_merge` |
| 9 | Storefront login | `load_customer_quote_before` event (dispatched by `Checkout\Model\Session::loadCustomerQuote`, `module-checkout/Model/Session.php:388`; the merge it precedes: `:401-403`) | observer, frontend area | `getForCustomer($customerId)->getId()` | `cart_merge` |
| 10 | Admin | `Magento\Sales\Model\AdminOrder\Create::moveQuoteItem` — the `'cart'` destination adds into the customer cart (`Create.php:833`, cart case `:862-908`) | `(int)$subject->getCustomerCart()->getId()` | `admin_cart_add` |
| 11 | Admin | `…AdminOrder\Create::removeItem` — the `'cart'` source removes from the customer cart (`Create.php:1046`, cart case `:1052-1057`) | same | `admin_cart_remove` |
| 12 | Admin | `…AdminOrder\Create::applySidebarData` — the `empty_customer_cart` key wipes and saves the customer cart directly (`Create.php:1029-1032`) | same | `admin_cart_empty` |

**Why these three admin methods and not another shape.** The customer cart is mutated in `Create`
through exactly three verbs, and all three persist through `recollectCart()`
(`Create.php:459-463`, driven by `_needCollectCart`) or the direct save at `:1031`. The tempting
alternatives both fail the design rules: plugging `getCustomerCart()` blocks a **read** — the
sidebar could no longer render and admin ordering for the customer would break wholesale (the
story's own "fresh quote is not blocked" edge case); plugging `recollectCart()` is the persistence
layer in miniature and fires for sidebar actions that never touched the cart. The `'cart'`/`'cart'`
/`empty_customer_cart` conditions in the plugin are **argument routing** — deciding whether the
customer cart is addressed at all — not a lock decision; the lock decision remains the guard's
alone.

**Covered transitively (no extra plugin):**

- `applySidebarData(['remove' => …])` dispatches to `removeItem()` on `$this` — the interceptor
  self-dispatch means row 11 covers it.
- `updateQuoteItems()` with `$info['action'] = 'cart…'` funnels into `moveQuoteItem()` (`:1185`) —
  row 10.
- `removeTransferredItems()` (`Create.php:2096-2110`, order submit) removes previously
  pulled-into-the-order items from the customer cart via `removeItem(…, 'cart')` — row 11 again, and
  core wraps that call in `catch (\Throwable) { log }` (`:2107`), so on a locked cart **the order
  still places and the locked cart keeps its items**: the pull-items flow degrades to a copy instead
  of a move, which is exactly the offer/transaction split. Pinned by integration test.

**Allowed, never plugged (ADR-012; story 004 as reversed at the design gate):**
`BillingAddressManagementInterface::assign`,
`ShippingInformationManagementInterface::saveAddressInformation`, payment information and order
placement. Story 004's deliverable is the test that proves these complete on a locked quote with
`custom_price` intact — the tripwire against re-blocking them.

**Out of scope, documented:** GraphQL cart/customer mutations and Multishipping (extension path:
same guard, one before-plugin per resolver — ADR-015). No admin UI messaging (sales plane is
API-only per the intent).

### The login flow, precisely

Core (`Session.php:397-416`): if the session holds a guest quote id and the customer has a saved
quote, `$customerQuote->merge($quote)` runs, then the customer quote is re-collected and saved and
the guest quote deleted. A plugin throw inside that sequence would abort **login**, which the story
forbids — so the login flow is handled *before* the sequence starts:

```php
// Observer\SkipMergeIntoLockedQuote — load_customer_quote_before (frontend)
$session = $observer->getData('checkout_session');
if (!$session->getQuoteId()) { return; }                    // nothing to merge, nothing to do
try   { $customerQuote = $this->cartRepository->getForCustomer($customerId); }
catch (NoSuchEntityException) { return; }                   // no saved cart, core creates fresh
try   { $this->guard->assertMutable((int)$customerQuote->getId(), CartLockOperation::CART_MERGE); }
catch (ProposalLockedException) { $session->setQuoteId(null); }  // skip the merge, keep the login
```

- The guard call is the **same** call every plugin makes — dispatch + audit happen inside it; the
  observer merely converts the throw into flow control (`setQuoteId(null)`), after which core's own
  `if ($this->getQuoteId())` (`:398`) skips the merge and adopts the locked quote untouched.
  Catching the lock exception here is not swallowing a block — the block stands (no merge); what is
  suppressed is only its *exception form*, which at this seam would block the login instead of the
  mutation. Infrastructure errors from the lookup propagate, exactly as they do in the guard.
- `customerId` comes from `Magento\Customer\Model\Session` — non-empty by the time the event fires
  (`loadCustomerQuote()` returns before dispatching otherwise, `:384-388`).
- Cost: one `getForCustomer()` + one `getByQuoteId()`, only at login and only when a guest quote
  exists — and `getForCustomer` warms the same repository cache core reads two lines later.
- The `Quote::merge` **plugin** (row 8) is the backstop for every other caller — imports, custom
  code, another area where the observer is not wired. There the exception form is correct: a
  programmatic merge into a locked quote must fail loudly.
- Guest cart disposition (pinned by test): never merged; deleted by core only on the path where the
  session had already materialized it (`:413-415`); otherwise detached and left to core's abandoned
  -quote lifecycle. The locked quote is byte-identical either way.

### The plugins (shape)

```php
// Plugin\Quote\GuardCartMerge — on Magento\Quote\Model\Quote
public function beforeMerge(Quote $subject, Quote $quote): array
{
    $this->guard->assertMutable((int)$subject->getId(), CartLockOperation::CART_MERGE);
    return [$quote];
}

// Plugin\AdminOrder\GuardCustomerCart — on Magento\Sales\Model\AdminOrder\Create
public function beforeMoveQuoteItem(Create $subject, $item, $moveTo, $qty): void
{
    if (explode('_', (string)$moveTo)[0] === 'cart') {       // core's own destination parsing, Create.php:838
        $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_ADD);
    }
}
public function beforeRemoveItem(Create $subject, $itemId, $from): void
{
    if ($from === 'cart') {
        $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_REMOVE);
    }
}
public function beforeApplySidebarData(Create $subject, $data): void
{
    if ((int)($data['empty_customer_cart'] ?? 0) === 1) {    // core's own trigger check, Create.php:1029
        $this->guard->assertMutable($this->customerCartId($subject), CartLockOperation::ADMIN_CART_EMPTY);
    }
}
```

Stateless, delegate-only, never mutate `$subject`, before-form so the refusal precedes any core
work. `customerCartId()` reads `(int)$subject->getCustomerCart()->getId()` — a read core itself is
about to perform.

### Vocabulary and messages

`CartLockOperation` gains `CART_MERGE = 'cart_merge'`, `ADMIN_CART_ADD = 'admin_cart_add'`,
`ADMIN_CART_REMOVE = 'admin_cart_remove'`, `ADMIN_CART_EMPTY = 'admin_cart_empty'`. The guard's
message map gains two arms: a merge refusal (a customer or developer needs to know the *combining*
was refused, not an item) and one admin refusal for all three admin verbs (the admin does not own
"your cart"; the actionable path is revising the proposal). Everything else about the block —
payload, dispatch, audit, 409 mapping for the programmatic merge over REST — is inherited.

### Actor and audit — nothing new to build

`BlockedAttemptActor` already resolves `USER_TYPE_ADMIN`, and the adminhtml area registers
`AdminSessionUserContext` into the composite `UserContextInterface`
(`module-ui/etc/adminhtml/di.xml:37`), so an admin HTML session blocks as `admin:<user id>` with the
request IP through the unchanged FR-15 pipeline. The login-flow block records the just-established
customer identity the same way (frontend registers `CustomerSessionUserContext`,
`module-customer/etc/frontend/di.xml:63`). No change to the actor class, its tests, or the audit
stack.

### Wiring

- `etc/di.xml` (shared file — two surgical `<type>` blocks appended after the bolt-010 seam blocks):
  `Magento\Quote\Model\Quote` → `salesProposalGuardCartMerge`; `Magento\Sales\Model\AdminOrder\Create`
  → `salesProposalGuardAdminCustomerCart`. Global area, deliberately, matching bolt 010's precedent
  for area-bound classes: enforcement must not depend on which area happened to load the di —
  a queue consumer or CLI script that merges quotes is exactly the caller the backstop exists for.
- `etc/frontend/events.xml` (new file): `load_customer_quote_before` →
  `Observer\SkipMergeIntoLockedQuote`. Frontend only — that is where core dispatches it (the
  `customer_login` observer chain), and the merge plugin backstops every other area.

### Files

```text
Vendor/SalesProposalApi/
└── Api/CartLockOperation.php                     + four constants

Vendor/SalesProposal/
├── etc/di.xml                                    + Quote + AdminOrder\Create plugin blocks
├── etc/frontend/events.xml                       NEW: the login observer
├── Model/CartLockGuard.php                       + two message arms
├── Plugin/Quote/GuardCartMerge.php               NEW (row 8)
├── Plugin/AdminOrder/GuardCustomerCart.php       NEW (rows 10-12)
├── Observer/SkipMergeIntoLockedQuote.php         NEW (row 9)
└── Test/Unit/… + Test/Integration/…              per class; see verification
```

### Verification (Stage 4/5 exit checks)

1. **Login with a locked saved cart and a guest cart**: login succeeds; the locked quote's items,
   custom prices and totals are unchanged; the checkout session lands on the locked quote; the guest
   cart is **not** merged (disposition pinned); the block is audited once as `cart_merge`.
2. **Login with an unlocked saved cart**: core merge proceeds exactly as stock Magento (guest items
   land in the customer quote) — the observer changes nothing for the whole ordinary shop.
3. **Login with an empty guest cart / no saved cart**: no error, no block where there is no saved
   locked cart; the empty-guest case on a locked cart skips the merge harmlessly.
4. **Programmatic `merge()` with a locked target** throws `ProposalLockedException`; with a locked
   **source** and unlocked target it proceeds and the locked source is unchanged afterwards (pinned,
   not assumed); ordinary merges pass.
5. **Admin sidebar verbs on a locked customer cart** — remove-from-cart, empty-cart, move-into-cart
   — each throws `ProposalLockedException` and the cart is unchanged; the same verbs on an unlocked
   cart behave exactly as core.
6. **Admin can still order for the customer**: adding catalog products to the working quote with a
   locked customer cart present is not blocked; pulling the locked cart's items into the order
   places the order and the locked cart keeps its items (the transitive
   `removeTransferredItems` case).
7. **Admin block is audited with the admin actor** — `who: admin:<id>`, same event, same pipeline,
   `result: blocked`.
8. **Checkout completes on a locked quote** (story 004): `BillingAddressManagementInterface::assign`,
   `ShippingInformationManagementInterface::saveAddressInformation`, payment + `placeOrder` all
   succeed; the item's `custom_price`/`base_price` is asserted intact after each step; the order
   exists at the end.
9. **One decision point still**: the new plugins/observer contain no status comparison and no
   repository lookup of the proposal; grep audit repeated. PHPCS green, both suites green,
   `di:compile` clean.
