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
