---
stage: plan
bolt: 005-proposal-management-api
created: 2026-07-12T11:45:00Z
---

## Implementation Plan: the REST surface (bolt 005)

Bolt 004 built services that are safe on their own. This bolt exposes them — `webapi.xml`,
`acl.xml`, the customer plane, and the API tests that prove the whole thing from the outside.
It writes almost no logic; what it writes is **configuration that decides who can reach what**,
which is the most dangerous kind of file in the module.

### Prior decisions in force

- **ADR-010** — the actor is not a parameter. The routes must not introduce one.
- **ADR-004** — routes bind the request contracts, never the aggregate.
- **ADR-011** — the `ErrorProcessor` plugin already maps domain exceptions to 400/409/404.
  This bolt adds no status logic; it inherits it.
- **ADR-006** — `getList()` does not hydrate items. So list responses have no items, by design,
  and the API docs must say so.
- **ADR-009** — expiry is *decided* by the predicate, not by the stored column. Which creates
  the sharpest problem in this bolt (below).

---

### Two problems worth solving before writing a line

**1. `self` proves authentication, not ownership.**

`resource="self"` means "some customer is logged in". It does not mean "this proposal is yours".
Bolt 001's security review already flagged that binding `/mine/:id` straight to
`ProposalRepositoryInterface::get()` would let any customer read any proposal by walking ids —
and negotiated prices and PO references are exactly what a competitor would want.

Two layers, and both are required:

- **Route level**: `<parameter name="customerId" force="true">%customer_id%</parameter>` — the
  framework injects the token's customer id and **a client-supplied value is discarded** (core's
  own pattern, `module-quote/etc/webapi.xml:50`). The client cannot even *name* another customer.
- **Service level**: an `OwnershipValidator` — one class, the single access decision, delegated to
  in ≤3 lines (project standard: cross-cutting decisions live in ONE service). This is what makes
  the rule hold when the caller is the Hyvä controller (unit 007), which has no webapi and no
  `force` attribute to protect it.

On failure it throws **`NoSuchEntityException` → 404**, deliberately *not* 403. A 403 says "this
exists but isn't yours", which is an existence oracle: an attacker walks ids and learns exactly how
many proposals the business has and which are real. **A foreign proposal and a nonexistent one must
be byte-for-byte indistinguishable.**

**2. The list endpoint's SearchCriteria is an injection surface.**

`GET /V1/sales-proposals/mine?searchCriteria=...` accepts arbitrary filters. A client can send
`filter_groups[0][filters][0][field]=customer_id&value=42`. If we merely *append* our owner filter
to the caller's criteria, we get `customer_id = <them> AND customer_id = 42` — which yields nothing,
or worse, depending on how the groups combine (Magento ORs within a group and ANDs between groups —
so a caller-supplied `customer_id` in the *same* group would OR with ours and leak).

So the rule is: **the owner filter is applied to a criteria object the caller cannot influence.**
Concretely — take the caller's criteria, *strip* any filter naming `customer_id`, then add ours as
its own filter group (AND). Tested with a hostile `searchCriteria` that tries exactly this.

**3. The one that would have been a real bug: derived expiry must not touch the aggregate.**

FR-10 says an `open` proposal past `expires_at` must *render* as expired even before the cron runs —
otherwise the customer sees "Open", clicks Enable, and gets a 409 they cannot explain.

The naive implementation is `if ($expiryChecker->isExpired($p)) { $p->setStatus(EXPIRED); }` before
returning. **That would be a genuine data-corruption bug**, and it is worth being explicit about why:

- The repository keeps a **request-scope identity map** (ADR-005). The object we mutate is the *same
  instance* the map holds.
- If anything later in that same request calls `save()` on it — the enable flow, an observer, a
  future plugin — it persists `expired` **without going through the StateMachine**, breaking the
  sole-writer invariant (FR-3) that the entire lifecycle rests on, with no event and no audit line.

So: **the read model never mutates the aggregate.** The derived answer is exposed as an
**extension attribute** (`is_expired`, bool) computed by `ExpiryChecker`, plus a derived
`effective_status` — leaving the stored `status` field truthful. The client renders
`effective_status`; the domain keeps its integrity. A unit test asserts the instance returned by the
repository is **unmutated** after a read passes through the projection.

---

### Deliverables

**`SalesProposalApi/etc/webapi.xml`** — the whole surface, both planes.

Sales plane (admin token / OAuth integration), granular ACL:

| Route | Method | Service method | ACL |
|---|---|---|---|
| `/V1/sales-proposals` | POST | `create` | `::create` |
| `/V1/sales-proposals/:proposalId/items` | POST | `addItems` | `::manage_items` |
| `/V1/sales-proposals/:proposalId/items/:itemId` | DELETE | `removeItem` | `::manage_items` |
| `/V1/sales-proposals/:proposalId/open` | POST | `open` | `::create` |
| `/V1/sales-proposals/:proposalId` | GET | `ProposalRepository::get` | `::view_all` |
| `/V1/sales-proposals` | GET | `ProposalRepository::getList` | `::view_all` |
| `/V1/customers/:customerId/sales-proposals` | GET | `ProposalQuery::listForCustomer` | `::view_all` |
| `/V1/sales-proposals/:proposalId` | DELETE | `revoke` | `::revoke` |

Customer plane (`self` + service-layer ownership):

| Route | Method | Service method | Notes |
|---|---|---|---|
| `/V1/sales-proposals/mine` | GET | `ProposalQuery::listMine` | `customerId` forced from token |
| `/V1/sales-proposals/mine/:proposalId` | GET | `ProposalQuery::getMine` | ownership → 404 on miss |

`/mine/:id/enable` is **bolt 009** — not here.

**`SalesProposalApi/etc/acl.xml`** — the four children under the existing umbrella
`Vendor_SalesProposal::proposal`: `::create`, `::manage_items`, `::revoke`, `::view_all`.
Children *inside* the umbrella, not siblings — a sibling would grant unintended top-level access
(bolt 001 security review's note).

**New contract: `SalesProposalApi\Api\ProposalQueryInterface`** — the read side, and the reason it is
separate from `ProposalManagementInterface`: management is a *write* contract that ADR-010 keeps free
of caller-supplied identity, while the customer-plane read methods need a `customerId` the framework
forces in. Mixing them would put a `$customerId` parameter on the same interface that ADR-010 exists
to keep parameter-free — an invitation to add one to `open()` next.

```php
getMine(int $customerId, int $proposalId): ProposalInterface;          // 404 if not theirs
listMine(int $customerId, SearchCriteriaInterface $c): ProposalSearchResultsInterface;
listForCustomer(int $customerId, SearchCriteriaInterface $c): ProposalSearchResultsInterface; // sales plane
```

**`Model\OwnershipValidator`** — `assertOwnedBy(ProposalInterface $p, int $customerId): void`;
throws `NoSuchEntityException` with a message identical to a genuine miss. The one access decision.

**`Model\ProposalQuery`** — implements the read contract. `getMine` = get + `assertOwnedBy` +
project. `listMine` = strip any caller `customer_id` filter, force ours, delegate to `getList`, project.

**`Model\Expiry\EffectiveStatusProjector`** — applies derived expiry as **extension attributes** on a
read result. Never writes. Never touches the stored status.

**`SalesProposalApi/etc/extension_attributes.xml`** — `is_expired` (boolean),
`effective_status` (string) on `ProposalInterface`.

**di.xml** — preference for `ProposalQueryInterface`.

---

### API tests (`Test/Api`) — the point of this bolt

| # | Test | Why |
|---|---|---|
| 1 | Each sales route: happy path with an admin token | It works |
| 2 | **401** on every route with no token | The plane is closed |
| 3 | **403** with a token whose role lacks the specific ACL child | Granularity is real, not decorative — a `::view_all`-only role must be refused `::create` |
| 4 | **Cross-customer `/mine/:id` → 404**, and byte-for-byte identical to a nonexistent id | The existence oracle is closed |
| 5 | `/mine` returns **only** the caller's proposals (seed two customers) | Scoping works |
| 6 | **Hostile `searchCriteria`** on `/mine` naming another `customer_id` → still only the caller's | The injection surface is closed |
| 7 | **Hostile body** on POST: `status`, `grand_total`, `created_by_type`, `entity_id` are ignored | ADR-004 over the wire |
| 8 | A **customer token** on a sales-plane route → refused | bolt 004's `assertSalesPlane` holds over HTTP |
| 9 | 400 with `error_code` for each validation rule; **409 `proposal_not_draft`** for a non-draft item add | ADR-011's contract |
| 10 | An `open` proposal past `expires_at` reports `effective_status: expired` **while the stored row still says `open`** | FR-10 without corrupting the aggregate |

### Verification

1. `setup:upgrade`, `setup:di:compile`, PHPCS clean.
2. Existing 249 unit + 88 integration tests stay green.
3. API tests green (they need a running store + tokens — the integration harness's
   `Magento\TestFramework\TestCase\WebapiAbstract`).
4. **Sandbox config cache must be cleared** — `webapi.xml`, `acl.xml` and `di.xml` all change, and a
   stale cache made bolt 003's audit tests pass with zero lines. Clear it or the suite lies.
