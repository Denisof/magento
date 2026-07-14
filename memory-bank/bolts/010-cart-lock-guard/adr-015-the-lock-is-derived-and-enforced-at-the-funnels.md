# ADR-015: The lock is derived, the guard is stateless, and enforcement sits at the funnels — including the storefront one FR-7 forgot

- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 010-cart-lock-guard

## Context

FR-7 demands one service deciding lock state, with plugins delegating in ≤3 lines. Three design
questions had to be settled before the first plugin was written: where lock state LIVES, what the
guard's contract IS, and which seams make enforcement COMPLETE.

## Decisions

**1. Lock state is derived, never stored.** A quote is locked iff `getByQuoteId()` returns a
proposal in status `activated`. `ordered` does not lock — the offer became an order and the quote
went inactive; the lock releases with the transaction. `null`/`0` quote id is mutable without a
query. There is no flag to set, so there is no flag to forget to unset: the states that
materialize, order, or delete a proposal (ADR-013's cascade included) change the answer by changing
the aggregate, never by remembering to update a second fact.

**2. The guard is stateless and takes an id: `assertMutable(int $quoteId, string $operation)`.**
The ≤1-query budget is the repository's identity map (ADR-005), which already implements
`ResetAfterRequestInterface`; a second cache in the guard would duplicate that state and
reintroduce the cross-request staleness story 001 warned about. The shipped `@api` interface took
`CartInterface`, but the coupon and delete seams receive only `$cartId` — loading a whole quote to
read back its id is a query per guarded call for nothing. No consumer existed yet; the signature
was corrected at the last cheap moment.

**3. Enforcement plugs the narrowest funnel of each plane — never the persistence layer.**
`CartRepository::save()` cannot tell an offer change from a checkout step; plugging it would block
the purchase (the exact FR-7 mistake ADR-012 corrected). The funnels: the service contracts
(`CartItemRepositoryInterface`, `CouponManagementInterface` — which the guest-cart and admin REST
routes all delegate to), and the **storefront plane FR-7's original list forgot**:
`Checkout\Model\Cart::addProduct/addProductsByIds/updateItems/updateItem/removeItem` plus the
`Checkout\Controller\Cart\UpdateItemQty` controller, which mutates the session quote item directly
with no service seam at all. The cart PAGE never touches `CartItemRepositoryInterface`; without the
storefront seams, any browser user could change a qty and core's `Quote\Item\Updater` (`:87-88`)
would wipe `custom_price` — the negotiated prices destroyed from the page every customer sees.
FR-16 says enforcement is server-side; the seam list now makes that true.

**4. Blocked attempts are recorded through a non-throwing actor path.** `ActorResolver::resolve()`
rightly refuses unresolvable identities for state transitions (ADR-010) — but a blocked attempt
must be RECORDED whoever made it. Observability uses an audit-only resolver that degrades to an
explicit guest/unknown actor instead of throwing; a recording failure must never mask the block.

## Consequences

- One rule (block the OFFER, allow the PURCHASE), one query ceiling per request, zero stored state.
- Login-merge and admin-order-create seams remain bolt 011; GraphQL and Multishipping remain
  documented out of scope with the extension path in ARCHITECTURE.md.
- Story 001's contradictory late AC and story 002's seam list were amended at the design gate;
  FR-7's seam list now names the storefront plane.

## Amended 2026-07-13 (bolt 018 — revision 2 lifecycle split)

**Decision 1's derivation set widens: a quote is locked iff its proposal's status ∈
{`enabled`, `accepted`}.** The single `activated` status was split (CP1/CP2 revision 2)
into `enabled` (this proposal's materialized cart IS the customer's active cart — at
most one per customer) and `accepted` (terms signed, offer binding, cart kept but
inactive; the customer may disable a proposal to resume normal shopping and re-enable
it later).

The kept, inactive cart of an `accepted` proposal MUST stay locked: it still holds the
negotiated `custom_price` values, and it will become the active cart again on
re-enable. Under single equality against the renamed `enabled`, that kept cart would
have been mutable — and one storefront qty change makes core's `Quote\Item\Updater`
wipe `custom_price` (the exact hole decision 3 closed for active carts). The guard's
one comparison (CartLockGuard.php:65) therefore becomes set membership. `ordered`
stays outside the set — unchanged: the offer became an order, the lock releases with
the transaction.

**Rename substitution rule (applies codebase-wide in bolt 018):** every pre-split
`status === STATUS_ACTIVATED` site meant "post-acceptance" and is mechanically
replaced with `in [STATUS_ENABLED, STATUS_ACCEPTED]` — preserving pre-split behavior
exactly, since old `activated` covered both new states. The one exception is the
order-placed observer, which becomes `=== STATUS_ENABLED`: only an enabled proposal's
cart can reach checkout (the matrix forbids `accepted → ordered`). This rule is what
keeps bolts 018 → 019 → 020 → 021 individually deployable.

**Read when (additional)**: touching any status comparison anywhere in the module;
implementing the disable/re-enable flows (bolt 019); wondering why a parked, inactive
cart still refuses mutations; tempted to key the lock on `is_active` or on `enabled`
alone.

## Amended 2026-07-14 (bolt 024 — the payment-retry window, defect B-1)

**`ordered` joins the locked set: LOCKED_STATUSES = {enabled, accepted, ordered}.** The original
decision 1 said "`ordered` does not lock — the offer became an order and the lock releases with the
transaction." That claim held only while the quote stayed consumed. Core's
`Checkout\Session::restoreQuote()` reactivates the materialized quote after a FAILED payment so the
customer can retry — and in that window the pre-024 guard answered "mutable" for a cart full of
negotiated `custom_price` values (one storefront qty change wipes them). The lock releases with the
transaction ONLY when the quote is never restored; for the never-restored common case the new entry
is dead code by construction, because the guard runs only on operations, and operations only reach
active carts.

The companion fix, outside this ADR's scope but part of the same defect: the retried placement's
NEW order is re-linked to the proposal (`OrderRelinker` — a validated linkage write, not a
transition; `ordered → ordered` stays illegal per ADR-008), and same-order-id replays became a
silent idempotent no-op. Considered and rejected: a `restore_quote` observer — the status-derived
lock keeps the module independent of core's retry mechanics. Out of scope, documented: order
CANCELLATION does not reopen the proposal; `ordered` stays terminal.

**Read when (additional)**: handling payment failures/retries; touching OrderPlacedObserver;
wondering why a cart stays locked after its order was placed; asked to support order cancellation
reopening a proposal.
