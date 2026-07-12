---
stage: design
bolt: 004-proposal-management-api
created: 2026-07-12T09:25:00Z
---

## Technical Design: proposal-management-api — services & validation (bolt 004)

### Architecture

```text
  (bolt 005: REST routes)        (unit 007: Hyvä controller)
              └──────────────┬──────────────┘
                             ▼
        Api\ProposalManagementInterface  ── preference (ships HERE, ADR-001)
                             │
                  Model\ProposalManagement          ← the use-case layer, thin
                  ├── Model\Validator\CreateRequestValidator ─┐  first violation wins
                  ├── Model\Validator\ItemRequestValidator  ──┤  → ProposalValidationException(error_code)
                  ├── Model\Actor\ActorResolver  ← UserContextInterface  (the trust boundary)
                  ├── ProposalRepositoryInterface   (unit 001)
                  ├── Proposal\StateMachine         (unit 001 — open/revoke)
                  └── EventManager                  (create only — closes the FR-15 hole)

        Webapi\ErrorProcessor  ←plugin─  Plugin\Webapi\RenderProposalErrors
                                          (domain exception → HTTP status + error_code)
```

### Contracts added to `SalesProposalApi` (ADR-004 — the client-settable surface)

The aggregate must never be a REST input type. So:

- **`Api\Data\ProposalCreateRequestInterface`** — `name`, `customer_id`, `store_id`,
  `customer_reference`, `expires_at`, `fees[]`. **That is the whole client-settable surface.**
  A field not on this interface cannot be set by a client, today or after someone adds a
  column in a year's time — which is the point.
- **`Api\Data\ProposalItemRequestInterface`** — `sku`, `qty`, `negotiated_price`, `sort_order`.
  No `row_total` (derived), no `proposal_id` (comes from the route).
- **`ProposalManagementInterface`** is amended: `create(ProposalCreateRequestInterface)`,
  `addItems(int $proposalId, ProposalItemRequestInterface[] $items)`,
  `removeItem(int $proposalId, int $itemId)`, `open(int)`, `revoke(int)`,
  `enable(int, bool)` *(bolt 009)*.
  **No `$actor` parameter.** The actor is not an argument — an argument can be supplied.
  It is resolved inside, from the token. (This is the single most important signature
  decision in the bolt; see below.)

New composer dependency: `magento/module-authorization` (for `UserContextInterface`).

### The trust boundary — `Model\Actor\ActorResolver`

```php
public function resolve(): TransitionContext   // and createdBy(): array{id:int,type:string}
```

Reads `Magento\Authorization\Model\UserContextInterface` (`getUserId()`, `getUserType()`),
which the webapi framework populates from the authenticated token, and maps:

| `UserContextInterface` | `TransitionContext` |
|---|---|
| `USER_TYPE_ADMIN` (2) | `::admin($id)` |
| `USER_TYPE_INTEGRATION` (1) | `::integration((string)$id)` |
| `USER_TYPE_CUSTOMER` (3) | `::customer($id)` |
| anything else / no id | **throw** `AuthorizationException` — an unattributable state change is refused |

Why the services take **no actor parameter**: a parameter can be passed, and anything that
can be passed will eventually be passed from a request body. `TransitionContext::admin()` is
a public factory with no auth behind it — the domain layer cannot defend itself. Making the
actor un-passable is the only defense that survives a careless caller: there is no argument
to forge. The audit trail's `who` is exactly as trustworthy as this class, and no more.

Refusing the unattributable case matters too: FR-15 wants *who* on every record, so a
transition with no resolvable identity is not "actor unknown" — it is refused.

### `Model\ProposalManagement`

**`create(ProposalCreateRequestInterface $request): ProposalInterface`**

1. `CreateRequestValidator::validate($request)` — throws on the first violation.
2. Build the aggregate: name/customer/store/reference/expiry/fees **from the request**;
   `status = draft` (a literal — the initial state is not a transition, so the state machine
   is not involved); `created_by_*` **from `ActorResolver`**; `currency_code` from
   `StoreManagerInterface->getStore($storeId)->getBaseCurrencyCode()` — the integrity
   snapshot (CP1-D), read from the store, never from the client.
3. `repository->save()` — the repository computes `grand_total` (bolt 002); nothing the
   client sent about money survives.
4. **Dispatch `salesproposal_created`** with `ProposalCreatedPayload`, **after** the save.

Step 4 closes the hole found in Stage 1: the event has a payload class and an audit
subscription, and nothing was firing it, so creation left no audit record. This is the only
service that dispatches directly; every other event belongs to the state machine.

**`addItems(int $id, array $items)` / `removeItem(int $id, int $itemId)`**

`get()` → assert `status === draft` (else `ProposalStateConflictException('proposal_not_draft')`,
**409**) → validate each item → mutate the aggregate's item collection → `save()`.
Totals are recomputed by the repository; a `row_total` in the request is not validated,
it is ignored (ADR-004). `addItems` upserts by SKU (same SKU twice = one line, last qty wins)
— documented, and the alternative (duplicate lines) is what a sales rep would call a bug.

**`open(int $id)` / `revoke(int $id)`**

Three lines each: `get()` → `stateMachine->transition($p, STATUS_OPEN|STATUS_REVOKED,
$actorResolver->resolve())` → return. No status writing, no event dispatching, no swallowing
of `InvalidTransitionException` — `open()` on an open proposal *is* an error (ADR-008).

### Validation

`CreateRequestValidator` / `ItemRequestValidator`, each with one `validate()` and one job.
Rules evaluated in a **fixed, documented order**; the first violation throws. (A caller
fixing errors one at a time must not see them reshuffle.)

| Rule | error_code | HTTP | Notes |
|---|---|---|---|
| customer exists (`CustomerRepositoryInterface`) and belongs to the store's website | `customer_not_found` | 400 | website check via `$customer->getWebsiteId()` vs `$store->getWebsiteId()` |
| store exists | `store_not_found` | 400 | |
| `expires_at` strictly in the future (UTC) | `expiry_in_past` | 400 | **exactly-now is rejected** |
| fee amount ≥ 0 | `fee_negative` | 400 | **0 allowed** |
| SKU exists (`ProductRepositoryInterface`, **batch**) | `sku_not_found` | 400 | one lookup per unique SKU, not per item — no N+1 |
| product type is `simple` | `product_type_not_supported` | 400 | v1 scope |
| qty > 0 | `qty_not_positive` | 400 | **0 rejected** |
| negotiated price ≥ 0 | `price_negative` | 400 | **0 allowed — a 100% negotiated discount is legal** |
| items mutated only in `draft` | `proposal_not_draft` | **409** | a conflict, not bad input |

Malformed types (a non-numeric qty arriving as a string) are rejected with the same codes —
never a PHP `TypeError` escaping as a 500.

### Error contract → HTTP (`Plugin\Webapi\RenderProposalErrors`)

Domain exceptions must not know about HTTP, and the services must stay callable from a
frontend controller (unit 007) that has no webapi at all. So the mapping lives in one
**around-plugin on `Magento\Framework\Webapi\ErrorProcessor::maskException()`** (verified
public and interceptable; a `WebapiException` passes through core untouched, which is exactly
the hook we need):

```php
ProposalValidationException      → WebapiException(400, details: ['error_code' => …])
ProposalStateConflictException   → WebapiException(409, details: ['error_code' => …])
InvalidTransitionException       → WebapiException(409, details: ['error_code' => 'invalid_transition'])
ProposalLockedException          → WebapiException(409, …)          // unit 004's guard, prepared here
NoSuchEntityException            → core already maps to 404
```

`WebapiException::getDetails()` is what surfaces as `parameters` in the REST error body, so
`error_code` reaches the client with no custom renderer. Registered in the `webapi_rest`
(and `webapi_soap`) area di.xml only — the frontend area keeps the raw domain exception,
which is what unit 007 wants for `messageManager`.

**New exception**: `Api\Exception\ProposalStateConflictException extends ProposalException`
(carries `error_code`), so "you were too late" is a distinct type from "you sent nonsense".
`Model\ErrorCode` holds the code constants — one place, and the vocabulary clients depend on.

### di.xml (this bolt — ADR-001)

- `preference` ProposalManagementInterface → `Model\ProposalManagement`
- `preference` ProposalCreateRequestInterface → `Model\ProposalCreateRequest`
- `preference` ProposalItemRequestInterface → `Model\ProposalItemRequest`
- `webapi_rest`/`webapi_soap` area: the `ErrorProcessor` plugin

Materializer/guard preferences still absent — their bolts ship them.

### Security Design

| Threat | Defense |
|---|---|
| Mass assignment (ADR-004) | request contracts expose only client-settable fields; totals recomputed; status literal |
| Actor spoofing | no actor parameter to forge; resolved from `UserContextInterface`; unattributable ⇒ refused |
| Cross-customer creation | the sales plane is ACL-guarded (bolt 005); the customer plane cannot reach `create` |
| Error-message leakage | `error_code` is a fixed vocabulary; messages are `__()` phrases, never a caught exception's text |
| `TypeError` → 500 | validators check types before the domain sees them |

### NFR Implementation

- SKU validation is a **batch** lookup keyed by unique SKU — adding 50 items costs one product
  query, not 50 (the no-N+1 standard).
- No new persistence; all writes go through the bolt-002 repository (identity map intact).

### Verification (Stage 4/5 exit checks)

1. Every validation rule has a failing-path unit test **and** its boundary asserted:
   qty = 0 rejected, price = 0 accepted, fee = 0 accepted, `expires_at` = now rejected.
2. **Hostile-body test** (ADR-004): a create request that also carries `status`,
   `grand_total`, `created_by_type`, `entity_id` persists none of them.
3. **Actor test**: a customer-typed `UserContextInterface` cannot produce an admin audit
   record; an unresolvable identity is refused.
4. Creation dispatches `salesproposal_created` exactly once, **after** the save, and the audit
   line appears (integration).
5. `open()`/`revoke()` delegate to the StateMachine — asserted by expecting the mock, and by
   an integration test proving the DB status and the audit line.
6. Items mutate only in `draft`; any other status ⇒ 409 `proposal_not_draft`.
7. Plugin maps each domain exception to its status with `error_code` in the details.
8. `setup:di:compile`, PHPCS, and the full existing suite (114 unit + 41 integration) stay green.
