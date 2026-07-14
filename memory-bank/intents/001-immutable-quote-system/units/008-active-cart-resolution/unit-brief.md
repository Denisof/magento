---
unit: 008-active-cart-resolution
intent: 001-immutable-quote-system
unit_type: module
phase: inception
status: rejected
created: 2026-07-14T12:30:00Z
updated: 2026-07-14T14:00:00Z
---

# Unit Brief: Active Cart Resolution

> **OUTCOME (2026-07-14): REJECTED — do not implement.** The comparison in
> [design-comparison.md](design-comparison.md) concluded the read-interception
> refactor trades tested transaction-scoped write-side risk for untested
> per-request read-side risk (4 core seams, ecosystem split-brain, zero mileage)
> while fixing none of the confirmed defects. The one confirmed bug found during
> this analysis (B-1, the payment-retry window) is orthogonal and is fixed instead
> by unit 004 story `007-payment-retry-window`. This brief and story 001 are kept
> as the considered-alternative record feeding the ADR and ARCHITECTURE.md §8.

## Purpose

Invert the active-cart mechanism. Today the proposal domain *mirrors* core's
`quote.is_active` flag: enable/disable physically flip activeness on two quotes (the
transactional park/restore switch in `ProposalMaterializer`/`ProposalDisabler`), and
the `enabled`/`accepted` split records which side of that switch we are on. After
this unit, **proposal status is the single source of truth** and the module never
writes `quote.is_active` at all:

- The customer's ordinary quote stays `is_active = 1` permanently.
- The materialized proposal quote is created and lives with `is_active = 0` forever.
- One resolution service answers "which quote is this customer's current cart":
  an `enabled` proposal → its materialized quote; otherwise fall through to core
  behavior untouched.

This removes the mirror-state redundancy (status can no longer disagree with
`is_active`, because `is_active` no longer participates), deletes the park/restore
cart orchestration, and makes `disable` a pure status transition.

The price, established by core analysis before this brief was written: core resolves
"the customer's cart" in several places and *validates* `is_active` in several
more, so the single write-side switch we delete is replaced by a small set of
read-side seams. Keeping that set minimal, delegating (≤3 lines per seam, decision
in ONE service — project standard), and exhaustively regression-tested is the whole
game of this unit.

## Core findings this design is built on (verified against vendor/magento 2.4.x)

1. `Magento\Quote\Model\QuoteRepository::getActiveForCustomer()` is the single
   lookup behind REST `/V1/carts/mine/*` (via `Webapi\ParamOverriderCartId` →
   `QuoteManagement::getCartForCustomer()`), the storefront
   `Checkout\Session::getQuoteByCustomer` path, and minicart section data. One seam
   covers them all.
2. `QuoteRepository::getActive($cartId)` throws on `is_active = 0` and is called as
   a hard gate by `QuoteManagement::placeOrder()`,
   `ShippingInformationManagement::saveAddressInformation()` and
   `PaymentInformationManagement::savePaymentInformation()`. One seam on the
   repository interface covers all three gates; the concrete classes are never
   touched.
3. `QuoteValidator::validateBeforeSubmit()` / `QuoteManagement::submitQuote()`
   contain **no** `is_active` check — an order genuinely can be placed on an
   inactive quote once the gate in (2) admits it.
4. `Checkout\Session::loadCustomerQuote()` (login) merges the guest quote into the
   customer quote and **deletes** the quote row whose id differs
   (`quoteRepository->delete($this->_quote)`) — a data-loss path for the proposal
   cart that must be intercepted *inside* the flow, not wrapped.
5. `Checkout\Session::restoreQuote()` (failed payment) unconditionally sets
   `is_active = 1` on the last order's quote — would silently violate the "module
   never depends on flags it doesn't own" invariant for a proposal cart.
6. `Checkout\Session` caches `quote_id` per website alongside `_quote`; an override
   that changes what `getQuote()` returns without keeping `quote_id` in sync
   produces split-brain (masked ids, replaceQuote, restore paths read the id).
7. `sales_clean_quotes` cron deletes quotes by age with **no** `is_active` filter —
   the permanently-inactive proposal quote has the same deletion exposure the
   parked cart has today; the existing rebuild-on-enable self-heal must survive.

## Scope

### In Scope

- `ActiveCartResolverInterface` (Api module): the ONE decision point —
  `resolveQuoteId(int $customerId, int $storeId): ?int` returns the **enabled**
  proposal's materialized quote id or null. Backed by the indexed
  `customer_id + status` lookup, request-cached in the existing identity-map
  pattern (ADR-005).
- Read-side seams, each a ≤3-line delegation to the resolver:
  - `CartRepositoryInterface::getActiveForCustomer` — serve the proposal quote when
    one is enabled (funnel: REST mine, storefront, minicart, multishipping).
  - `CartRepositoryInterface::getActive` — admit the enabled proposal's quote id
    through the checkout gates; an `accepted` (parked) or any other proposal quote
    stays refused exactly as core refuses it.
  - `Checkout\Session::loadCustomerQuote` — login seam: enforce the merge matrix
    (below) and protect the proposal quote from the core deletion path (finding 4);
    keep session `quote_id` in sync (finding 6).
  - `Checkout\Session::restoreQuote` — failed-payment seam: the proposal quote is
    restored into the session without flipping `is_active` (finding 5).
- Materializer simplification: create the quote `is_active = 0`; never deactivate
  the ordinary cart; re-enable = status transition + rebuild-if-deleted self-heal
  only (no flag rocade).
- `ProposalDisabler` collapse: disable = ownership + status gate + transition +
  events/audit. No park/restore orchestration, no "customer left cartless" handling
  — the ordinary cart was active the whole time.
- Login merge matrix (behavior parity with today's `SkipMergeIntoLockedQuote`):
  - guest cart + customer has an **enabled** proposal → **no merge at all**: not
    into the proposal quote (lock), not into the parked ordinary cart; the guest
    quote is detached to core's abandoned-quote lifecycle; the proposal quote is
    served as the active cart after login.
  - guest cart + **no** enabled proposal → core default (merge into the ordinary
    active cart), byte-identical to stock Magento.
- Full regression pass: the LockedCheckoutCompletionTest-class flows must pass on a
  quote that is `is_active = 0` end to end.
- ADR recording this decision, its seam inventory, and the rejected alternatives
  (stored-mirror status quo; session-stored active id; full derivation from
  `is_active`) with the core-analysis evidence.

### Out of Scope

- **GraphQL** (explicit deferral): `customerCart` and `GetCartForUser` keep core
  behavior. Documented consequence while a proposal is enabled: GraphQL clients see
  the ordinary cart (split-brain across channels), and GraphQL mutations addressing
  the proposal cart id fail core's `is_active` check. The deployed stack (Hyvä +
  Luma-fallback checkout) uses no GraphQL cart operations. Follow-up story when
  GraphQL enters scope.
- Schema changes, API-contract changes, status-vocabulary changes — none. The
  `enabled`/`accepted` statuses, routes, payloads, and events are untouched; only
  the *mechanism* behind them changes.
- Multishipping/persistent — covered transitively through `Checkout\Session`; no
  dedicated seams.
- CartLockGuard — already status-driven, independent of `is_active`; unchanged.

## Assigned Requirements

| FR | Requirement | Note |
|----|-------------|------|
| FR-6 | Enable/materialization | mechanism refactor, contract unchanged |
| FR-9 | Order conversion | must survive on `is_active = 0` quote |
| FR-17 | Disable & resume shopping | collapses to pure transition |

No new FRs. Functional behavior is parity; the unit is a mechanism replacement.

## Known Risks

| Risk | Mitigation |
|------|-----------|
| A missed resolution funnel serves the wrong cart at checkout | Seam inventory frozen from core analysis (findings 1–2); story 004's end-to-end suite drives every funnel: storefront cart, minicart sections, REST mine shipping/payment/order, multishipping smoke |
| `loadCustomerQuote()` deletes the proposal quote on login | Story 003 intercepts inside the flow; integration test logs in with a guest cart against an enabled proposal and asserts the proposal quote row survives |
| Session `quote_id` split-brain | Override via `setQuoteId`/`replaceQuote` sync, never a bare `getQuote` return-swap; asserted by test reading both `getQuoteId()` and `getQuote()->getId()` |
| `restoreQuote` flips `is_active = 1` on the proposal quote | Story 003 seam; failed-payment integration test asserts the flag stays 0 and checkout can resume |
| Cron deletes the inactive proposal quote | Existing rebuild self-heal retained; regression test pinned in story 002 |
| Upgrade fragility of read-side seams | All seams target API interfaces (`CartRepositoryInterface`) or stable session methods; decision logic lives only in the resolver |

## Stories

1. `001-resolution-service-and-repository-seams`
2. `002-materializer-and-disabler-simplification`
3. `003-session-login-and-restore-seams`
4. `004-regression-suite-docs-adr`

Execution: 001 first (blocks everything); 002 and 003 parallel after it; 004 last.
