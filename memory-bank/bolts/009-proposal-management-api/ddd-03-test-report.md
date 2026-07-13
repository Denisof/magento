---
stage: test
bolt: 009-proposal-management-api
created: 2026-07-13T10:40:00Z
---

## Test Report: the enable endpoint (bolt 009)

### Summary

| Check | Result |
|---|---|
| **API functional tests, real HTTP** (`Test/Api/EnableEndpointTest`) | **7/7 passed**, 55 assertions |
| Whole module API suite | 47 tests: **40 passed** — the 7 errors are `RateLimitTest`, another track's in-progress, Redis-gated suite (see note) |
| Unit tests (whole module) | green — enable coverage added to `ProposalManagementTest` (5 new) + `WebapiRequestTypeExtractorTest` (enable → `proposal-enable`) |
| PSR-12 (`SalesProposal` + `SalesProposalApi`) | clean |
| `setup:di:compile` | green (required: `ProposalManagement`'s constructor grew, and the web server runs compiled DI) |

Command:

```
ddev exec bash -c 'cd /var/www/html/dev/tests/api-functional && php -d memory_limit=-1 \
    ../../../vendor/bin/phpunit -c phpunit_rest.xml \
    ../../../app/code/Vendor/SalesProposal/Test/Api/EnableEndpointTest.php'
```

### Verified over real HTTP

- **The happy path is real, wire to table** (`testTheOwnerEnablesAnOpenProposal`): the owner's POST
  returns 200 with the proposal `activated`, and the database agrees on every claim — status,
  `terms_accepted_at`, `activated_at`, and an ACTIVE quote row reached through
  `materialized_quote_id`. The whole bolt-007/008 machine ran behind one route.
- **FR-6's idempotence holds over the wire** (`testDoubleEnableIsIdempotentAndCreatesNoSecondQuote`):
  the second POST is another 200, the linkage does not move, and **not one quote row is added** —
  bolt 008's switch, observed from outside. The endpoint adds no dedup logic of its own.
- **401 anonymous** (`testAnonymousIsRefusedWith401`): the plane is closed pre-dispatch; the row is
  untouched.
- **The existence oracle stays closed on the write plane**
  (`testAForeignEnableIsIndistinguishableFromAMissingProposal`): a foreign enable and an imaginary id
  answer byte-identically (404, same message shape, trace excluded as core's developer-mode
  affordance), and the foreign attempt leaves zero trace — no terms stamp, no status move, no cart.
  The materializer was never reached.
- **The terms gate** (`testUnacceptedTermsAreA400AndWriteNothing`): `accept_terms: false` → 400 with
  the stable `terms_not_accepted` code and nothing persisted. An **absent** flag is refused by the
  contract itself — a required scalar with no default cannot be omitted — which is the same
  shape-of-the-type defense ADR-004 relies on: 400 from the framework, service never entered.
- **Lifecycle refusals carry ADR-011's statuses**: a draft answers **409**
  (`testEnablingADraftIsA409`, `InvalidTransitionException` = conflict), and an expired-but-unswept
  open proposal answers **400 `proposal_expired`** (`testAnExpiredButUnsweptProposalIsA400`,
  manufactured with `forceColumn` — the ADR-009 read-time refusal, observed by a client).

Unit level, the delegation discipline: terms are stamped and SAVED **before** `materialize()` runs
(asserted from inside the materializer stub — the only honest place to assert order); an unaccepted
flag or a foreign owner never reaches the materializer and writes nothing; a non-customer actor is
refused (`assertCustomerPlane`, the mirror of `assertSalesPlane` — enabling constitutes the
CUSTOMER's acceptance); and a materializer refusal propagates unwrapped with its code intact.

### Environment notes

- **The store keeps every indexer on Update by Schedule** with no cron during tests, so the fixture
  product had no stock-status row and MSI's salability gate refused a perfectly stocked product. The
  test performs a row-scoped legacy stock reindex (the MSI default stock is a VIEW over the legacy
  index on this single-source installation) — exactly what the schedule's consumer would have done.
- **`setup:di:compile` + `cache:flush` are load-bearing** before the API run: the webapi route, the
  di.xml composite item and the service constructor all changed, and the web server answers from
  compiled DI and cached config. The first run failed with "Too few arguments to __construct(), 10
  passed... 12 expected" until recompiled — recorded so the next person recognises it in one second.
- **`RateLimitTest` (7 errors) is not this bolt's regression**: it is the rate-limiting track's
  untracked, in-progress suite, self-documented as runnable only on a Redis-provisioned stack with
  its own fixtures; it errors identically with and without this bolt's changes (verified in
  isolation). Every other API test in the module — bolt 005's 33 and this bolt's 7 — is green.

### Rate limiting registration

The route is registered in both halves of the ADR-014 pattern — `'enable' =>
REQUEST_TYPE_ENABLE ('proposal-enable')` in `WebapiRequestTypeExtractor::ROUTE_MAP`, and a
`proposal-enable` item on core's `CompositeLimitConfigManager` in `etc/di.xml` — its own bucket, per
system.xml's "a new operation is an additive typeId": enable drives materialization, the most
expensive call in the module, and must not share a window with the cheap reads. No new admin field
(limits are per identity tier). The unit map test pins the pairing; the live 429 behaviour belongs to
the Redis-gated suite above.

### Verdict

Bolt 009 complete, and with it unit 002 (proposal-management-api). The endpoint is exactly as thin as
the story demanded — ownership, terms, one delegation — and every security property it claims is
proven from outside: over HTTP, against the table, by tests that watched the materializer stay
unreached when it had to.
