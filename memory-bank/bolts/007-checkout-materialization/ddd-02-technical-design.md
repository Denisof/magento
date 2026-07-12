---
stage: design
bolt: 007-checkout-materialization
created: 2026-07-12T23:55:00Z
---

## Technical Design: checkout-materialization (bolt 007)

The materializer is a coordinator over Magento's own quote engine. It writes no total, no tax and no
`quote`/`quote_item` row directly; it sets `custom_price`, links the proposal, asks Magento to collect,
and checks the one number the module exists to protect. Everything below names the real core seam it
rides on — verified against the installed 2.4.7 in `vendor/magento/`, with `file:line`, because on
this project a claim about core is only as good as the line it points at.

Scope: stories **001 / 002 / 003** — first activation (`open → activated`). Idempotent re-enable and the
order observer are bolt 008 and appear here only as forward seams.

### Architecture Pattern

**A domain service that orchestrates core service contracts, split into a coordinator plus three
single-purpose collaborators, all wrapped in one explicit DB transaction.** Not a plugin, not an
observer: activation is an imperative use case with a hard atomicity requirement, and the only caller
is the customer enable path (bolt 009). The split (`ActivationPreflight`, `QuoteBuilder`,
`TotalVerifier` under a `ProposalMaterializer` coordinator) keeps each class under the complexity bar
and gives the pre-flight gate a single home that REST and Hyvä both delegate to, as `.claude/CLAUDE.md`
requires for cross-cutting "is this allowed" decisions.

Why a manual transaction rather than letting each repository manage its own: the atomicity unit spans
**three aggregates on the same connection** — the customer's old cart (deactivated), the new quote
(created + items), and the proposal (linked + transitioned). Story 003 is explicit that a rollback must
also undo the old-cart deactivation, so the boundary has to enclose all of them. Magento's PDO adapter
nests transactions by level counter, so the inner `CartRepository::save` and `ProposalRepository::save`
participate and only the outermost `commit()` is durable — the same mechanism the integration-test DB
isolation relies on.

### Layer Structure

```text
┌─────────────────────────────────────────────────────────────┐
│ Presentation    (bolt 009 REST / bolt 013 Hyvä — NOT here)   │
│                 ProposalManagement::enable() → materialize() │
├─────────────────────────────────────────────────────────────┤
│ Application /   ProposalMaterializer  (implements            │
│ Domain service   MaterializerInterface) — the sequence +     │
│                  the transaction boundary                    │
│                 ├ ActivationPreflight  (the five gates)      │
│                 ├ QuoteBuilder         (core quote calls)    │
│                 └ TotalVerifier        (the equality check)  │
├─────────────────────────────────────────────────────────────┤
│ Domain          StateMachine (status writer, ADR-008),       │
│                 ExpiryChecker (ADR-009), ActorResolver        │
│                 (ADR-010), ProposalRepository (ADR-004/005)   │
├─────────────────────────────────────────────────────────────┤
│ Infrastructure  core CartManagement / CartRepository / Quote,│
│                 PriceCurrency, Tax\Config, MSI salability,    │
│                 ResourceConnection (atomicity), bolt-006      │
│                 ProposalFee collector (reads fees, we don't)  │
└─────────────────────────────────────────────────────────────┘
```

### The core seams, with line references

**Quote creation — reuse the contract, but deactivate first.**
`CartManagementInterface::createEmptyCartForCustomer($customerId)`
(`vendor/magento/module-quote/Api/CartManagementInterface.php:37`) is the contract, but its impl
`QuoteManagement::createCustomerCart()`
(`vendor/magento/module-quote/Model/QuoteManagement.php:383-396`) **reuses the customer's existing
active cart** — it calls `getActiveForCustomer()` first (`:386`) and only creates a fresh quote on
`NoSuchEntityException` (`:390`). That is exactly the wrong default for us: we must not overwrite the
customer's shopping cart, we must keep it and build a *separate* one. So the order is load-bearing:

1. `CartRepositoryInterface::getActiveForCustomer($customerId)`
   (`.../Api/CartRepositoryInterface.php:64`) → if present, `setIsActive(0)`
   (`Quote.php:625`) and `CartRepository::save()`. This is the deactivate-kept step, and it is the same
   move core itself makes in `QuoteManagement::assignCustomer` (`QuoteManagement.php:339-340`). If no
   active cart, `getActiveForCustomer` throws `NoSuchEntityException` (`QuoteRepository.php:194-196`) —
   caught, nothing to deactivate (story 001 edge case "no active cart").
2. **Now** `createEmptyCartForCustomer($customerId)` — with the old cart deactivated,
   `createCustomerCart`'s `getActiveForCustomer` throws and it builds a genuinely fresh active quote
   (`QuoteManagement.php:390`), saving it (`:309`, which runs a `collectTotals()` on the empty cart via
   `SaveHandler.php:146`). Returns the new cart id.
3. `CartRepositoryInterface::get($cartId)` (`:22`) to load it for item building.

This uses only the service contracts story 001 mandates; no direct `quote` table write.

**Items + converted custom price.**
`Quote::addProduct($product, $qty)` (`vendor/magento/module-quote/Model/Quote.php:1629`) returns the
`Item` on success (`:1717`) or a **string/Phrase error** on failure (`:1657-1658`) — the builder must
type-check the return (the harness asserts `instanceof Item` for exactly this reason,
`QuoteTotalsIntegrationTestCase.php:132`). Price conversion:
`PriceCurrencyInterface::convert($amount, $store)`
(`vendor/magento/framework/Pricing/PriceCurrencyInterface.php:27`) → default impl
`Directory\Model\PriceCurrency::convert()` (`:51-58`) converts the store's base currency to its
**current/display** currency; with the store passed as scope it is deterministic and it is rate 1.0
when display == base (story 001 edge case). Set both:
`AbstractItem::setCustomPrice()` (`.../Model/Quote/Item/AbstractItem.php:548`) and the magic
`setOriginalCustomPrice()` (declared `@method`, `Model/Quote/Item.php:59`). `custom_price` overrides the
catalog price at `AbstractItem::getCalculationPrice():429-430` and `getBaseCalculationPrice():468-473`;
`calcRowTotal()` (`:406-416`) uses the original-custom-price path to build `base_row_total`, which is
what `base_subtotal` sums. The product must be in super mode
(`item.getProduct()->setIsSuperMode(true)`, as the harness does at
`QuoteTotalsIntegrationTestCase.php:139`) or core re-prices the line from the catalog.

**Sort order** (story 001 AC5): iterate `proposal.getItems()` — the repository already returns them
ordered by `sort_order` then `item_id` (`ProposalRepository::loadItems():411-413`) — and call
`addProduct` in that order; quote item order follows insertion.

**The two collects, and why the link sits between them.** `CartRepository::save` runs `collectTotals`
(`SaveHandler.php:146`) while the proposal is not yet linked, so the bolt-006 fee collector takes its
ordinary-cart early return and `ProposalRepository::getByQuoteId` **caches the negative answer**
(ADR-005). We then set `materialized_quote_id` and `ProposalRepository::save()`, whose `purgeIdentity`
drops that cached "no proposal for this quote" (`ProposalRepository.php:530-549`) — the harness documents
this exact dance (`QuoteTotalsIntegrationTestCase.php` class docblock). Re-collecting requires clearing
`totals_collected_flag` first, because `Quote::collectTotals()` returns immediately when it is set
(`Quote.php:2019-2021`, set at `:2026`); `SaveHandler` already set it. So: `quote.setTotalsCollectedFlag(false)`,
`quote.getShippingAddress()->setCollectShippingRates(true)`, `quote.collectTotals()` — exactly
`QuoteTotalsIntegrationTestCase::recollect()` (`:215-220`), which is also what a real checkout request
does on every step.

**Reading the verified numbers.** After collect, `Quote::collectTotals()` copies the address total
data onto the quote (`Quote.php:2024`, `addData($total->getData())`), and `TotalsCollector::collect()`
accumulates each address's `base_subtotal` into the quote total (`TotalsCollector.php:163`). The fee
segment base amount is read off the shipping address under `base_salesproposal_fee_amount` — the
collector wrote it there via `Total::setBaseTotalAmount(COLLECTOR_CODE, …)`, and
`QuoteTotalsIntegrationTestCase::feeBaseAmount()` (`:248-251`) is the canonical reader. So:

```text
verified = round(quote.getBaseSubtotal() + shippingAddress.getData('base_salesproposal_fee_amount'))
expected = proposal.getGrandTotal()
```

**No address or carrier is required for this check.** The proposal carries no addresses (ADR-012) and
the customer has not reached checkout, but items still land on the shipping assignment for a physical
quote, so `base_subtotal` and the fee segment both compute. Tax needs a jurisdiction and shipping needs
a carrier — neither exists yet, both are zero, and both are **excluded from the comparison by design**.
This is the whole reason ADR-012 pins `base_subtotal + fee` and not `base_grand_total`: the check is
correct *before* the customer chooses anything, and stays correct *after* they do (bolt 006 already
proved the taxed/carried case; this bolt proves the pre-checkout case). Simple physical products only —
a fully virtual quote (no shipping assignment) is out of scope and would need the billing-address path,
noted in IMPROVEMENTS.

**Status write.** `StateMachine::transition($proposal, STATUS_ACTIVATED, $context)`
(`Model/Proposal/StateMachine.php:77`) validates `open → activated` against the matrix, re-checks expiry
(`:145-161`, the ADR-009 backstop), stamps `activated_at` (`:177-179`), saves, and dispatches
`salesproposal_activated` with the quote id (`:210-216`, reading `getMaterializedQuoteId()` which is now
set). The materializer never calls `setStatus` and never dispatches the lifecycle event itself.

### Pre-flight gates (story 002) — `ActivationPreflight`, all before the transaction

1. **Status is `open`.** `proposal.getStatus() === STATUS_OPEN` else `InvalidTransitionException`
   (the contract's declared throw for "status forbids materialization"). The state machine is the
   backstop; this is the clean early refusal.
2. **Not expired (read-time).** `ExpiryChecker::isExpired($proposal)` (`Model/Expiry/ExpiryChecker.php:39`)
   — true only while `open`, inclusive boundary at exactly `expires_at`, UTC string compare (ADR-009).
   Refuse with `ProposalValidationException(ErrorCode::PROPOSAL_EXPIRED)`.
3. **Currency snapshot matches.** `proposal.getCurrencyCode()` vs
   `storeManager.getStore(proposal.getStoreId()).getBaseCurrencyCode()`
   (`module-store/Model/Store.php:835`). Mismatch → `ProposalValidationException(CURRENCY_MISMATCH)`.
   The snapshot is an integrity check only, never a pricing input (CP1-D).
4. **Store is tax-EXCLUSIVE.** `Tax\Model\Config::priceIncludesTax($storeId)`
   (`module-tax/Model/Config.php:169`, path `tax/calculation/price_includes_tax`,
   const `CONFIG_XML_PATH_PRICE_INCLUDES_TAX:37`). If it returns true → refuse with
   `ProposalValidationException(TAX_INCLUSIVE_NOT_SUPPORTED)`, and the message states *why*: a negotiated
   price here is ex-tax, and a tax-inclusive store makes `base_subtotal` diverge from
   `Σ(custom_price × qty)` so the post-flight would abort every activation (ADR-012, story 002 added
   ACs). This is the assumption made a gate.
5. **Every SKU salable in its qty (MSI).** Resolve the stock:
   `StockResolverInterface::execute(SalesChannelInterface::TYPE_WEBSITE, $websiteCode)`
   (`module-inventory-sales-api/Api/StockResolverInterface.php:25`) → `stock.getStockId()`, where
   `$websiteCode = store.getWebsite().getCode()`. Then per item
   `IsProductSalableForRequestedQtyInterface::execute($sku, $stockId, $qty)`
   (`.../Api/IsProductSalableForRequestedQtyInterface.php:28`) → `ProductSalableResultInterface::isSalable()`
   / `getErrors()` (`.../Api/Data/ProductSalableResultInterface.php:20,25`). Collect **all** failing SKUs
   (story 002 edge case: multiple out of stock → one actionable message, not first-fail). On any failure:
   dispatch `salesproposal_modification_blocked` (quoteId=null, operation `enable`, actor from
   `ActorResolver`), then throw `ProposalValidationException(SKU_NOT_SALABLE)` naming the SKUs. **Qty is
   never reduced** — MSI legacy `cataloginventory` is not read directly (story 002 technical note).

Gates run in this order so the cheap in-memory checks (1–4) refuse before the MSI queries (5).

### Sequence & the transaction boundary (stories 001 + 003)

```php
// ProposalMaterializer::materialize(int $proposalId): CartInterface
$proposal = $this->proposalRepository->get($proposalId);
$this->preflight->assertCanMaterialize($proposal);          // outside the transaction

$connection = $this->resourceConnection->getConnection();
$connection->beginTransaction();
try {
    $quote = $this->quoteBuilder->buildFor($proposal);      // deactivate-kept, create, custom prices, save
    $proposal->setMaterializedQuoteId((int) $quote->getId());
    $this->proposalRepository->save($proposal);             // links + purges the negative fee lookup
    $this->totalVerifier->verify($quote, $proposal);        // recollect + equality; throws on mismatch
    $this->stateMachine->transition(                        // open → activated, stamps + dispatches
        $proposal,
        ProposalInterface::STATUS_ACTIVATED,
        $this->actorResolver->resolve()
    );
    $connection->commit();
} catch (\Throwable $e) {
    $connection->rollBack();
    $this->onRollback($proposal, $e);                       // in-memory linkage + cache hygiene, see risks
    throw $this->asDomainException($e);                     // NoSuch / Validation / InvalidTransition — chained
}
return $quote;
```

`beginTransaction`/`commit`/`rollBack` on the shared connection is the one place transaction control
lives; it is not raw SQL and needs no resource-model justification — it is the atomicity seam story 003
mandates. Rollback undoes, in one shot: the old-cart deactivation, the new quote + items, the linkage,
and (if reached) the status write — leaving the customer's previous cart active and usable (story 003
AC4). The caller receives a domain exception with an actionable message and a chained cause.

### Float comparison (story 003)

There is **no single canonical framework float-comparison utility** in Magento — the story's phrasing
is aspirational. The design is explicit instead: `proposal.grand_total` is stored at 4-decimal
precision (`ProposalRepository::recomputeTotals():465,474` — `round(…, 4)`), so the verifier rounds both
sides with `PriceCurrencyInterface::round()` and asserts `abs($verified - $expected) <= 0.0001`. Never
`==` on floats. The epsilon is half the aggregate's least significant digit, so genuine drift (a wiped
`custom_price`, a stacked discount, an uncollected fee — all of which move `subtotal + fees` by whole
cents) fails loudly while sub-precision rounding noise passes (story 003 edge cases).

### Error vocabulary (additive to `Model/ErrorCode.php`, ADR-011)

New codes, all additive: `CURRENCY_MISMATCH = 'currency_mismatch'`,
`TAX_INCLUSIVE_NOT_SUPPORTED = 'tax_inclusive_not_supported'`, `SKU_NOT_SALABLE = 'sku_not_salable'`,
`PROPOSAL_EXPIRED = 'proposal_expired'`, `TOTAL_MISMATCH = 'total_mismatch'`. Carried by
`ProposalValidationException`; the webapi-area mapper (ADR-011) turns them into 400/409 at the edge in
bolt 009. Wrong-status uses `InvalidTransitionException` per the `MaterializerInterface` contract.

### DI & configuration

- **`etc/di.xml`**: `<preference for="Vendor\SalesProposalApi\Api\MaterializerInterface"
  type="Vendor\SalesProposal\Model\Materializer\ProposalMaterializer" />` — the preference ships with
  its implementation now (ADR-001; ADR-001's own note lists "materializer → bolt 007"). No constructor
  argument wiring is needed beyond type-hints; MSI and tax contracts resolve to their core preferences.
- No `db_schema.xml` change: `materialized_quote_id`, `activated_at`, `terms_accepted_at` already exist
  on `sales_proposal` (bolt 002); no core table is touched (ADR-012/013).
- No new event declaration: `salesproposal_activated` and `salesproposal_modification_blocked` are
  already dispatched and already observed by the audit listener (bolt 003).

### Security

- **Actor is resolved, not passed** (ADR-010): `ActorResolver` derives the customer from
  `UserContextInterface`; an unresolvable identity refuses the whole operation. The `activated` audit
  line's "who" is exactly this customer.
- **Ownership**: the enable endpoint (bolt 009) asserts the caller owns the proposal before reaching
  the materializer; the materializer trusts that boundary but resolves the acting identity itself, so a
  mis-wired route cannot forge an actor.
- **Input validated at the service layer** (not only the API): all five gates live in
  `ActivationPreflight`, shared by REST and Hyvä.
- **No price trust**: the negotiated prices come from the aggregate, not the request; `grand_total` is
  the repository's recomputed value; the quote total is Magento's own collected value. Nothing
  monetary is client-supplied.

### NFR / performance

- **Query cost**: `get()` = 2 queries (root + items, identity-mapped). Pre-flight adds one currency
  read (store already loaded), one tax-config read (cached), and one MSI salability call per item
  (batchable per stock; N items = N salable checks — acceptable for a hand-composed proposal, and MSI
  is the mandated API). No N+1 across a page (there is no page — one proposal).
- **The fee lookup is request-cached** (ADR-005): the collector's two collects share one cached
  positive answer after the link+purge.
- **The transaction is short**: build + collect + one equality + one status write; no external calls
  inside it except the quote/DB work Magento already does at checkout.

### Integration points

| Integration | Type | Seam |
|---|---|---|
| Quote lifecycle | core service contract | `CartManagement`/`CartRepository` |
| Price conversion | core service | `PriceCurrencyInterface::convert` |
| Tax config gate | core model | `Tax\Model\Config::priceIncludesTax` |
| Salability | MSI service contract | `IsProductSalableForRequestedQty` + `StockResolver` |
| Fees in totals | bolt-006 collector | reads `getByQuoteId`; we only link + collect |
| Status + event | domain | `StateMachine::transition` |
| Atomicity | infrastructure | `ResourceConnection` transaction |

---

## Verification list (Stage 5 exit checks — an integration author can run these literally)

Build on `QuoteTotalsIntegrationTestCase` (it already assembles a real negotiated, taxed, carried cart
through the SHARED repository). New tests drive the real `ProposalMaterializer`, not a hand-built quote.

1. **Deactivate-kept + fresh cart (story 001 AC1).** Customer has an active regular cart. After
   `materialize()`: the old cart row still exists with `is_active = 0`; a new active quote exists;
   `proposal.materialized_quote_id` equals the new quote id; `proposal.status = activated`;
   `activated_at` is set.
2. **No active cart (story 001 edge).** Same, with no pre-existing cart: no deactivation attempted, a
   quote is created and activated normally.
3. **Converted custom price, differing display currency (story 001 AC2, FR-6).** Store display
   currency ≠ base. After `materialize()` and a full `collectTotals()`, each `quote_item.base_price`
   (and `base_row_total`) equals the negotiated **base** price; the display `price` is the converted
   value.
4. **Rate 1.0 (story 001 edge).** Display == base: prices land unchanged, still through
   `PriceCurrency::convert()` (one code path).
5. **Sort order (story 001 AC5).** Items with mixed/duplicate `sort_order` appear on the quote in the
   proposal's deterministic order; no item dropped; quantities match.
6. **Fee-inclusive negotiated invariant, pre-checkout (story 001 AC3 + story 003 AC1/AC5, ADR-012).**
   Proposal with a taxable fee, **no address/carrier chosen** (materialization time):
   `round(quote.base_subtotal + shippingAddress['base_salesproposal_fee_amount']) == proposal.grand_total`.
   Activation succeeds.
7. **The same invariant survives checkout (story 003 corrected ACs, ADR-012).** Then select a shipping
   address + `flatrate_flatrate` and re-collect: the equality in check 6 still holds, while
   `quote.base_grand_total` now **exceeds** `grand_total` by exactly tax + shipping — and activation had
   already succeeded. (This is the case bolt 006 proved for a hand-built quote; here it is proved for a
   materializer-built one.)
8. **Status only via the state machine (story 001 AC4).** `salesproposal_activated` is dispatched
   exactly once with the quote id; the audit log gains one `activated` JSON line; the materializer sets
   no status field itself (assert by observing the event, not by white-box).
9. **Currency drift refused (story 002 AC1).** Proposal `currency_code` ≠ store base currency:
   `ProposalValidationException` with `currency_mismatch`; no quote created; status unchanged.
10. **Tax-inclusive store refused (story 002 added AC).** `price_includes_tax = 1`:
    `ProposalValidationException` with `tax_inclusive_not_supported`; message explains the ex-tax
    meaning; nothing materialized. And with `= 0` the gate passes.
11. **Out-of-stock blocked, audited, observed, qty untouched (story 002 AC2).** A SKU not salable in
    its qty: `ProposalValidationException` with `sku_not_salable` naming the SKU(s); one
    `salesproposal_modification_blocked` event (quoteId null); one audit line; **no quote, and the
    proposal item qty is unchanged**. Multiple out-of-stock SKUs → all named in one message.
12. **Expired-before-cron refused (story 002 AC3).** `open` proposal whose `expires_at` has passed but
    the sweep has not run: refused via `ExpiryChecker`, actionable error, nothing materialized. Boundary
    exactly-now is rejected.
13. **Wrong status refused (story 002 AC4).** `draft`/`revoked`/`ordered`/`expired`:
    `InvalidTransitionException`, nothing materialized.
14. **Post-flight mismatch → full rollback (story 003 AC1/AC2).** Force a drift (e.g. a fixture whose
    collected `subtotal + fee` ≠ `grand_total`): the whole operation aborts — no quote row persists,
    `materialized_quote_id` is null, status still `open`, and the previously active cart is active
    again. Caller gets `ProposalValidationException(total_mismatch)`.
15. **Mid-sequence throw → same rollback (story 003 AC3).** An exception injected after linkage but
    before commit leaves no quote, no linkage, no status change — no orphaned linkage (story 003 edge).
16. **Cart-rule drift is caught (story 003 AC3, ADR-012).** With an active site-wide cart rule, the
    bolt-006 `no_discount` exclusion holds so the negotiated total is intact and activation succeeds;
    if the exclusion were removed, check 14's mismatch fires — verify by asserting the total equality,
    which the discount would break.
17. **Missing fee collector → safe rollback (story 003 edge).** If the fee segment fails to collect,
    `subtotal + fee(=0) ≠ grand_total` → mismatch → rollback. No silent fee loss.
18. `setup:upgrade`, `setup:di:compile`, PHPCS PSR-12 green; the existing suite (460 tests as of bolt
    006) stays green.

---

## ADR candidates (do NOT edit decision-index.md — for the human at the gate)

1 - **Materialization atomicity vs. dispatch-after-commit (ADR-007 interaction).** The whole sequence
runs in one outer transaction so that a failure leaves zero trace (story 003, the stronger constraint —
a half-materialized quote is a security hole, not a lost record). But `StateMachine::transition`
dispatches `salesproposal_activated` immediately after its *nested* save, which is **before** the outer
`commit()`. ADR-007 promises events fire only after the durable commit. The residual window is one
statement wide — only a failure of the final `commit()` (deadlock, connection loss) could make the
event a lie — which is the same "small dual-write gap" ADR-007 already tolerates. This trade-off
(atomicity wins; the deviation is bounded to final-commit failure) deserves recording, because a future
reader will otherwise either "fix" it by moving the transition outside the transaction (re-opening the
half-materialized hole) or by suppressing the dispatch (breaking the audit trail). **Recommend an ADR.**

2 - **Where `terms_accepted_at` is stamped, and whether it shares the transaction.** FR-6 says the
service records `terms_accepted_at` before materialization; the `MaterializerInterface` contract carries
no `accept_terms`, so `ProposalManagement::enable()` (bolt 009) must stamp and save it *outside* this
transaction. A rolled-back materialization then leaves `terms_accepted_at` set on a still-`open`
proposal. Harmless (re-enable re-stamps) but slightly untidy. Worth a one-line decision at the bolt-009
gate rather than an ADR now — flagged so it is not discovered late.

---

## Open questions for the design gate

1. **Blocked-event scope.** Story 002 mandates the audited `salesproposal_modification_blocked` event
   only for the **salability** refusal. Should the currency-drift, tax-inclusive and expiry refusals
   also be audited as blocked attempts (FR-15 says "every blocked attempt")? The design currently
   audits only salability (per the story) and returns the others as validation errors logged
   operationally. Decision needed: extend the blocked event to all pre-flight refusals, or keep it to
   salability.

2. **In-memory identity-map hygiene on rollback (risk).** After `ProposalRepository::save` links the
   quote, the proposal is registered in the `byQuoteId`/`byId` maps and the object holds
   `materialized_quote_id` in memory. The outer `rollBack()` undoes the DB but not the in-memory maps,
   so a *same-request* re-read would see a link the database no longer has. Under php-fpm the request
   ends and `ResetAfterRequestInterface` clears it; the enable flow is single-shot, so no same-request
   re-read occurs today. The design's `onRollback()` sets `proposal.setMaterializedQuoteId(null)` in
   memory, but cannot reach the private map key. Is that acceptable, or should `ProposalRepository`
   expose a narrow `invalidate(int $quoteId)` for the rollback path? (Bolt 008's re-enable, which reads
   linkage repeatedly, makes this more pressing.)

3. **Manual `ResourceConnection` transaction vs. the ADR-007 dispatch order** — the resolution of
   ADR-candidate 1 above. If the gate prefers strict dispatch-after-commit, the alternative is a
   compensating delete of the quote on transition failure, which story 003 explicitly excludes
   ("compensation … out of scope"). Confirm atomicity-first is the accepted posture.

4. **Verification without a shipping assignment.** The design asserts `base_subtotal` and the fee
   segment compute for a physical quote with no address chosen (items land on the shipping assignment).
   This holds for simple physical products (bolt scope). Confirm the fully-virtual case is out of scope
   and belongs in IMPROVEMENTS, rather than needing a billing-address verification branch now.
</content>
