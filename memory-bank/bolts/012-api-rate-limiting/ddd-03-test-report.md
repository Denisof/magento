---
stage: test
bolt: 012-api-rate-limiting
created: 2026-07-13T00:00:00Z
---

## Test Report: api-rate-limiting (bolt 012)

### Summary

| Check | Result |
|---|---|
| Unit tests (Backpressure + Webapi plugin) | **38/38 passed**, 46 assertions |
| PSR-12 (`phpcs`) | clean, zero violations |
| API functional test (real HTTP, `Test/Api/RateLimitTest.php`) | **NOT run this session — deferred, see below** |
| DI/config wiring | inspected, both composites registered and in step |

Command run:
```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposal/Test/Unit/Model/Backpressure app/code/Vendor/SalesProposal/Test/Unit/Plugin/Webapi
```
```
ddev exec vendor/bin/phpcs --standard=PSR12 app/code/Vendor/SalesProposal/Model/Backpressure app/code/Vendor/SalesProposal/Plugin/Webapi app/code/Vendor/SalesProposal/Test/Unit/Model/Backpressure app/code/Vendor/SalesProposal/Test/Api
```

### IMPORTANT — what "verified" means for this report

**The 429 + `Retry-After` + throttle-audit path is verified by unit tests and DI/config wiring
inspection only. It has NOT been exercised by a real-HTTP run in this session.** No app-level
config was changed, `app/etc/env.php` was not touched, Redis/config caches were not flushed, and
`Test/Api/RateLimitTest.php` was not executed. This was a deliberate scope decision (below), not an
oversight: `env.php` is shared live config that other tracks are concurrently exercising via their own
integration/API runs against the same installed store, and a mid-run mutation there was judged too
risky to make unattended alongside sibling tracks.

What *is* proven, and how:

- **Unit level** — every collaborator's own logic is table-tested in isolation: the extractor's
  route-map/enabled/logger gates, the limit-config manager's tier switch and `<=0`-is-unlimited
  normalization, `RetryAfterCalculator`'s slot-boundary arithmetic, `ThrottleAuditor`'s five-field
  record shape and per-(identity, typeId, slot) suppression, `ThrottleResponder`'s header-vs-audit
  split, and the plugin's route re-match / rethrow-unchanged contract. This is real coverage of every
  branch these classes have — it does not, and cannot, prove that core's `SlidingWindowEnforcer`
  actually throws a 429 for the 101st request, or that Redis is reachable.
- **Wiring inspection** — read directly, not assumed: `etc/webapi_rest/di.xml` registers the extractor
  into `CompositeRequestTypeExtractor` and the `AddRetryAfterHeader` plugin onto
  `RequestValidator::validate()`; `etc/di.xml` registers all five typeIds
  (`proposal-create`, `proposal-open`, `proposal-items`, `proposal-revoke`, `proposal-read`) into
  `CompositeLimitConfigManager`, each pointed at `ProposalLimitConfigManager`. The two lists match
  exactly — ddd-02 flags a typeId present in one but not the other as a silent-unlimited defect, and
  that defect is not present here. This confirms the module is *wired correctly*; it does not confirm
  the wired system *behaves* correctly end to end (that needs the process boundary a unit test cannot
  cross — the real `SlidingWindowEnforcer`, the real Redis-backed `RedisRequestLogger`, the real HTTP
  response with headers actually reaching the wire).

**What remains unverified until the live-HTTP run:** that core's enforcer actually returns 429 on the
101st request against a live Redis-backed stack; that the `Retry-After` header actually reaches the
HTTP client (as opposed to being set on the shared `Response` object, which the unit test confirms but
cannot prove survives Magento's response rendering); that the throttle-audit line actually lands in
`var/log/sales_proposal_audit.log` on disk, written by the web-server process; and every scenario in
ddd-02's verification list (per-identity isolation, per-operation isolation, config-change-takes-effect,
fail-open with no Redis, foreign-429-untouched, audit-suppression-to-one-line, audit-never-blocks).

### The Gap-1 fix applied this session

ddd-02's design specifies the audit `what` payload as `{ event, type_id, endpoint }` — the audit line
must record *which route* was throttled, not only which typeId bucket. The code as found threaded only
`typeId` from the plugin through `ThrottleResponder` to `ThrottleAuditor`; `endpoint` was matched by
the plugin (`$route->getRoutePath()`) and then discarded. Fixed by threading it through all three
collaborators:

- `Plugin/Webapi/AddRetryAfterHeader::matchModuleRoute()` (renamed from `currentModuleTypeId()`) now
  returns `[$typeId, $endpoint]` instead of just `$typeId`, and `aroundValidate()` passes both to
  `ThrottleResponder::onThrottled($typeId, $endpoint)`.
- `Model/Backpressure/ThrottleResponder::onThrottled(string $typeId, string $endpoint)` forwards
  `$endpoint` to `ThrottleAuditor::record($typeId, $endpoint)`.
- `Model/Backpressure/ThrottleAuditor::record()` / `write()` now take `$endpoint` and add it as
  `what.endpoint` in the audit payload, alongside the existing `event` and `type_id`. The
  per-(identity, typeId, slot) suppression key is unchanged — deliberately: `proposal-items` maps two
  distinct routes (`addItems`, `removeItem`) to one bucket, and endpoint was never part of the
  suppression identity, so whichever route hits the auditor first within a slot is the one recorded;
  this matches ddd-02's bucket design (isolation is per-operation-bucket, not per-route).

All five affected unit tests (`ThrottleAuditorTest`, `ThrottleResponderTest`,
`AddRetryAfterHeaderTest`) were updated to assert the endpoint is threaded through and appears in the
logged `what.endpoint` field.

### Files changed this session

- `app/code/Vendor/SalesProposal/Plugin/Webapi/AddRetryAfterHeader.php`
- `app/code/Vendor/SalesProposal/Model/Backpressure/ThrottleResponder.php`
- `app/code/Vendor/SalesProposal/Model/Backpressure/ThrottleAuditor.php`
- `app/code/Vendor/SalesProposal/Test/Unit/Plugin/Webapi/AddRetryAfterHeaderTest.php`
- `app/code/Vendor/SalesProposal/Test/Unit/Model/Backpressure/ThrottleResponderTest.php`
- `app/code/Vendor/SalesProposal/Test/Unit/Model/Backpressure/ThrottleAuditorTest.php`

No other file in the repository was touched. `app/etc/env.php` was explicitly left untouched, and no
cache/Redis flush was run.

### Precondition the user must satisfy before the deferred run

`app/etc/env.php` currently has **no `backpressure/logger/type` entry**. Without it,
`WebapiRequestTypeExtractor::hasRequestLogger()` returns `false` for every request, `extract()` returns
`null` unconditionally, and the module's rate limiting is a **silent no-op** — every request proceeds,
no matter how many, and no 429 is ever produced. This is the documented fail-open contract (ADR-014),
not a bug, but it means: **do not run `RateLimitTest.php` against the store as it stands today** — every
assertion expecting a 429 will fail (or worse, silently pass for the wrong reason if an assertion is
loose) because the extractor never activates. Before the live run, `env.php` needs
`backpressure/logger/type = redis` added, and `sales_proposal/backpressure/enabled = 1` with a short
`period` and low per-tier limits set via store config for a fast test — both spelled out in
`RateLimitTest`'s own class-level ENVIRONMENT docblock.

### Harness command for the deferred live-HTTP run (user to run on their own schedule)

```
ddev exec bash -c 'cd /var/www/html/dev/tests/api-functional && php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit_rest.xml --testsuite "Vendor SalesProposal REST API functional tests"'
```

That testsuite name runs the module's full API suite, not only rate limiting. To target
`RateLimitTest` specifically, either add `--filter RateLimitTest` to the command above, or point at the
file directly:

```
ddev exec bash -c 'cd /var/www/html/dev/tests/api-functional && php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit_rest.xml --filter RateLimitTest'
```

Before running: set `backpressure/logger/type = redis` in `env.php`, flush Redis (or the relevant
cache/backpressure db) so no stale counters bleed across runs, ensure the web-server process can write
`var/log/sales_proposal_audit.log`, and flush the config cache after any `setStoreConfig` the test
performs. `RateLimitTest`'s own docblock repeats all of this — it was written expecting to be run this
way, later, by whoever owns the shared stack at that moment.

### Handoff item — ARCHITECTURE.md / README.md gap (out of scope, not created this session)

ddd-02's file list calls for `ARCHITECTURE.md` documenting the Retry-After slot-end-approximation note
and the Redis-required precondition, and story 003 calls for a README Redis note. **Neither file
exists in the module today** (`app/code/Vendor/SalesProposal/ARCHITECTURE.md` and `README.md` are both
absent). This was out of scope for this session's task and was not created. Recorded here as a handoff
item for whoever closes out bolt 012: the two notes that belong there are (1) `Retry-After` is a
slot-end upper bound, not an exact retry time — under sliding-window smoothing capacity may free
slightly earlier, so the header never under-promises but can over-promise briefly; (2) Redis
(`backpressure/logger/type = redis` in `env.php`) is a deployment precondition for enforcement to do
anything at all — without it every module route is silently unlimited (see precondition section above).

### Verdict

Gap-1 (missing `endpoint` in the throttle audit) is fixed and covered by unit tests; the backpressure
unit suite (38/38) and PSR-12 are both green. The 429/Retry-After/audit path is proven correct at the
unit and wiring level only — the real-HTTP verification list in ddd-02 (12 scenarios) remains to be run
by the user against a Redis-provisioned stack, using the harness command above, once `env.php` carries
the `backpressure/logger/type` entry. The ARCHITECTURE.md/README.md documentation gap is a separate,
explicitly out-of-scope handoff item.
