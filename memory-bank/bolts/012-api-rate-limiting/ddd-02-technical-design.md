---
stage: design
bolt: 012-api-rate-limiting
created: 2026-07-12T20:44:55Z
---

## Technical Design: api-rate-limiting (bolt 012)

Registration into core Backpressure, plus the two things core omits: a `Retry-After` header and an
audit line for the refusal. No enforcement code, no counters, no window math (ddd-01, "the central
decision"). Everything below hangs off exactly four seams in core, each pinned to a line.

### The request lifecycle we are inserting into

```text
REST request
  │
  ▼
RequestValidator::validate()                 module-webapi/Controller/Rest/RequestValidator.php:89
  ├─ checkPermissions()  (ACL / self)
  ├─ onlyHttps()
  └─ checkBackpressure(route)                 :137
        │  BackpressureContextFactory::create(service, method, endpoint)   framework/Webapi/Backpressure/BackpressureContextFactory.php:58
        │     └─ CompositeRequestTypeExtractor::extract(...)               framework/Webapi/Backpressure/CompositeRequestTypeExtractor.php:32
        │            ├─ Quote extractor       → null (not ours)
        │            └─ OUR extractor          → "proposal-create" | null   ← STORY 001
        │     context = null  ⟹  no enforcement (every non-module route)   :61-63
        │     context ≠ null  ⟹  RestContext(identity, identityType, typeId, …)  :65
        │
        └─ BackpressureEnforcerInterface::enforce(context)                 RequestValidator.php:146
              = SlidingWindowEnforcer::enforce()                           framework/App/Backpressure/SlidingWindow/SlidingWindowEnforcer.php:76
                 ├─ limit = CompositeLimitConfigManager::readLimit(ctx)    framework/App/Backpressure/SlidingWindow/CompositeLimitConfigManager.php:37
                 │      └─ OUR ProposalLimitConfigManager::readLimit(ctx)   ← STORY 002 (wired STORY 003)
                 ├─ slot math: remainder = t % period; slot = t − remainder  :82-84
                 ├─ count = RedisRequestLogger::incrAndGetFor(...)          RedisRequestLogger.php:61  (key = prefix+typeId+identityType+identity+slot :87-94)
                 ├─ if count > limit  ⟹  throw BackpressureExceededException  :99-101
                 └─ catch RuntimeException ⟹ log + RETURN (FAIL-OPEN)        :102-104
        │
        └─ catch BackpressureExceededException ⟹ throw WebapiException(429)  RequestValidator.php:148-152
                 ▲
                 │  AROUND-PLUGIN on validate()  ← STORY 004 (+ throttle audit, this bolt)
                 │     catch WebapiException(429) for OUR typeId:
                 │        • set Retry-After = period − (t mod period)
                 │        • ThrottleAuditor::record()  (sampled)
                 │        • rethrow unchanged
```

The private `checkBackpressure()` is not interceptable, so the plugin wraps the public `validate()` —
this is the only seam, and it is confirmed at `RequestValidator.php:89/137`.

### Architecture Pattern

**Adapter + registration into a host framework.** No new layer, no aggregate. Four small collaborators
plug into three core extension points (two composites + one plugin), plus one config surface.

```text
┌───────────────────────────────────────────────────────────────┐
│  Presentation / edge (webapi_rest area only)                   │
│   AddRetryAfterHeader (around RequestValidator::validate)      │  ← header + throttle audit trigger
├───────────────────────────────────────────────────────────────┤
│  Application / adapters into core Backpressure                 │
│   WebapiRequestTypeExtractor   → CompositeRequestTypeExtractor │  ← route → typeId
│   ProposalLimitConfigManager   → CompositeLimitConfigManager   │  ← identity tier → LimitConfig
│   RetryAfterCalculator         (pure)                          │
│   ThrottleAuditor              (audit channel + suppression)   │
├───────────────────────────────────────────────────────────────┤
│  Infrastructure                                                │
│   ScopeConfig (system.xml)   DateTime   RemoteAddress          │
│   IdentityProviderInterface (core)   CacheInterface   audit log│
└───────────────────────────────────────────────────────────────┘
        core owns: SlidingWindowEnforcer, RedisRequestLogger (counters), RestContext
```

### Layer responsibilities

1 - **`Model\Backpressure\WebapiRequestTypeExtractor`** (story 001) —
`implements Magento\Framework\Webapi\Backpressure\BackpressureRequestTypeExtractorInterface`. Holds a
static map of `[serviceFqcn][method] => typeId` (below). `extract()`: if the pair is in the map **and**
`$this->config->isEnforcementEnabled()`, return the typeId; else `null`. Never throws (wrap nothing that
can throw; the map lookup and a config flag cannot). Constructor: `ProposalLimitConfigManager $config`.
Mirror of `vendor/magento/module-quote/Model/Backpressure/WebapiRequestTypeExtractor.php:38-48`.

2 - **`Model\Backpressure\ProposalLimitConfigManager`** (story 002) —
`implements Magento\Framework\App\Backpressure\SlidingWindow\LimitConfigManagerInterface`. Constructor:
`ScopeConfigInterface $config`. Holds the module's typeId constants (`REQUEST_TYPE_CREATE = 'proposal-create'`,
…). Methods:
   - `readLimit(ContextInterface $context): LimitConfig` — `switch ($context->getIdentityType())`:
     customer → customer limit, admin → admin limit, IP → ip limit, default →
     `throw new RuntimeException(__('Identity type not found'))` (exactly `OrderLimitConfigManager.php:54`).
     Returns `new LimitConfig($this->normalize($limit), $this->getPeriod())`.
   - `normalize(int $limit): int` — **`$limit <= 0 ? PHP_INT_MAX : $limit`** (the 0-is-unlimited
     decision; ddd-01). Effectively unlimited: core still `incr`s the counter but `count > PHP_INT_MAX`
     is never true, so it never rejects — honoring "a 0 must not lock everyone out" without touching
     core.
   - `isEnforcementEnabled(): bool` — `isSetFlag('sales_proposal/backpressure/enabled', SCOPE_STORE)`.
   - `getPeriod(): int` — `(int)getValue('sales_proposal/backpressure/period', SCOPE_STORE)`; used by
     both `readLimit` and the Retry-After plugin (period is tier-independent).

3 - **`Model\Backpressure\RetryAfterCalculator`** (story 004) — `secondsUntilSlotEnd(int $period, int $now): int`
`= $period - ($now % $period)`. At `$now % $period === 0` returns `$period` (never 0/negative). Pure;
`DateTime $dateTime` is injected only so the caller can pass `gmtTimestamp()` — the calculator itself
takes the timestamp as an argument, so its math is a table-test.

4 - **`Plugin\Webapi\AddRetryAfterHeader`** (story 004) — around-plugin on
`Magento\Webapi\Controller\Rest\RequestValidator::validate()`, declared in **`etc/webapi_rest/di.xml`
only**. Stateless, never mutates `$subject`:

```text
public function aroundValidate(RequestValidator $subject, callable $proceed): void
{
    try {
        $proceed();
    } catch (WebapiException $e) {
        if ($e->getHttpCode() === WebapiException::HTTP_TOO_MANY_REQUESTS
            && ($typeId = $this->currentModuleTypeId()) !== null) {
            $this->throttleResponder->onThrottled($typeId);   // ≤3 lines: header + audit, one delegate
        }
        throw $e;                                             // ALWAYS rethrow, unchanged
    }
}
```
   - `currentModuleTypeId()` re-matches the current route through the same `Router` the validator used,
     and asks `WebapiRequestTypeExtractor::extract()`. Non-null ⟹ ours (so a core `quote-order` 429 is
     rethrown with no header — story 004 AC). This re-match is cheap and avoids reaching into core's
     private context.
   - **`ThrottleResponder`** (single cross-cutting delegate, per `.claude/CLAUDE.md`: "plugins delegate
     in ≤3 lines") does two reactions to the one refusal:
       a. `Retry-After`: `$this->response->setHeader('Retry-After', (string)$this->calculator->secondsUntilSlotEnd($this->config->getPeriod(), $this->dateTime->gmtTimestamp()), true)` on
          `Magento\Framework\Webapi\Rest\Response` — the shared request-scoped response core renders the
          429 onto, so the header survives to the wire. If the period is unreadable, skip the header
          (best-effort; never mask the 429 — story 004 edge case).
       b. `ThrottleAuditor::record($typeId)` — the FR-15 line (below).

5 - **`Model\Backpressure\ThrottleAuditor`** (this bolt; fills the 429 audit gap, ddd-01) —
   ```text
   record(string $typeId): void
     key = 'sp_throttle_' . typeId . '_' . identityType . '_' . identity . '_' . slot   // slot = t − t % period
     if (cache->load(key)) return;                     // already recorded this identity/slot → suppress
     cache->save('1', key, [tag], period);             // TTL = one window; expiry IS the invalidation
     auditLogger->info('audit', {
        who:   identityTier . ':' . identity,           // customer:42 | admin:7 | ip:203.0.113.9
        what:  { event: 'salesproposal_rate_limited', type_id: typeId, endpoint: <route path> },
        when:  ISO-8601 gmt now,
        ip:    remoteAddress ?: 'cli',
        result:'blocked',
     })
   ```
   Same five-field shape as `AuditRecordBuilder::build()` and the same `RESULT_BLOCKED = 'blocked'`
   vocabulary — but written straight to the audit channel, because there is no
   `AbstractProposalEventPayload` pre-dispatch (ddd-01, "the 429 audit gap"). Identity/tier come from
   the injected core `IdentityProviderInterface` (`fetchIdentity()` / `fetchIdentityType()`), the same
   source core keys the counter on, so the audit "who" and the Redis bucket cannot disagree. Wrapped in
   `try/catch (\Throwable)` → operational logger → swallow (ADR-007). Constructor: audit
   `LoggerInterface`, operational `LoggerInterface`, `IdentityProviderInterface`, `RemoteAddress`,
   `DateTime`, `CacheInterface`, `ProposalLimitConfigManager` (for the period/slot).

### typeId ↔ route map (fixed here; the extractor's whole knowledge)

Every route is from `SalesProposalApi/etc/webapi.xml`. Buckets are **per operation**; thresholds are
**per identity tier** (granularity justified below).

| typeId | Service (FQCN) | Method(s) | Routes |
|---|---|---|---|
| `proposal-create` | `ProposalManagementInterface` | `create` | POST `/V1/sales-proposals` |
| `proposal-open` | `ProposalManagementInterface` | `open` | POST `/V1/sales-proposals/:id/open` |
| `proposal-items` | `ProposalManagementInterface` | `addItems`, `removeItem` | POST/DELETE `…/:id/items[/:itemId]` |
| `proposal-revoke` | `ProposalManagementInterface` | `revoke` | DELETE `/V1/sales-proposals/:id` |
| `proposal-read` | `ProposalRepositoryInterface`, `ProposalQueryInterface` | `get`, `getList`, `getMine`, `listMine`, `listForCustomer` | all GETs, both planes |

- **Five buckets, not ten.** Item add/remove share one budget (they are one workflow); all reads share
  one. Writes that carry distinct risk (`create`, `open`, `revoke`) are isolated so hammering one does
  not spend another's budget. `proposal-enable` (bolt 009, absent from `webapi.xml`) is **deliberately
  not mapped yet** — the map is additive; the row lands when the route does.
- **Why reads share a bucket across both planes:** the identity tier already separates a customer's
  reads from an admin's in Redis (`RedisRequestLogger.php:87-94`), so one `proposal-read` typeId does
  not let plane A spend plane B's budget. It keeps the map (and the config-manager `switch`) small.

### di.xml wiring (story 003)

Template: `vendor/magento/module-quote/etc/di.xml:147-162`.

- **`etc/webapi_rest/di.xml`** (REST area only — admin/frontend areas load nothing):
  - Register the extractor into the webapi composite:
    ```xml
    <type name="Magento\Framework\Webapi\Backpressure\CompositeRequestTypeExtractor">
      <arguments><argument name="extractors" xsi:type="array">
        <item name="sales_proposal" xsi:type="object">Vendor\SalesProposal\Model\Backpressure\WebapiRequestTypeExtractor</item>
      </argument></arguments>
    </type>
    ```
  - Declare the Retry-After plugin on `RequestValidator` (alongside the existing
    `RenderProposalErrors` plugin on `ErrorProcessor` in the same area file).
- **`etc/di.xml`** (global — the config manager composite is not a webapi type and the enforcer runs in
  the request scope; register one `<item>` per typeId, all five pointing at the same manager):
    ```xml
    <type name="Magento\Framework\App\Backpressure\SlidingWindow\CompositeLimitConfigManager">
      <arguments><argument name="configs" xsi:type="array">
        <item name="proposal-create" xsi:type="object">Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager</item>
        <item name="proposal-open"   xsi:type="object">Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager</item>
        <item name="proposal-items"  xsi:type="object">Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager</item>
        <item name="proposal-revoke" xsi:type="object">Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager</item>
        <item name="proposal-read"   xsi:type="object">Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager</item>
      </argument></arguments>
    </type>
    ```
  **Both composites, or a defect.** A typeId in the extractor without a matching `configs` entry makes
  `CompositeLimitConfigManager::readLimit()` throw `RuntimeException` (`:43`) — which the enforcer
  swallows as fail-open (`SlidingWindowEnforcer.php:102`), so the route silently goes *unlimited*. The
  reverse (config without extractor) simply never fires. The API test asserts both registrations
  together via the end-to-end 429 (story 003 edge case).

### Config design (system.xml + config.xml, story 003)

Its own section (there is none today; the module ships no `system.xml`/`config.xml` yet). ACL rides the
existing `Vendor_SalesProposal::proposal` resource tree (`SalesProposalApi/etc/acl.xml`).

**`etc/adminhtml/system.xml`** — section `sales_proposal`, group `backpressure` ("Rate limiting"),
store-scoped, mirroring `vendor/magento/module-quote/etc/adminhtml/system.xml:21-49`:

| Field | Path | Type | Note |
|---|---|---|---|
| `enabled` | `sales_proposal/backpressure/enabled` | Yes/No | off ⟹ zero cost, no enforcement |
| `customer_limit` | `sales_proposal/backpressure/customer_limit` | text (int) | `<=0` ⟹ unlimited (field comment) |
| `admin_limit` | `sales_proposal/backpressure/admin_limit` | text (int) | `<=0` ⟹ unlimited |
| `ip_limit` | `sales_proposal/backpressure/ip_limit` | text (int) | integrations/guests |
| `period` | `sales_proposal/backpressure/period` | select | seconds; reuse Quote-style `PeriodSource`/`PeriodValue` |

Limits `depends` on `enabled` (as Quote does). A field comment on the `*_limit` fields states plainly
that `0` means *no limit for this tier*, not *zero requests* — because we chose the safe reading over
story 002's literal pass-through, and an admin must not be surprised by it.

**`etc/config.xml` defaults:** `customer_limit = 100`, `admin_limit = 100`, `ip_limit = 100`,
`period = 3600` (FR-13's `LimitConfig(100, 3600)`).
**`enabled` default is an open question** (see below): story 003 wants `enabled = 1`; the evidence says
default-on without Redis makes core write one operational-log error *per module request*
(`SlidingWindowEnforcer.php:103`). Design recommendation: `enabled = 1` **and** the README/deployment
contract makes Redis a precondition of enabling — with the optional extractor hardening below as the
belt-and-braces.

**Granularity — why per-tier thresholds, per-operation buckets.** Per-operation buckets give isolation
(a `create` flood does not spend the `read` budget) and observability (the Redis key names the operation
under attack). Per-tier thresholds keep the config to five fields instead of *typeId × tier* (25) — an
explosion no admin wants to tune. All five buckets share the same per-tier number by decision; if one
operation ever needs its own budget, that is an additive config field and an ADR, not a redesign.

### Storage & expiry

- **Rate-limit counters: core's Redis, not ours.** `RedisRequestLogger.incrAndGetFor` sets
  `expireAt = now + period*3` (`:65`, arg from `SlidingWindowEnforcer.php:89`) — three slots retained
  for the sliding average, then auto-discarded. We store, invalidate, and expire **nothing** here.
  Request-scope storage would be useless (a limiter must see across requests); this is why core uses
  Redis and why the README mandates it.
- **Throttle-audit suppression key: `CacheInterface`, TTL = `period`.** The only thing this bolt writes.
  Its invalidation story is its TTL: the key lives exactly one window and then vanishes; there is no
  active invalidation and none is needed. If the cache backend is unavailable the auditor fails soft —
  it simply stops de-duplicating (logs a little more), never errors. This is an app-level cache and so
  is called out against ADR-005 (ADR candidate 3) — but it caches no proposal data and its worst failure
  is a verbose log, not a stale price.

### Security design

- **No cross-identity leakage.** Enforced by core's key composition (`RedisRequestLogger.php:87-94`);
  our contribution is only *not to break it* — the config manager varies the limit by tier but the
  bucket is keyed by identity, so A's refusals never touch B. Verified explicitly (verification #4).
- **Both planes covered.** `checkBackpressure()` runs for `self` (customer) and ACL (admin/integration)
  routes alike — it is upstream of the plane distinction. The IP tier catches token-less integration
  callers (`IdentityProvider::fetchIdentityType()` `:54-57`).
- **ACL:** the config section is admin-only under the module's existing resource tree; no new ACL.
- **Fail-open is a security property here, stated:** the limiter must never be a way to take a route
  *down*. Every added seam (extractor, plugin, auditor) is fail-open/fail-soft; a bug in this bolt
  cannot 500 a route or block a legitimate call.
- **Audit as anti-abuse evidence, not as an attack surface:** the suppression window (invariant 5)
  exists precisely so an attacker cannot turn the compliance requirement into a disk-fill amplifier.

### Error contract (429 body) — a decision left open

The 429 is a bare `Magento\Framework\Webapi\Exception`, not a `ProposalException`, so
`RenderProposalErrors::aroundMaskException()` passes it through untouched — the body is core's
`{"message":"Too Many Requests"}` with **no `error_code`**. ADR-011 says *domain* exceptions carry an
`error_code`; a 429 is an edge/infrastructure refusal, not a domain fact, so its absence is defensible.
Story 004 also insists the exception be "rethrown unchanged." Adding a `rate_limited` `error_code` for
API-doc symmetry would mean constructing a *new* WebapiException with details — which breaks "unchanged"
and buys little. **Recommendation:** leave the body as core's; document `Retry-After` + status `429` in
API_DOCUMENTATION.md without an `error_code`. Flagged as ADR candidate 2 for the gate.

### Files (Stage 4 will create; none exist today)

```text
Vendor/SalesProposal/
├── etc/di.xml                                     + CompositeLimitConfigManager <configs> (5 items)
├── etc/webapi_rest/di.xml                         + CompositeRequestTypeExtractor item + Retry-After plugin
├── etc/adminhtml/system.xml                       sales_proposal/backpressure group (NEW file)
├── etc/config.xml                                 defaults 100 / 3600 (NEW file)
├── Model/Backpressure/WebapiRequestTypeExtractor.php
├── Model/Backpressure/ProposalLimitConfigManager.php
├── Model/Backpressure/RetryAfterCalculator.php
├── Model/Backpressure/ThrottleAuditor.php
├── Model/Backpressure/Config/PeriodSource.php + PeriodValue.php + LimitValue.php  (mirror Quote, optional)
├── Plugin/Webapi/AddRetryAfterHeader.php  (+ ThrottleResponder collaborator)
├── ARCHITECTURE.md                                Retry-After = slot-end approximation note; Redis-required note
└── Test/Unit/… + Test/Api/…
```

### NFR implementation

- **Zero overhead on non-module routes:** the extractor is one array lookup + one config flag and
  returns `null`; core then builds no context (`BackpressureContextFactory.php:61-63`). No query, no
  cache read for a route that is not ours.
- **Retry-After is Redis-free and approximate:** `period − (t mod period)` is the slot-end upper bound;
  under sliding-window smoothing (`SlidingWindowEnforcer.php:93-97`) capacity may free slightly earlier,
  so the header never *under*-promises. One-line note required in ARCHITECTURE.md (story 004 AC).
- **Optional hardening (open question 4):** the extractor could also read
  `DeploymentConfig('backpressure/logger/type')` once and return `null` when no Redis logger is
  configured — turning "enabled but no Redis" from *core logs an error every request* into *silent no-op*.
  Cheap (DeploymentConfig is memory-cached), but it deviates from the pure Quote template, so it is
  offered to the gate rather than baked in.

---

## Verification list (executable by the API-test author, literally)

Environment: `backpressure/logger/type=redis` in `env.php`; `sales_proposal/backpressure/enabled=1`,
`customer_limit=5`, `period=60` for a fast test (tune via `config.php`/`setStoreConfig`). Warm Redis
between cases or use distinct identities so slots do not bleed.

1. **Happy path, under the limit.** As an authenticated customer, POST `/V1/sales-proposals` 5 times in
   one 60s window → each returns its normal status (200/201/4xx-validation), **never 429**, and **no
   `Retry-After`** header appears.

2. **429 over the limit, with a real Retry-After.** Same identity, same window, request #6 →
   HTTP **429**, body `{"message":"Too Many Requests"}`, and a **`Retry-After` header present** whose
   value is an integer in `[1 … 60]` and equals `period − (gmtTimestamp mod period)` (assert
   `>= 1 && <= period`; assert `== period` when the request lands exactly on a slot boundary).

3. **Non-module routes are untouched.** Hammer a core route (e.g. `POST /V1/carts/mine` or any catalog
   GET) far past 5 in the window → **never** a 429 from *this* module's config; the module's own limits
   do not apply (extractor returns `null`). (If Quote's own backpressure is enabled, isolate by using a
   route with no core backpressure.)

4. **Per-identity isolation — A's flood must not throttle B.** Customer A exhausts `proposal-create`
   (gets a 429 on #6). In the *same window*, customer B POSTs `/V1/sales-proposals` once → **not 429**,
   normal response. Repeat with an admin token and an IP-only integration token → each has an
   independent budget.

5. **Per-operation isolation.** Customer A exhausts `proposal-create` (429 on create). In the same
   window A calls a `proposal-read` route (GET `/V1/sales-proposals/mine`) → **not 429** (different
   bucket).

6. **Config change takes effect without code change.** With the customer at the 429 wall, raise
   `customer_limit` to 100 and flush config cache → the next create in a *fresh* window succeeds;
   lower it back to 1 → request #2 is 429. (Asserts story 003 AC: admin-tunable, store config read per
   request.)

7. **Disabled never locks out.** Set `enabled=0`, flush config → POST `/V1/sales-proposals` 50 times →
   **zero** 429s. Then set `customer_limit=0`, `enabled=1`, flush → 50 requests still yield **zero**
   429s (0 = unlimited, the safe reading — NOT a zero-budget lockout).

8. **Fail-open with no Redis.** Remove `backpressure/logger/type` from `env.php` → module routes past
   the threshold **all proceed** (no 429); the request logger is inert (`SlidingWindowEnforcer.php:102-104`).

9. **Retry-After only for our typeIds.** Force a core `quote-order` 429 (Quote backpressure at limit) →
   response has **no** `Retry-After` from this module (the plugin's `currentModuleTypeId()` returns
   `null`, so it rethrows untouched). Force a module 429 → header present. Same plugin, opposite outcome.

10. **Throttle audit — recorded, and sampled.** Drive customer A to 30 consecutive 429s in one window →
    `var/log/sales_proposal_audit.log` gains **exactly one** new line for that (identity, typeId, slot),
    a parseable JSON object with `who="customer:<id>"`, `what.event="salesproposal_rate_limited"`,
    `what.type_id="proposal-create"`, a `when`, an `ip`, and `result="blocked"`. In the *next* window a
    fresh 429 produces one more line. (Asserts FR-15's rate-limit clause AND the anti-amplification
    invariant: 30 refusals ⟹ 1 line, not 30.)

11. **Audit never blocks the request.** With the audit log path made unwritable, a module 429 still
    returns 429 + `Retry-After` (the auditor fails soft, ADR-007); the operational log carries the
    swallowed error, the client sees no difference.

12. **Unit-level (not API):** extractor returns a typeId for every mapped `(service, method)` and
    `null` for a sample of foreign services (e.g. `CartManagementInterface::placeOrder`), unknown
    methods, empty strings — and `null` for a mapped method when `enabled=0`. Config manager resolves
    customer/admin/IP branches and throws `RuntimeException` on an unknown tier. `RetryAfterCalculator`
    at `t % period == 0` returns `period`; mid-slot returns `period − remainder`.

13. `setup:upgrade`, `setup:di:compile`, PHPCS (PSR-12) all green; the existing suite stays green.

---

## ADR candidates (do NOT edit decision-index.md; for the gate to decide)

1 - **Rate limiting is registration into core Backpressure, not a custom limiter — and the module owns
    the 429 audit that the domain-event bus structurally cannot see.** Records the central build-vs-use
    decision (with the four core seams) *and* the correction to the unit-brief/stories: a pre-dispatch
    429 fires no `salesproposal_*` event, so the audit observer never hears it; the Retry-After plugin's
    catch block is the FR-15 seam. High value — this contradicts three prior artifacts.

2 - **The 429 is not a domain exception, so it carries no `error_code` (a stated exception to ADR-011).**
    Documents why `RenderProposalErrors` does not touch it and why the body stays core's default.

3 - **A single app-level cache is permitted — for log suppression, not data (a scoped exception to
    ADR-005).** The throttle-audit suppression window is TTL-only, caches no proposal data, and fails
    soft to "log more." Worth recording so the next reader does not think ADR-005 was simply ignored.

## Open questions for the design gate

1 - **Default `enabled`?** Story 003 says default-on; the evidence
    (`SlidingWindowEnforcer.php:103` + `RequestLoggerFactory.php:51`) shows default-on **without Redis**
    makes core write one operational-log error per module request. Ship `enabled=1` and make Redis a
    documented precondition, or ship `enabled=0` (Quote's conservative default) and let ops turn it on?

2 - **Enrich the 429 body with `error_code:"rate_limited"`** for API-doc symmetry (breaks story 004's
    "rethrow unchanged"), or leave it as core's `{"message":"Too Many Requests"}`? (Recommendation: leave.)

3 - **Bucket granularity:** are five buckets right, or does `proposal-read` (all GETs, both planes) need
    to split so a chatty account UI is not throttled with a scripted export? (Recommendation: five;
    split later additively if telemetry shows contention.)

4 - **Adopt the optional extractor hardening** (return `null` when no Redis logger is configured, to
    suppress core's per-request fail-open error log), accepting a small deviation from the Quote
    template? (Recommendation: yes if default `enabled=1`.)

5 - **Contradiction to resolve explicitly:** story 002's edge-case table says a zero/negative limit is
    "passed through as configured" (⟹ lockout); this design makes `<=0` mean *unlimited* to satisfy the
    bolt's hard constraint that "a disabled/0 value must not lock everyone out." Confirm the hard
    constraint wins and amend the story.
