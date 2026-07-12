---
stage: model
bolt: 012-api-rate-limiting
created: 2026-07-12T20:44:55Z
---

## Static Model: api-rate-limiting (bolt 012)

This bolt has almost no domain of its own. Its whole job is to **hand the module's REST routes to a
limiter that already exists** — Magento's Backpressure framework — and to fill the three gaps that
framework leaves: it does not know which of our routes to watch, it does not know our thresholds, and
it never tells a throttled client when to come back. So the "entities" below are mostly *adapters into
core*, and the one real domain fact this bolt owns is the **throttle event** — the record that says a
caller was refused, which FR-15 requires us to keep.

The central decision is made once, here, with evidence, because everything else follows from it.

### The central decision: use core Backpressure, do not build a limiter

**Decided: register into core `SlidingWindowEnforcer`. Write zero enforcement, zero counters, zero
window math.** A custom plugin-based limiter was considered and rejected. The evidence, on this exact
2.4.7 install:

- **The enforcement seam already runs on every REST call, before dispatch, for both auth planes.**
  `Magento\Webapi\Controller\Rest\RequestValidator::validate()`
  (`vendor/magento/module-webapi/Controller/Rest/RequestValidator.php:89`) calls the private
  `checkBackpressure()` (`:137`), which builds a context and calls `$this->backpressureEnforcer->enforce()`
  (`:146`). A `BackpressureExceededException` there becomes a `WebapiException` with
  `HTTP_TOO_MANY_REQUESTS` (`:148-152`). We could not have chosen a better seam if we wrote one: it is
  ahead of authorization-heavy work, it already distinguishes the planes, and it already produces a 429.
- **Per-identity isolation is already correct and is not something we should re-derive.** The Redis key
  is `prefix + typeId + identityType + identity + timeSlot`
  (`vendor/magento/framework/App/Backpressure/SlidingWindow/RedisRequestLogger.php:87-94`). Customer A
  (`identity = "42"`) and customer B (`identity = "77"`) land in different buckets by construction —
  A's flood cannot touch B. A hand-rolled limiter would have to reinvent this and would get the guest
  case subtly wrong.
- **Identity resolution across all three planes is already solved.**
  `Magento\Authorization\Model\IdentityProvider` (`vendor/magento/module-authorization/Model/IdentityProvider.php`)
  maps the authenticated `UserContextInterface` to customer (`:54-66`) or admin, and — the case a
  custom limiter always forgets — falls back to the **remote IP** for a token-less/OAuth integration
  caller (`fetchIdentity()`, `:73-86`). This is the same trust model our own `ActorResolver` uses
  (ADR-010): identity is *resolved from the request*, never accepted as a parameter.
- **Fail-open is already built in and is the behavior we want.** When the Redis logger is absent or
  errors, `SlidingWindowEnforcer::enforce()` catches the `RuntimeException` and lets the request
  proceed (`SlidingWindowEnforcer.php:102-104`). A rate-limiter bug must never take down a route; core
  already guarantees this. A custom limiter would make us the ones who can break every module route.
- **There is a first-party template to copy.** `Magento\Quote\Model\Backpressure\*` plus
  `vendor/magento/module-quote/etc/di.xml:147-162` is exactly the shape we need, proven in core.

**What core does NOT give, and is therefore this bolt's actual work:**

1. It does not know our routes. → a `RequestTypeExtractor` (story 001).
2. It has no thresholds for us, and its defaults live under `sales/backpressure/*`. → a
   `LimitConfigManager` reading our own `system.xml` (story 002), wired into the composites (story 003).
3. **It sets no `Retry-After` header, anywhere.** Verified: nothing in core writes that header on the
   429. → a thin plugin (story 004).
4. **It emits no audit record for a throttled request** — the 429 is thrown *before* any service runs,
   so no domain event fires and our existing audit observer never hears it. FR-15 says it must be
   recorded. → a throttle auditor, designed here (see below), because no other bolt has this seam.

Building a custom limiter would mean re-writing 1–4 *plus* the counter storage, the sliding window, the
per-identity keying, and the fail-open — all of which already exist and are tested. The custom option
is more code, more risk, and its only "advantage" (an exact `Retry-After` from live counters) we
deliberately decline for a Redis-free approximation anyway. **Core wins decisively.**

### Prior decisions in force

- **ADR-011** — domain exceptions carry an `error_code`; HTTP status is decided at the edge by
  `Plugin/Webapi/RenderProposalErrors`. **The 429 is the one edge error that is NOT a domain
  exception**: core throws a bare `Magento\Framework\Webapi\Exception`, not a `ProposalException`, so
  `RenderProposalErrors::aroundMaskException()` passes it straight through untouched (its `MAPPING`
  only knows `ProposalException` subclasses). The 429 body is therefore core's `{"message":"Too Many
  Requests"}` with no `error_code`. Whether to enrich it is an open question (ddd-02, §Error contract).
- **ADR-010** — the actor is resolved from the request, never passed. The throttle event's "who" is
  resolved the same way: from the backpressure identity (customer id / admin id / IP), which is the
  same `UserContextInterface`-derived fact `ActorResolver` uses. An IP-throttled integration caller is
  recorded as `ip:203.0.113.9` — degraded, but never forged and never "unknown" (it always has at
  least an IP).
- **ADR-007** — the audit trail fails soft. The throttle auditor inherits this exactly: a failed audit
  write reports to the operational logger and is swallowed; a logging failure must never turn a 429
  into a 500, and must never turn a *successful* request into a failure.
- **ADR-005** — no application-level cache for proposal data; request-scope identity map only. This
  bolt introduces **one** app-level cache (the throttle-audit suppression window, below). It does not
  violate ADR-005's reasoning: it caches no proposal data, its failure mode is "log a little more,"
  never "show a stale price," and its whole lifetime is a pure TTL. It is called out as an ADR
  candidate all the same (ddd-02).
- **CapPageSize** (`Plugin/Repository/CapPageSize.php`) already states the division of labour in its
  docblock: "the rate limiter counts requests, not the cost of one enormous one." The two protections
  are complementary and neither replaces the other — this bolt counts requests; the page cap bounds one
  request's cost.

### Entities

Nothing in this bolt is persisted as an entity of ours; core owns the only stateful thing (the
per-identity counters in Redis). The "entities" are the request-lifecycle facts we adapt:

- **Request type (typeId)** — the bucket a module operation is counted in. One `typeId` per logical
  operation (`proposal-create`, `proposal-items`, `proposal-revoke`, …). Business rule: a `typeId` is
  returned **only** for a service+method pair that belongs to this module; every foreign or unmapped
  input yields `null`, so no other module's route is ever captured (mirrors
  `WebapiRequestTypeExtractor.php:38-48`). A `typeId` is a stable string and part of the operational
  contract (it is what shows up in the Redis key and in the throttle audit line).

- **Throttle event** — the fact that a caller was refused a module route: *who* (identity tier + id or
  IP), *what* (typeId + endpoint), *when*, *IP*, *result = blocked*. This is the one record this bolt
  owns. It is **not** an `AbstractProposalEventPayload** and does **not** travel the domain-event bus,
  because it happens before any domain code runs (see "The 429 audit gap" below).

### Value Objects

- **LimitConfig(limit, period)** — core's own value object
  (`vendor/magento/framework/App/Backpressure/SlidingWindow/LimitConfig.php`), immutable, two ints. We
  construct it; we do not subclass it. `period` is in seconds.

- **RateLimitPolicy** (conceptual; realized as config reads, not a class) — the admin-tunable shape:
  `enabled` (flag), `customerLimit`, `adminLimit`, `ipLimit`, and a single shared `period`.
  - **Constraint — a limit of 0 (or negative) means "no limit for this tier", never "zero requests
    allowed".** This is a deliberate reading of the bolt's hard constraint that *"a disabled/0 value
    must not lock everyone out."* Core's enforcer rejects when `count > limit`
    (`SlidingWindowEnforcer.php:99`), so a literal `limit = 0` would reject request #1 and lock the
    tier out completely. We refuse that trap: a configured limit `<= 0` resolves to an effectively
    unlimited `LimitConfig`. **This contradicts story 002's edge-case row** ("value passed through as
    configured — admin misconfiguration is visible"); the hard constraint wins, and the contradiction
    is surfaced to the design gate.
  - **Constraint — `enabled = 0` disengages the limiter with zero cost.** The extractor's
    `isEnforcementEnabled()` gate returns `null`, no context is built, the enforcer never runs
    (mirrors `OrderLimitConfigManager::isEnforcementEnabled()`, `OrderLimitConfigManager.php:65-68`).

- **IdentityTier** — one of core's three: `IDENTITY_TYPE_CUSTOMER (1)`, `IDENTITY_TYPE_ADMIN (2)`,
  `IDENTITY_TYPE_IP (0)` (`ContextInterface.php:18-22`). An integration/OAuth caller with no user id
  falls to the IP tier — this is core's fallback (`IdentityProvider::fetchIdentityType()`,
  `:54-57`), not ours to invent. An **unknown** tier is a misconfiguration and throws, exactly as
  `OrderLimitConfigManager.php:54` does — a silent zero limit would be worse than a loud failure.

- **RetryAfterSeconds** — `period − (gmtTimestamp mod period)`. This is the number of seconds to the
  end of the current window slot, and it is **exactly** the slot boundary core uses:
  `SlidingWindowEnforcer.php:82-84` computes `remainder = time % period` and `timeSlot = time −
  remainder`, so the slot ends at `timeSlot + period`, i.e. `time + (period − remainder)`. At a slot
  boundary (`remainder == 0`) the value is `period` — a full window, never 0 or negative. Computed
  from the config period and the clock alone; **no Redis read** (story 004).

### Aggregates

None. This bolt has no aggregate root and touches no table of its own. The only persistent state is
core's Redis counter, whose lifecycle core owns (`incrAndGetFor` sets `expireAt = now + period*3`,
`RedisRequestLogger.php:65`, `SlidingWindowEnforcer.php:89` — three slots retained for the sliding
average, then discarded automatically). Our storage story is therefore "we store nothing that expires
by our hand" — with one exception, the throttle-audit suppression key, whose expiry is its TTL.

### Domain Events

This bolt **consumes** core's enforcement outcome; it does not add a `salesproposal_*` domain event,
and here is the important structural fact:

**The 429 audit gap.** The module's audit trail (unit 001) is driven *entirely* by
`salesproposal_*` domain events dispatched by the `StateMachine` after commit, observed by
`AuditTrailObserver` (`etc/events.xml`, seven `<event>` blocks → one observer). A rate-limit rejection
fires **none** of them: `checkBackpressure()` throws at `RequestValidator.php:148` **before** the
controller dispatches, so no service method executes, no `AbstractProposalEventPayload` is ever built,
and the observer never runs. Therefore the claim in the unit-brief and stories 003/004 —
*"audit of 429s (unit 001's audit observer subscribes)"* — **cannot be true as written**: the observer
subscribes to domain events that a pre-dispatch 429 does not and cannot emit. This is a genuine
contradiction (see the summary), and this bolt must own the throttle audit itself, from the one place
in the lifecycle that sees the 429: the Retry-After plugin's catch block.

So the model adds no domain event, but it adds a **throttle audit fact** written directly to the audit
channel — reusing the audit *log*, not the event *bus*.

### Domain Services

- **RequestTypeExtractor** — operation `extract(service, method, endpoint): ?typeId`. Matches the
  module's service-contract methods (from `SalesProposalApi/etc/webapi.xml`) to typeIds; returns
  `null` for everything else and **never throws** (fail-open NFR — a thrown extractor would degrade
  non-module routes). Gated by `isEnforcementEnabled()`. Dependencies: the limit config manager (for
  the enabled flag and the typeId constants). Mirrors `WebapiRequestTypeExtractor.php`.

- **LimitConfigManager** — operation `readLimit(context): LimitConfig`. Branches on
  `context.getIdentityType()` → the per-tier limit and the shared period from `system.xml`; unknown
  tier throws `RuntimeException`. Also exposes `isEnforcementEnabled(): bool` (consumed by the
  extractor) and `getPeriod(): int` (consumed by the Retry-After calculator — the period is
  tier-independent, so the plugin needs it without building a context). Dependency:
  `ScopeConfigInterface` (store scope). Mirrors `OrderLimitConfigManager.php`.

- **RetryAfterCalculator** — operation `secondsUntilSlotEnd(period, gmtTimestamp): int` =
  `period − (gmtTimestamp mod period)`. Pure arithmetic, unit-testable at slot boundaries, no I/O.
  Dependency: `Magento\Framework\Stdlib\DateTime\DateTime::gmtTimestamp()` (injected, so the clock is a
  test seam — no `time()`).

- **ThrottleAuditor** — operation `record(context/request)`: write one five-field audit line
  (`who / what / when / ip / result=blocked`) to the module's audit channel, **sampled** so a flood of
  refusals does not become a flood of audit lines (see the invariant below). Fail-soft (ADR-007).
  Dependencies: the audit `LoggerInterface` (the `salesProposalAudit` virtualType), the operational
  `LoggerInterface`, `RemoteAddress`, `IdentityProviderInterface`, and a `CacheInterface` (the
  suppression window). Produces the same record *shape* as `AuditRecordBuilder` but by a different path,
  because there is no event payload to feed the builder pre-dispatch.

### Repository Interfaces

None. No entity, no repository.

### Invariants added by this bolt

1. **Only module routes are ever counted.** The extractor returns a typeId exclusively for this
   module's service+method pairs; every core or third-party route gets `null`, no context, no
   enforcement (`BackpressureContextFactory.php:60-63`). A regression here would rate-limit the whole
   shop — the worst possible failure, and the first thing the verification list checks.

2. **A caller is isolated by identity.** Customer A being throttled says nothing about customer B, an
   admin, or an integration on another IP — because the Redis bucket key includes the identity
   (`RedisRequestLogger.php:87-94`). This is core's guarantee; our job is only not to break it (e.g.
   by ever returning a typeId that ignores the identity tier).

3. **A disabled or zero limit never locks anyone out.** `enabled = 0` → no enforcement; a tier limit
   `<= 0` → unlimited, not zero-budget. The one thing a rate limiter must never do is deny a correctly
   configured "off".

4. **The limiter never degrades a route.** No thrown extractor, no thrown Retry-After plugin, no thrown
   auditor; every added seam is fail-open/fail-soft. If Redis is gone the routes work unthrottled; if
   our code is buggy the routes still work.

5. **A throttled request is recorded — once per window, not once per attack.** Every distinct throttled
   identity produces at least one audit line per window slot; the 10,000th identical refusal in the
   same slot produces none, because the audit log must not be the amplifier the attacker is aiming for.
   (This is the deliberate trade-off against FR-15's literal "every rejection"; see the summary.)

### Ubiquitous Language

- **Backpressure** — Magento's native request-rate framework (`Magento\Framework\App\Backpressure`);
  the thing we register into rather than replace.
- **typeId** — the string name of a rate-limit bucket for one operation (`proposal-create`); appears in
  the Redis key and the throttle audit line.
- **Identity tier** — customer / admin / IP; the axis our thresholds vary on and core's counters
  isolate on.
- **Slot / window** — the `period`-length interval a counter covers; `Retry-After` points at its end.
- **Fail-open** — a limiter failure lets the request through (core's default for missing Redis).
- **Fail-soft** — an audit failure is logged operationally and swallowed (ADR-007); the request stands.
- **Throttle event** — the audit fact of one refusal; owned by this bolt, not the domain event bus.
- **Suppression window** — the short-TTL cache key that collapses a flood of identical refusals to one
  audit line.

### Story Coverage

- **001-request-type-extractor** → `RequestTypeExtractor` domain service; invariant 1; "never throws".
- **002-limit-config-manager** → `LimitConfigManager` service; `LimitConfig`/`RateLimitPolicy`/
  `IdentityTier` value objects; the 0-is-unlimited constraint (and its contradiction with story 002).
- **003-backpressure-config-wiring** → `RateLimitPolicy` config shape; invariants 1, 3, 4; the composite
  registration (design detail in ddd-02).
- **004-retry-after-plugin** → `RetryAfterCalculator` + `RetryAfterSeconds` value object; and — beyond
  the story's stated scope — `ThrottleAuditor` and invariant 5, because the plugin's catch block is the
  only lifecycle point that can satisfy FR-15's rate-limit clause (the 429 audit gap).
