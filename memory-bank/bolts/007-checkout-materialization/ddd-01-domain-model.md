---
stage: model
bolt: 007-checkout-materialization
created: 2026-07-12T23:40:00Z
---

## Static Model: checkout-materialization (bolt 007)

One operation, and it is the one the whole module has been building toward: turn an accepted offer
into a native Magento cart the customer can pay through, **without letting the negotiated money move
by a cent** — or leave nothing behind at all. `ProposalMaterializer::materialize()` is that operation.
It is a state transition (`open → activated`) with a cart built underneath it, gated at the door and
verified at the exit, and wrapped so that a failure anywhere between the two undoes everything it
touched.

This bolt covers exactly three stories — **001 (build), 002 (pre-flight), 003 (verify + rollback)**.
It is the FIRST activation only: a proposal in `open` has never been materialized (the state machine
stamps `materialized_quote_id` on activation, so the link is null here by construction). Re-enable of
an already-`activated` proposal, and the order-placed observer, are bolt 008 and are named here only
as the seams this design must leave clean for them.

### Prior decisions in force (read before changing anything here)

- **ADR-012** — the verification pins `base_subtotal + fee segment`, **not** `base_grand_total`. Tax
  and shipping ride on top and legitimately make `base_grand_total` larger; comparing the grand total
  would abort every activation in any taxed, carried store. This is the single most important
  constraint on the whole bolt, and bolt 006 already proved the invariant holds against a real taxed
  quote (`ddd-03`, `testNegotiatedMoneyIsIntactWhileTaxAndShippingRideOnTop`).
- **ADR-012 (the tax-exclusive assumption)** — `base_subtotal == Σ(qty × negotiated_price)` **only in
  a tax-exclusive store**. A tax-inclusive store makes Magento *extract* tax from the entered price, so
  the two diverge and verification aborts for a reason unrelated to the offer. Hence a pre-flight
  refusal, next to the currency check.
- **ADR-010** — the actor is never a parameter. The materializer resolves identity from
  `UserContextInterface` through `ActorResolver`, exactly as every other service does; `materialize(int
  $proposalId)` takes no actor, and must not grow one.
- **ADR-008** — self-transitions are illegal; re-enable idempotency lives in the service, not the
  matrix. For this bolt that means: `materialize()` handles `open → activated` only, and never asks the
  state machine to pretend.
- **ADR-009** — expiry is decided by `ExpiryChecker`, never by `status === 'expired'`. The pre-flight
  asks the predicate, because between expiry and the sweep the row still says `open`.
- **ADR-013** — links are plain indexed columns; a materialized quote exists only while its proposal
  does. Not exercised in this bolt (nothing is deleted here) but it is why the re-enable path — bolt
  008 — cannot assume the cart is still there.
- **ADR-007** — events dispatch after the repository commits; the audit fails soft. This bolt has a
  genuine tension with it (the transition's dispatch happens inside the materializer's outer
  transaction), documented in ddd-02 and raised as an ADR candidate.
- **ADR-003** — the `MaterializerInterface` shape is fixed: `materialize(int $proposalId):
  CartInterface`. This bolt supplies the body and its di.xml preference (ADR-001).

### The shape of the operation

```text
materialize(proposalId):
    proposal ← repository.get(proposalId)          # 2 queries, identity-mapped

    ── PRE-FLIGHT (story 002) — outside any transaction, leaves zero trace on refusal ──
    assert status == open                          # else InvalidTransitionException
    assert not ExpiryChecker.isExpired(proposal)   # ADR-009, read-time
    assert proposal.currency_code == store base currency
    assert store is tax-EXCLUSIVE                   # ADR-012 assumption made a gate
    assert every item salable in its qty (MSI)      # else block + audit + event; NEVER reduce qty

    ── TRANSACTION (stories 001 + 003) — one boundary, all-or-nothing ──
    begin
        deactivate the customer's current active cart (kept, is_active = 0)
        create a fresh active quote for the customer
        for each proposal item, in sort order:
            add product at qty
            price ← PriceCurrency.convert(negotiated_base_price, store)   # base → display
            item.setCustomPrice(price); item.setOriginalCustomPrice(price)
        save quote                                  # collectTotals #1 — fee not yet linked
        proposal.materialized_quote_id ← quote.id; repository.save(proposal)   # links + purges cache
        recollect quote                             # collectTotals #2 — fee collector now sees proposal
        VERIFY  base_subtotal + fee_segment_base  ==  proposal.grand_total   # else abort
        stateMachine.transition(proposal, ACTIVATED, customer-context)       # stamps activated_at, dispatches
    commit
    return quote
```

The **fee** is never written onto the quote by this service. The bolt-006 collector reads the fees off
the proposal by `getByQuoteId()` and folds them into the totals; the materializer's only job for fees
is to make that lookup succeed — link `materialized_quote_id`, save the proposal (which purges the
cached negative answer), and re-collect. That is why the linkage save sits *between* the two collects.

### Entities

- **ProposalMaterializer** (domain service, implements `MaterializerInterface`): the activation
  sequence. Properties: none of its own — it is a coordinator. Business rules: builds a verified locked
  cart or leaves zero trace; every refusal is a typed domain exception with a machine-readable
  `error_code`; the status field is written only through the state machine; the whole build is one
  transaction.

- **Materialized quote** (a native `Magento\Quote\Model\Quote`, not a new entity): the customer's cart
  under lock. It is an ordinary Magento quote in every respect except three: its items carry
  `custom_price`/`original_custom_price` set to the converted negotiated prices; the proposal points at
  it by `materialized_quote_id`; and from the moment the link exists the cart lock guard (bolt 010)
  treats it as immutable. This bolt creates it; it owns no schema of its own.

- **Proposal** (the aggregate root, unchanged — `ProposalInterface`): the source of truth for items,
  fees, currency snapshot, expiry and `grand_total`. The materializer reads it and writes exactly two
  things onto it, both through existing writers: `materialized_quote_id` (via `repository.save`) and,
  through the state machine, `status = activated` + `activated_at`.

### Value Objects

- **NegotiatedItemPrice** (conceptual, not a class): a base-currency amount on a proposal item that
  becomes a quote item's `custom_price` **after** `PriceCurrency::convert()` to the store's display
  currency. The base integrity is not asserted on the way in — it is asserted after the full collect,
  in base currency, where display-currency rounding cannot reach it.

- **VerificationResult** (conceptual): pass, or a mismatch carrying the two numbers it compared. The
  comparison is `base_subtotal + fee_segment_base == grand_total`, in base currency, at monetary
  precision (see ddd-02 — there is no single canonical framework float utility, so an explicit epsilon
  is specified). A mismatch is not a return value the caller inspects; it is a thrown domain exception
  that triggers the rollback.

- **TransitionContext::customer(customerId)** (existing): who is activating. Built by `ActorResolver`
  from the authenticated user context, never passed in (ADR-010). Carries the actor for both the
  `salesproposal_activated` event and any blocked-attempt audit line.

### Aggregates

- **Proposal aggregate** — root `Proposal`, members items + fees. Invariant this bolt must preserve:
  **money is derived, never accepted** (ADR-004). The materializer never writes `grand_total`; it reads
  it and checks the quote against it. The two writes it does make (`materialized_quote_id`, and status
  via the machine) go through the aggregate's only door, the repository, and its only status writer, the
  state machine.

- **Quote** (Magento's aggregate, not ours) — built only through core service contracts
  (`CartManagementInterface`, `CartRepositoryInterface`) and the quote's own `addProduct` /
  `setCustomPrice` / `collectTotals`. The module never writes `quote`/`quote_item` rows directly, and
  never re-implements a total; Magento stays the pricing engine.

### Domain Events

- **salesproposal_activated** — Trigger: a verified materialization commits. Payload:
  `ProposalActivatedPayload(proposalId, actorType, actorId, occurredAt, quoteId)`. **Dispatched by the
  state machine, not by the materializer** — the materializer never dispatches a lifecycle event
  itself. `quoteId` is present because `materialized_quote_id` is set before the transition runs
  (StateMachine reads `getMaterializedQuoteId() ?? context->getQuoteId()`).

- **salesproposal_modification_blocked** — Trigger: activation refused because a SKU is not salable in
  the requested qty (story 002). Payload: `ProposalModificationBlockedPayload(proposalId, actorType,
  actorId, occurredAt, quoteId=null, operation='enable')`. `quoteId` is null: no quote exists yet, so
  the payload names the proposal, the same shape `ProposalManagement::assertDraft` already uses for a
  refused draft mutation. This is what makes the out-of-stock refusal audited (FR-15) and observed
  (FR-14) rather than a silent 4xx.
  *(Design decision — whether the currency / tax-inclusive / expiry refusals should ALSO dispatch this
  event is an open question in ddd-02; story 002 mandates it only for the salability case.)*

- No new event types are introduced. The audit observer already subscribed to both events (bolt 003)
  writes the JSON line; the domain emits, the audit listens (ADR-007).

### Domain Services

**`ProposalMaterializer`** (`Vendor\SalesProposal\Model\Materializer\ProposalMaterializer`)
Operations: `materialize(int $proposalId): CartInterface`.
Dependencies: `ProposalRepositoryInterface`, `ActorResolver`, `StateMachine`, `ExpiryChecker`,
`ActivationPreflight` (below), `QuoteBuilder` (below), `TotalVerifier` (below),
`Magento\Framework\App\ResourceConnection` (the atomicity boundary), and the two core quote contracts.
It coordinates; the arithmetic and the core calls live in the collaborators, so that each has one
reason to change and the coordinator reads like the sequence above. Cyclomatic complexity stays low
because each phase is one method call.

**`ActivationPreflight`** (`…\Model\Materializer\ActivationPreflight`)
Operations: `assertCanMaterialize(ProposalInterface $proposal): void`.
Dependencies: `StoreManagerInterface`, `Magento\Tax\Model\Config`, `ExpiryChecker`, the MSI
`IsProductSalableForRequestedQtyInterface` + `StockResolverInterface`, the event manager (for the
salability block event), `ActorResolver`. Runs the five gates in order (status, expiry, currency, tax
config, salability), all **before** the transaction opens, so a refusal leaves zero state behind. This
is the "one service decides, callers delegate in ≤3 lines" rule (`.claude/CLAUDE.md`) applied to
activation eligibility: REST (bolt 009) and Hyvä (bolt 013) both reach materialization through this one
gate, not their own copies.

**`QuoteBuilder`** (`…\Model\Materializer\QuoteBuilder`)
Operations: `buildFor(ProposalInterface $proposal): CartInterface` (deactivate current cart, create a
fresh one, add items with converted custom prices in sort order, save).
Dependencies: `CartManagementInterface`, `CartRepositoryInterface`, `PriceCurrencyInterface`,
`ProductRepositoryInterface`, `StoreManagerInterface`. It is the only place that calls
`setCustomPrice()` in production — the seam the item-repository guard (bolt 010) exists to defend.

**`TotalVerifier`** (`…\Model\Materializer\TotalVerifier`)
Operations: `verify(CartInterface $quote, ProposalInterface $proposal): void` — recollect, read
`base_subtotal` and the fee segment's base amount off the shipping address, compare against
`grand_total` at monetary precision, throw on mismatch.
Dependencies: `PriceCurrencyInterface` (for `round()`). It re-implements no total: it reads Magento's
own collected numbers and asserts an equality. This is the black-box check story 003 demands.

### Repository Interfaces

No new repository. The bolt uses:

- **`ProposalRepositoryInterface`** — `get(id)` (load with items), `save(proposal)` (link
  `materialized_quote_id`; also the purge that makes the fee lookup see the proposal),
  `getByQuoteId(quoteId)` (indirectly — the fee collector and the guard call it once the link exists).
- **`CartRepositoryInterface`** / **`CartManagementInterface`** (core) — quote lifecycle, service
  contracts only.

### Ubiquitous Language

- **Materialize**: build the native quote an accepted proposal is checked out through, and move the
  proposal to `activated`. One verb, one transaction.
- **Pre-flight**: the eligibility gates run before any quote is built. A pre-flight refusal is a
  clean "no" — no cart, no status change, no half-state.
- **Post-flight verification**: the equality `base_subtotal + fee segment == grand_total`, asserted
  after a real full `collectTotals()`. The check that makes materialization safe.
- **The negotiated money**: `Σ(qty × negotiated_price) + Σ(fees)`, base currency, pre-tax, no shipping.
  What the module protects; what the verification pins. Tax and shipping are Magento's to add on top.
- **Converted custom price**: a negotiated base price passed through `PriceCurrency::convert()` and set
  as the quote item's `custom_price` in display currency. Base integrity is re-checked after collect.
- **Leaves zero trace**: the property a refusal (pre-flight) or a rollback (post-flight) guarantees —
  no materialized quote, no linkage, no status change, and the customer's previous cart still usable.

### Story Coverage

- ✅ **001-materializer-quote-build**: `QuoteBuilder` (deactivate-kept, create, converted custom prices
  in sort order), linkage via `repository.save`, transition via `StateMachine`; fees ride the bolt-006
  collector once linked. Every AC mapped in ddd-02's verification list.
- ✅ **002-activation-preflight-checks**: `ActivationPreflight` — status, expiry (ADR-009), currency
  snapshot, tax-exclusive gate (ADR-012), MSI salability with audited + observed block, all before the
  transaction. Never reduces qty.
- ✅ **003-total-verification-rollback**: `TotalVerifier` + the single `ResourceConnection` transaction
  wrapping build → link → verify → transition; any throw rolls back everything, previous cart left
  usable, domain exception to the caller.

### Deliberately NOT in this bolt (bolt 008 seams)

- **Idempotent re-enable** (story 004): the `activated` branch of `materialize()` — switch the existing
  cart back to active, or **re-materialize when the cart is gone** (ADR-013). This design keeps the
  `open`-only path clean so bolt 008 adds a branch, not a rewrite.
- **Order-placed observer** (story 005): `activated → ordered`, store `order_id`. Not touched here.
- **`ProposalManagement::enable()` wiring** (bolt 009): the customer endpoint that records
  `terms_accepted_at` and calls `materialize()`. The materializer's contract carries no `accept_terms`,
  so terms handling stays in `enable()`; whether terms stamping should share this transaction is an
  open question in ddd-02.
</content>
</invoke>
