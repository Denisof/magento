---
stage: plan
bolt: 009-proposal-management-api
created: 2026-07-13T09:50:00Z
---

## Implementation Plan: the enable endpoint (bolt 009)

The last route of unit 002, deliberately deferred until unit 003 existed: `POST
/V1/sales-proposals/mine/:proposalId/enable`. Everything hard about enabling — eligibility, stock,
currency, verification, idempotent re-enable, rollback — already lives behind
`MaterializerInterface::materialize()` (bolts 007/008). What this bolt writes is the thin, correct
edge: ownership, the terms gate, one timestamp, one delegation.

### Prior decisions in force

- **ADR-010** — the actor is not a parameter. `enable(int $proposalId, bool $acceptTerms)` was fixed
  in bolt 004 with **no `$customerId`**; the interface's own docblock explains that the customer-plane
  *reads* that need one live on `ProposalQueryInterface`, and the write contract stays identity-free.
  So — unlike the `/mine` GET routes — the route carries **no forced `%customer_id%` parameter**:
  there is no parameter to force. Identity comes from `ActorResolver` inside the service, which reads
  the same `UserContextInterface` the webapi framework derives from the token. The story's
  webapi-force note predates the bolt-004 signature decision; the service-layer check is the one that
  also survives the Hyvä controller (unit 007), which has no webapi.xml at all.
- **ADR-003** — this is precisely the endpoint the Api-module contract placement existed for; the
  di.xml preference shipped with bolt 007, so injecting `MaterializerInterface` compiles.
- **ADR-011** — no HTTP status logic here. The materializer's refusals carry their error codes;
  `RenderProposalErrors` maps `ProposalValidationException → 400`, `InvalidTransitionException → 409`,
  and core maps `NoSuchEntityException → 404`, `AuthorizationException → 401`.
- **Bolt 005's ownership doctrine** — a foreign proposal answers with the byte-identical
  `NoSuchEntityException` a nonexistent one produces (`OwnershipValidator`); the existence oracle
  stays closed on the write plane too.
- **ADR-014** — a new webapi route needs a backpressure bucket or it goes silently unlimited. The
  system.xml design note says a new operation bucket is "an additive field, not a redesign": limits
  are per identity tier, so a new typeId needs no new admin field.
- **Bolt 007 design gate, candidate 2** — `terms_accepted_at` is stamped and saved *before*
  materialization, outside the materializer's transaction. A rolled-back materialization leaves the
  stamp on a still-open proposal: recorded as harmless (a re-enable re-stamps), deliberately not
  "fixed" into sharing a transaction the contract gives us no seam for.

### The method, exactly

```php
public function enable(int $proposalId, bool $acceptTerms): ProposalInterface
{
    $proposal = $this->proposalRepository->get($proposalId);                       // missing -> 404
    $this->ownershipValidator->assertOwnedBy($proposal, $this->assertCustomerPlane(...)); // foreign -> 404
    $this->recordTermsAcceptance($proposal, $acceptTerms);                         // false -> 400, stamp -> save
    $this->materializer->materialize($proposalId);                                 // everything else
    return $this->proposalRepository->get($proposalId);                            // activated, identity-mapped
}
```

Order is load-bearing: ownership refuses **before** the terms gate (a foreign caller learns nothing,
not even that terms were missing) and both refuse before the materializer is ever reached. The two
cross-cutting decisions are one-line delegations to their single homes (`OwnershipValidator`, the new
`assertCustomerPlane()` mirroring `assertSalesPlane()` — a customer's operation is refused to an
admin/integration exactly as the sales plane refuses customers, defense in depth behind `self`).
Idempotent re-enable needs nothing here: bolt 008 made `materialize()` converge, so a double POST is
two 200s with one cart.

### Deliverables

| File | Change |
|---|---|
| `SalesProposalApi/etc/webapi.xml` | the enable route (`self`), replacing the "deliberately absent" comment |
| `SalesProposal/Model/ProposalManagement.php` | real `enable()` + `assertCustomerPlane()` + `recordTermsAcceptance()`; gains `OwnershipValidator` + `MaterializerInterface` |
| `SalesProposal/Model/ErrorCode.php` | `TERMS_NOT_ACCEPTED = 'terms_not_accepted'` (additive) |
| `SalesProposal/Model/Backpressure/ProposalLimitConfigManager.php` | `REQUEST_TYPE_ENABLE = 'proposal-enable'` (additive constant) |
| `SalesProposal/Model/Backpressure/WebapiRequestTypeExtractor.php` | `'enable' => REQUEST_TYPE_ENABLE` in the route map |
| `SalesProposal/etc/di.xml` | `proposal-enable` item in core's `CompositeLimitConfigManager` (the two lists must stay in step) |

No acl.xml change: the customer plane is `self`, like the `/mine` reads. No schema change:
`terms_accepted_at` exists since bolt 002.

### Tests

**Unit** (`ProposalManagementTest`): terms stamped and saved BEFORE `materialize()` (call-order
assertion); `acceptTerms=false` → `terms_not_accepted`, materializer never invoked, nothing saved;
foreign owner → `NoSuchEntityException`, materializer never invoked; admin/integration actor →
`AuthorizationException`; the materializer's own exception propagates unwrapped.
(`WebapiRequestTypeExtractorTest`: enable maps to `proposal-enable`.)

**API** (`Test/Api/EnableEndpointTest`, real HTTP on the bolt-005 harness): happy path (draft →
items → open via sales token; enable via owner token → 200, `activated`, `terms_accepted_at` in the
row, one active linked quote); 401 with no token; cross-customer → 404 **byte-identical** to a
nonexistent id; `accept_terms` false/absent → 400 `terms_not_accepted`, row untouched; draft → 409;
expired-but-open (via `forceColumn`) → 400 `proposal_expired`; **double-enable → second 200, same
`materialized_quote_id`, no second quote row** (FR-6 idempotence over the wire). Quotes created over
HTTP are committed — the test extends the watermark cleanup to quotes.

### Verification

1. Whole-module unit + integration suites green; API suite green
   (`--testsuite "Vendor SalesProposal REST API functional tests"`).
2. `bin/magento cache:flush` on the live store before the API run — webapi.xml and di.xml changed,
   and bolt 005's report documents how a stale config cache makes API suites lie.
3. PHPCS PSR-12 clean.
