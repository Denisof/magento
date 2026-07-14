# Sales Proposal REST API

Base path: `https://<host>/rest` (add a store code segment for multi-store, e.g. `/rest/default`).
All requests and responses are JSON. All routes are rate-limited (see [Rate limiting](#rate-limiting)).

The API is split into **two auth planes**:

| Plane | Who | Auth | Authorization model |
|---|---|---|---|
| **Sales** | Sales reps, ERP/CRM integrations | Admin token or OAuth 2.0 integration token | One ACL resource per operation |
| **Customer** | The customer the proposal belongs to | Customer token | `self` + server-side ownership validation |

## Authentication

**Admin token:**

```
POST /V1/integration/admin/token
{"username": "...", "password": "..."}
```

**Customer token:**

```
POST /V1/integration/customer/token
{"username": "customer@example.com", "password": "..."}
```

Send the token on every call: `Authorization: Bearer <token>`.

OAuth 2.0 integrations (System → Extensions → Integrations) work on the sales plane;
grant them the ACL resources listed per endpoint below.

### ACL resources (sales plane)

| Resource | Grants |
|---|---|
| `Vendor_SalesProposal::create` | Create proposals, open (publish) them |
| `Vendor_SalesProposal::manage_items` | Add/remove items on drafts |
| `Vendor_SalesProposal::revoke` | Revoke/delete proposals |
| `Vendor_SalesProposal::view_all` | Read any proposal, search, list per customer |

A read-only integration needs only `view_all`; a composing one does not need `revoke`.

## The proposal object

```json
{
  "entity_id": 1,
  "name": "Q3 hardware offer",
  "customer_id": 7,
  "store_id": 1,
  "status": "open",
  "currency_code": "EUR",
  "customer_reference": "PO-2026-0042",
  "expires_at": "2026-08-01 00:00:00",
  "terms_accepted_at": null,
  "enabled_at": null,
  "grand_total": 345.0,
  "materialized_quote_id": null,
  "order_id": null,
  "created_by_id": 1,
  "created_by_type": "admin",
  "created_at": "2026-07-10 09:12:44",
  "updated_at": "2026-07-10 09:15:02",
  "items": [
    {
      "item_id": 3,
      "proposal_id": 1,
      "sku": "24-MB01",
      "qty": 10,
      "negotiated_price": 29.5,
      "sort_order": 1,
      "row_total": 295.0
    }
  ],
  "fees": [
    {"label": "Setup fee", "amount": 50.0, "tax_class_id": 2}
  ]
}
```

`status` is one of `draft`, `open`, `enabled`, `accepted`, `ordered`, `revoked`,
`expired`. `enabled` means this proposal's materialized cart IS the customer's active
cart (a customer has at most one enabled proposal); `accepted` means the terms are
signed and the offer is binding, but its kept cart is parked:

```
draft ──open──► open ──enable──► enabled ──order placed──► ordered
  │               │                │  ▲
  │               │        disable │  │ re-enable (no terms re-prompt)
  │               │                ▼  │
  │               │              accepted
  └──► revoked ◄──┘
                  └── expires_at passed ──► expired
```

Items and fees are mutable **only in `draft`**. Search/list responses return proposal
headers without `items` (fetch a single proposal for line items).

---

## Sales plane endpoints

### Create a proposal — `POST /V1/sales-proposals`

ACL: `Vendor_SalesProposal::create`

```json
{
  "request": {
    "name": "Q3 hardware offer",
    "customer_id": 7,
    "store_id": 1,
    "customer_reference": "PO-2026-0042",
    "expires_at": "2026-08-01 00:00:00",
    "fees": [
      {"label": "Setup fee", "amount": 50.0, "tax_class_id": 2}
    ]
  }
}
```

`customer_reference`, `expires_at`, and `fees` are optional. Returns the created
proposal in `draft` (200). Validation failures: 400 with an
[error code](#error-codes) (`customer_not_found`, `store_not_found`,
`expiry_in_past`, `fee_negative`, `fee_tax_class_not_found`,
`customer_reference_too_long`).

### Add items — `POST /V1/sales-proposals/:proposalId/items`

ACL: `Vendor_SalesProposal::manage_items` · Draft only.

```json
{
  "items": [
    {"sku": "24-MB01", "qty": 10, "negotiated_price": 29.5, "sort_order": 1},
    {"sku": "24-MB04", "qty": 2,  "negotiated_price": 12.0, "sort_order": 2}
  ]
}
```

Returns the updated proposal (200). Errors: 400 `sku_not_found`,
`product_type_not_supported` (simple products only), `qty_not_positive`,
`price_negative`; 409 `proposal_not_draft` once the proposal has been opened.

### Remove an item — `DELETE /V1/sales-proposals/:proposalId/items/:itemId`

ACL: `Vendor_SalesProposal::manage_items` · Draft only. Returns the updated
proposal (200); 409 `proposal_not_draft` after opening.

### Open (publish) — `POST /V1/sales-proposals/:proposalId/open`

ACL: `Vendor_SalesProposal::create` — opening is the last step of composing, so it
shares the create permission.

Transitions `draft → open`; from here the offer is immutable and visible to the
customer. 409 `invalid_transition` from any other status.

### Get by ID — `GET /V1/sales-proposals/:proposalId`

ACL: `Vendor_SalesProposal::view_all`. Returns the full proposal with items. 404 if
it does not exist.

### Search — `GET /V1/sales-proposals?searchCriteria=...`

ACL: `Vendor_SalesProposal::view_all`. Standard Magento SearchCriteria — filtering,
sorting, pagination:

```
GET /V1/sales-proposals
  ?searchCriteria[filter_groups][0][filters][0][field]=status
  &searchCriteria[filter_groups][0][filters][0][value]=open
  &searchCriteria[filter_groups][0][filters][0][condition_type]=eq
  &searchCriteria[sortOrders][0][field]=created_at
  &searchCriteria[sortOrders][0][direction]=DESC
  &searchCriteria[pageSize]=20
  &searchCriteria[currentPage]=1
```

Returns `{"items": [...], "search_criteria": {...}, "total_count": n}`. Items in the
list are proposal headers (no line items).

### List a customer's proposals — `GET /V1/customers/:customerId/sales-proposals`

ACL: `Vendor_SalesProposal::view_all`. The customer scope comes from the path; a
`customer_id` filter inside `searchCriteria` cannot override it.

### Revoke — `DELETE /V1/sales-proposals/:proposalId`

ACL: `Vendor_SalesProposal::revoke`. Withdraws the offer (`draft`/`open → revoked`).
409 `invalid_transition` once enabled, accepted, or ordered — a signed offer is part
of an audit trail and cannot be withdrawn or deleted.

---

## Customer plane endpoints

All customer routes resolve the customer from the **token**. A client-supplied
customer id is discarded; requesting another customer's proposal returns a 404 that
is byte-identical to a genuinely nonexistent one, so proposal ids cannot be
enumerated.

### My proposals — `GET /V1/sales-proposals/mine`

Standard SearchCriteria supported, always scoped to the caller. Returns headers
(no line items).

### My proposal detail — `GET /V1/sales-proposals/mine/:proposalId`

Full proposal with items. 404 for a foreign or nonexistent proposal.

### Accept / enable — `POST /V1/sales-proposals/mine/:proposalId/enable`

```json
{"acceptTerms": true}
```

FIRST enablement (an `open` proposal) constitutes acceptance of the offer's terms:
`acceptTerms` must be explicitly `true`, otherwise 400 `terms_not_accepted` and
nothing is written. The acceptance moment is recorded once, permanently.

On success (200): the proposal is **materialized** — the customer's current cart is
set aside (kept), a new cart is built with the proposal's items at the negotiated
prices plus its fees, the totals are verified against the proposal's `grand_total`,
and the cart is **locked**. The response is the proposal with `status: "enabled"` and
`materialized_quote_id` set. If the customer had another enabled proposal, it is
automatically moved to `accepted` in the same operation.

Re-enabling an `accepted` proposal switches its kept cart back to being the active
cart (rebuilding it if Magento's cleanup deleted it). **`acceptTerms` is IGNORED on
re-enable** — deliberately: switching your cart back is not a fresh acceptance, so a
`false` or absent flag is NOT an error (200, not 400) and `terms_accepted_at` is
never overwritten. Client code must not expect a rejection here. Enabling an
already-`enabled` proposal is an idempotent no-op: a double POST is two 200s, one
cart, one event.

Materialization refusals (HTTP 400; all leave the proposal untouched):

| Code | Meaning |
|---|---|
| `proposal_expired` | Past `expires_at` — refused even if the cron has not swept yet |
| `currency_mismatch` | Store currency changed since the offer was quoted; no silent FX conversion |
| `sku_not_salable` | An item is out of stock / no longer salable (audited) |
| `total_mismatch` | Collected cart total disagreed with the negotiated total — the whole materialization is rolled back (price-integrity check) |
| `tax_inclusive_not_supported` | Store is configured for tax-inclusive catalog prices (documented limitation) |
| `quote_fully_virtual` | The offer contains no physical line (out of scope) |
| `materialization_failed` | Unexpected failure inside the materialization transaction, rolled back; the typed code is returned instead of a leaked framework error |

### Resume normal shopping / disable — `POST /V1/sales-proposals/mine/:proposalId/disable`

No body. Parks an `enabled` proposal: it moves to `accepted` (still binding, still
re-enable-able), its materialized cart is deactivated and **kept, still locked**, and
the customer's most recent ordinary kept cart is restored as the active cart — or a
fresh empty cart is created when none survives. The customer is never left cartless:
any failure rolls the whole operation back. Disabling never implicitly re-enables
another proposal.

On success (200): the updated proposal with `status: "accepted"`.

Refusal: a proposal that is not `enabled` (already disabled, already ordered, never
enabled) returns **409 `proposal_not_enabled`** — the request was well-formed, the
proposal had moved on; re-read and retry. The refused attempt is audited.

### The locked cart

After enabling, any attempt to modify the materialized cart — add/remove items,
change quantities, apply/remove coupons, merge carts — is refused with
`proposal_locked` and audited. Checkout itself (addresses, shipping method,
payment, place order) proceeds normally; negotiated prices are fixed via custom
prices and survive checkout unchanged. When the order is placed the proposal
transitions to `ordered`; the consumed cart is inactive, and if a failed payment
causes Magento to restore it for a retry, it remains locked — the composition stays
fixed while checkout itself (and the retried order placement) completes normally. A
successful retry re-links the proposal to the new order.

---

## Error handling

Errors use Magento's standard envelope, extended with a machine-readable code in
`parameters.error_code`:

```json
{
  "message": "Item 24-MB01: the quantity must be greater than zero.",
  "parameters": {"error_code": "qty_not_positive"}
}
```

Build client logic on `error_code`, not on `message` — messages are translated and
may be reworded; codes are additive-only public contract.

### HTTP status usage

| Status | When |
|---|---|
| 200 | Success |
| 400 | A request the domain cannot fulfill: input validation, terms not accepted, materialization refusals — do not retry unchanged |
| 401 | Missing/invalid token — and also a token lacking the required ACL resource or used on the wrong plane: Magento core maps both authentication and authorization refusals to 401, never 403 |
| 404 | Nonexistent — or, on the customer plane, not yours |
| 409 | Valid payload, wrong state (not a draft, invalid transition, cart locked) — re-read the proposal and retry |
| 429 | Rate limit exceeded (`Retry-After` header set) |

### Error codes

| Code | HTTP | Thrown by |
|---|---|---|
| `customer_not_found` | 400 | create |
| `store_not_found` | 400 | create |
| `sku_not_found` | 400 | addItems |
| `product_type_not_supported` | 400 | addItems |
| `qty_not_positive` | 400 | addItems |
| `price_negative` | 400 | addItems |
| `expiry_in_past` | 400 | create |
| `fee_negative` | 400 | create |
| `fee_tax_class_not_found` | 400 | create |
| `customer_reference_too_long` | 400 | create |
| `terms_not_accepted` | 400 | enable (first enablement only; ignored on re-enable) |
| `proposal_expired` | 400 | enable |
| `currency_mismatch` | 400 | enable |
| `sku_not_salable` | 400 | enable |
| `total_mismatch` | 400 | enable |
| `tax_inclusive_not_supported` | 400 | enable |
| `quote_fully_virtual` | 400 | enable |
| `materialization_failed` | 400 | enable (rolled back) |
| `proposal_not_enabled` | 409 | disable — the proposal is not currently enabled; re-read and retry |
| `disable_failed` | 409 | disable — unexpected failure, fully rolled back; the customer's cart is unchanged |
| `proposal_not_draft` | 409 | addItems / removeItem after opening |
| `invalid_transition` | 409 | open / revoke / lifecycle |
| `proposal_locked` | 409 | any mutation of a materialized cart |
| `operation_not_permitted_for_actor` | — | reserved in the vocabulary; wrong-plane refusals currently surface as core 401 authorization errors |

## Rate limiting

Every route above is throttled through Magento core's backpressure framework
(Redis-backed sliding window). Defaults — configurable at **Stores → Configuration →
Sales → Sales Proposals**:

- 100 requests / hour per **customer** token
- 100 requests / hour per **admin/integration** identity
- 100 requests / hour per **IP** for unauthenticated callers

Exceeding a limit returns:

```
HTTP/1.1 429 Too Many Requests
Retry-After: <seconds>

{"message": "Too Many Requests"}
```

Throttled requests are written to the audit log (one line per window, not per
refused request). A tier limit of `0` disables limiting for that tier.

## Audit trail

Every state-changing call, every blocked mutation, and every throttle event is
recorded as a structured JSON line in `var/log/sales_proposal_audit.log`: resolved
actor (never client-supplied), operation, proposal/quote ids, timestamp, IP, and
result (`ok` / `blocked` / `throttled`).
