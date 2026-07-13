---
stage: model
bolt: 011-cart-lock-guard
created: 2026-07-13T10:00:00Z
---

## Static Model: cart-lock-guard, the remaining planes (bolt 011)

Bolt 010 shipped the decision and the funnels a customer reaches from the cart page and the cart API.
This bolt closes the three ways a locked cart can still be changed **without anyone ever pressing a
cart button**: the login-time guest-cart merge, the admin backoffice, and — by deliberate absence —
the checkout itself. One rule carries all three, unchanged from ADR-015: **block what changes the
offer, allow what completes the purchase.** Nothing here adds a second decision point; every new seam
delegates to the same `CartLockGuard::assertMutable(int, string)` the first four do, and inherits the
one-event-one-audit-line guarantee from the guard's choke point without dispatching anything itself.

### Prior decisions in force

- **ADR-012 / ADR-015** — the offer/transaction line. The login merge and the admin cart edit are
  offer changes wearing other clothes: a merge rewrites the locked cart's item list from a guest
  session, and the admin sidebar can add to, remove from, or empty the customer's cart with the
  customer nowhere in the room. Both are blocked. The address, shipping and payment writes are the
  transaction; they stay unplugged, and story 004's tests exist precisely so nobody "hardens" them
  back in.
- **ADR-005** — the guard's single lookup stays request-cached; the new seams add no cache and no
  new query pattern. The login observer performs one `getForCustomer()` lookup — the very lookup
  core's own `loadCustomerQuote()` is about to repeat from its cache — and only when a guest quote
  exists to merge.
- **ADR-010** — actor identity from `UserContextInterface`, one trust boundary. The admin seam needs
  **no new door**: `BlockedAttemptActor` already maps `USER_TYPE_ADMIN` to the `admin` actor pair,
  and the adminhtml area registers `AdminSessionUserContext` into the composite
  (`module-ui/etc/adminhtml/di.xml:37`), so an admin HTML session resolves exactly like an admin
  token does. The actor class ships unmodified.
- **ADR-013** — a deleted proposal cascades its cart away, so no seam here can meet a locked cart
  whose offer is gone.

### Entities, aggregates, repositories

None owned, none added — as in bolt 010, this bolt reads the Proposal aggregate through
`getByQuoteId()` and touches no schema. The one aggregate-shaped *decision* this bolt does make is
about a core entity it never persists:

- **The guest quote at login is detached, never merged and never destroyed by us.** When the
  customer's saved cart is locked, the login observer clears the checkout session's quote id, so
  core's `loadCustomerQuote()` finds no session quote to merge and simply adopts the customer's
  (locked) quote. The guest quote's disposition then follows core, not us: core deletes it only in
  the flow where it had already loaded it; otherwise it is left behind as an ordinary abandoned
  guest quote for core's lifetime cleanup. We refuse to invent a second lifecycle for a core entity
  — the locked quote's integrity is the invariant, the guest cart's afterlife is core's business.
  The integration test pins the disposition so a core patch cannot silently change it under us.

### Value Objects

- **Operation vocabulary, extended.** Four new constants close the FR-7 list — `cart_merge` for any
  merge targeting a locked quote (login or programmatic), and `admin_cart_add` / `admin_cart_remove`
  / `admin_cart_empty` for the three admin sidebar verbs. Fixed enum, never request input, exactly as
  before: the admin verbs land in the same compliance log with the same rules.

### Domain Services

None added. `CartLockGuard` is reused verbatim except for two new message arms (a merge refusal and
an admin refusal read differently from a cart-page refusal — the admin message points at revising the
proposal, not at a "your cart" the admin does not own).

### Domain Events

None added. Every new seam blocks through `assertMutable()`, so
`salesproposal_modification_blocked` and its audit line fire exactly once per block, from the same
choke point, with the admin actor carried by the same payload field the customer actor uses (story
006 AC: one pipeline, no separate admin logging path).

### The three planes, as domain statements

1. **Login merge (story 005).** A customer's accepted offer must survive their own login. Core's
   `loadCustomerQuote()` merges the session's guest cart *into* the customer's saved cart — with a
   locked cart that is items and coupons leaking into a negotiated composition. Two coordinated
   interceptions, per the story: a before-plugin on `Quote::merge()` guards the **target quote** for
   every caller (programmatic merges included), and an observer on `load_customer_quote_before`
   handles the login flow specifically — because at login the right outcome is not an exception in
   the customer's face but a **skipped merge**: the login succeeds, the customer lands on their
   intact locked cart, and the block is audited. The observer does flow control only; the lock
   decision it acts on is the guard's, reached through the same `assertMutable()` call, so the
   refusal is announced and audited by the guard exactly as every other block is.

2. **Admin order create (story 006).** The scope is one sentence from the story: *mutation of the
   customer's locked ACTIVE quote* — nothing more. `AdminOrder\Create` builds the admin's working
   order on a **fresh quote by construction**, so ordering for the customer stays possible; the
   danger is the "Shopping Cart" sidebar, which reaches into the customer's real active cart:
   move-into-cart, remove-from-cart, empty-cart. Those three verbs are blocked; **reading** the cart
   (rendering the sidebar) is not, because a page that cannot render is an over-block the story's
   own edge case forbids. A subtle consequence falls out of core's own architecture: when an admin
   pulls a locked cart's items *into* an order, core removes them from the source cart only at order
   submit, inside a `try/catch` that logs and proceeds — so with the remove verb guarded, the order
   still places and the locked cart keeps its items. The offer survives; the transaction completes;
   both sides of the rule hold at once.

3. **Checkout completion (story 004, scope reversed by ADR-012).** The deliverable is a test, not a
   plugin: on a locked quote, billing assignment, shipping information, payment and order placement
   all **succeed**, and the negotiated `custom_price` survives every step. This is the regression
   guard against the plausible-sounding mistake — blocking the checkout contracts because they
   "write to the quote" — that ADR-012 corrected. ddd-02 item 9 of bolt 010 deferred here; this bolt
   pays that debt.

### Invariants this bolt establishes

1. **A guest cart never merges into a locked quote**, at login or programmatically; login itself
   never fails because of the lock.
2. **An admin cannot mutate a customer's locked active quote** through order create — while creating
   an order for that customer on a fresh quote, including one seeded from the locked cart's items,
   still works.
3. **Checkout on a locked quote completes** — address, shipping, payment, place order — with
   negotiated prices intact at every step.
4. **Every block on the new seams is one event and one audit line**, with the admin actor resolved
   through the existing trust boundary.
5. **The guard remains the only decision point** — the new plugins and the observer contain routing,
   never a lock check.

### Ubiquitous Language (additions)

- **Merge target** — the quote `merge()` is called ON; the one whose composition changes; the one
  the guard protects. The merge *source* is read, not written, and needs no guard.
- **Detached guest quote** — the session cart left behind when a login-merge is skipped: unmerged,
  unreferenced, on core's ordinary abandoned-quote path.
- **Sidebar verbs** — the three admin order-create operations that write to the customer's own cart:
  move-into-cart, remove-from-cart, empty-cart.
- **Working quote** — the fresh quote `AdminOrder\Create` composes the order on; never the
  customer's active cart in this codebase's flows.

### Story Coverage

- ☐ **004-address-and-shipping-seams** (reversed): `LockedCheckoutCompletionTest` — billing assign,
  shipping information, payment + place order all succeed on a locked quote; `custom_price` asserted
  after each step; the seam list contains no address/payment plugin.
- ☐ **005-login-merge-guard**: `GuardCartMerge` before-plugin on `Quote::merge` (target-locked →
  refuse, any caller) + `SkipMergeIntoLockedQuote` observer on `load_customer_quote_before` (login
  flow: skip merge, keep login, audit block); locked-target, locked-source, unlocked-merge and
  empty-guest-cart cases pinned by integration tests.
- ☐ **006-admin-order-create-seam**: `GuardCustomerCart` before-plugin on `AdminOrder\Create`'s
  three sidebar verbs; blocked with the admin actor audited; fresh-quote order creation and the
  pull-items-into-order flow proven to still work.
