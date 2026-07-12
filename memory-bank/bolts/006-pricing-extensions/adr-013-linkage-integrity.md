---
bolt: 006-pricing-extensions
created: 2026-07-12T17:00:00Z
status: accepted
superseded_by: null
---

# ADR-013: Linkage integrity — no foreign keys into core, an ordered proposal cannot be deleted, and a deleted proposal takes its cart with it

## Context

The proposal aggregate points at two core entities by plain integer column:
`materialized_quote_id → quote.entity_id` and `order_id → sales_order.entity_id`. Three questions
follow, and the module had answered none of them.

**1. Should those links be real foreign keys?** The database would then enforce the integrity we are
otherwise enforcing in PHP, which is normally the better place for it.

**2. Can a proposal be deleted?** `ProposalRepositoryInterface::delete()`/`deleteById()` are part of
the FR-4 contract and were, until now, unconditional.

**3. How does an *order* find its proposal?** The link is one-way (proposal → order). An order — the
legally meaningful document, the one that outlives everything — could not name the offer it came
from. Its `base_grand_total` contains a negotiated fee whose explanation lives in a row the order
does not reference.

## Decision

**1. No foreign keys into core tables. `materialized_quote_id` and `order_id` stay plain indexed
columns.**

**2. Deletion, precisely:**

| The proposal… | delete() |
|---|---|
| has an `order_id` | **REFUSED** (`CouldNotDeleteException`) |
| has no order | **allowed — and its materialized quote is deleted with it** |

**3. The order references the proposal through extension attributes, not a column:**
`OrderInterface::getExtensionAttributes()->getSalesProposalId()` and `->getSalesProposal()`,
populated by a plugin on `OrderRepositoryInterface` and **batch-loaded** on `getList()` so the admin
order grid does not N+1. Backed by a new `SALES_PROPOSAL_ORDER_ID` index and a request-cached,
negative-cached `getByOrderId()` — the same shape as `getByQuoteId()`.

**Resulting invariant: a materialized quote exists only while its proposal exists.** There is never a
locked cart with no offer behind it.

## Rationale

### Why no FK into `quote` — the concrete reason, not the dogmatic one

`Magento\Sales\Cron\CleanExpiredQuotes` **deletes old quotes on a schedule.** So an FK from
`sales_proposal.materialized_quote_id` into `quote` would be one of two disasters:

- `ON DELETE CASCADE` → **the nightly quote-cleanup cron silently deletes negotiated offers.**
- `RESTRICT` → **quote cleanup fails**, store-wide, forever.

And the evidence that this is not our idiosyncrasy: **exactly one module in the entire codebase has a
foreign key into `quote` — `Magento_Quote` itself**, for its own child tables. Not one of the dozens
of other core modules that reference quotes does it. The quote table is *ephemeral by design*, and
anything hard-linked to it inherits that ephemerality.

The same reasoning applies more weakly to `sales_order` (orders are not routinely deleted, but they
*can* be), and the standing rule — "do not modify core Magento tables and do not add new tables with
foreign keys into core tables" — covers both.

### Why the delete rule could not be enforced by an FK anyway

"A proposal with an order cannot be deleted" is a constraint on deleting **our** row. A foreign key
constrains the *child*, not the parent — for the database to refuse it, the reference would have to
live on `sales_order`, which is the core column decision 3 exists to avoid. So enforcement is
application-level, at the repository, which is defensible precisely because **the repository is the
single door in and out of the aggregate** — no other class touches the resource models, and that has
been true and tested since bolt 002.

### Why an ordered proposal cannot be deleted

The order's `base_grand_total` includes the proposal's fee (it flows through the quote → order copy
of the total). The fee's *explanation* — the label, the negotiated lines, the PO reference — lives on
the proposal and is read through the new extension attribute. Delete the proposal and the order keeps
a charge it can no longer account for. An ordered proposal is history, and history is not deletable.

It costs nothing: `ordered` is terminal (the state machine has no transition out), and items and fees
have been immutable since `open`. **The proposal already IS the order's snapshot** — frozen by
construction — which is why no snapshot table is needed. A catalog product is copied onto
`sales_order_item` because a product is *mutable*; a proposal is not.

### Why deleting a proposal must take its cart with it

This is the part that turns a data-hygiene rule into a security one.

The cart lock guard decides whether a quote is locked by asking `getByQuoteId()`. Delete an
`activated` proposal and that answer becomes `null` — **the customer's materialized cart is no longer
locked.** They can then change a quantity, and core's `Quote\Item\Updater` silently wipes
`custom_price` on a qty change. One delete call would drop the negotiated prices out of a live cart:
a way to defeat the entire module from the outside.

Cascading the delete closes it completely. No proposal ⇒ no cart ⇒ nothing to unlock and nothing to
wipe. The customer whose offer was withdrawn finds an empty cart, which is the truth.

Note what this does **not** say. Magento may delete the *quote* whenever it likes — cron, admin,
expiry — and that is fine: the proposal stays `activated` with a dead link, and there is no cart left
to unlock. The relationship is deliberately asymmetric, because the two entities have different
lifetimes.

**Consequence for FR-6**: re-enable must therefore **re-materialize when the cart is gone**, not
merely "switch the existing cart back to active". The original wording assumed the cart is always
still there. It is not.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| FK `materialized_quote_id → quote` (CASCADE) | DB-enforced integrity | `CleanExpiredQuotes` would delete proposals as a side effect of routine cron | Catastrophic, and silent |
| FK (RESTRICT) | DB-enforced integrity | Breaks Magento's quote cleanup store-wide | Breaks the platform to protect our rows |
| Column `salesproposal_id` on `sales_order` | Queryable in SQL; survives module removal; grid-filterable | Modifies a core table, which the standard forbids | Would need the standard amended; extension attributes give the reference without it |
| Snapshot table frozen at order placement | Order survives proposal deletion entirely | A second source of truth for an *immutable* fact; one more table — the denormalization this project exists to cure | The proposal is already the snapshot; revisit only if a real erasure/retention requirement appears |
| Allow deleting an ordered proposal; degrade the order's fee line | Deletion always possible (GDPR) | An old order becomes partly unexplainable while still charging for it | Money you cannot explain is worse than data you cannot delete |
| Leave delete unconditional (the status quo) | Nothing to write | Deleting an activated proposal unlocks a live cart and lets a qty change wipe the negotiated prices | A remote-controlled hole in the module's central guarantee |

## Consequences

### Positive

- A locked cart cannot be orphaned into an unlocked one — the central guarantee has no delete-shaped hole
- The order can name its offer, in the API, without a core column
- No FK means Magento's quote cleanup keeps working, and our proposals survive it
- No snapshot table, no second source of truth

### Negative

- **A proposal with an order can never be deleted.** If a retention or erasure requirement appears,
  it will have to be satisfied by anonymising the proposal in place, or by deleting the order too —
  not by deleting the proposal alone. Recorded in IMPROVEMENTS.md.
- Deleting a proposal silently empties the customer's cart. That is the correct behavior (the offer
  was withdrawn) but it is a surprise if the customer is mid-checkout, and the UI cannot warn them.
- The order → proposal read costs one extra indexed query per order view (request-cached; batched for
  the grid).

### Risks

- The repository is the single door, but it is a door in *code*, not in the schema: a direct SQL
  DELETE, or a future class that reaches past the repository into the resource model, would bypass
  the rule. Mitigated by the repository being the only holder of the resource models — and by an
  integration test that asserts the refusal against a real database.

## Related

- **Requirements**: FR-4 (repository contract — delete semantics), FR-6 (re-enable must re-materialize a deleted cart; the tax-exclusive pre-flight), FR-7 (the guard, whose decision this protects), FR-9 (order → proposal reference), FR-11 (the fee whose explanation lives on the proposal)
- **Stories**: 005-proposal-repository (unit 001); 004-idempotent-re-enable, 005-order-placed-observer (unit 003); 001-cart-lock-guard-service (unit 004)
- **Previous ADRs**: ADR-002 (fees on the aggregate — why the order needs no column), ADR-005 (the identity map this lookup joins), ADR-012 (immutability is about the offer; the money the order carries)
