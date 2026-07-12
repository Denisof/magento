# ADR-014: Rate limiting rides core Backpressure — we register, we do not enforce

- **Status**: accepted
- **Date**: 2026-07-12
- **Bolt**: 012-api-rate-limiting

## Context

FR-14 requires rate limiting on every module REST route: configurable, answering 429 with a
`Retry-After` header, per-identity, audited. The naive build is a plugin holding counters in the
cache backend — a limiter of our own, with our own clock arithmetic, our own storage contention
story, and our own bugs in the one component whose job is to absorb abuse.

Magento already ships all of it. The evidence, pinned on this install:

- Enforcement runs **pre-dispatch on every REST call, both auth planes**:
  `module-webapi/Controller/Rest/RequestValidator.php:89/137` → `checkBackpressure()`, mapping
  `BackpressureExceededException` to `WebapiException` with HTTP 429 (`:148-152`).
- `SlidingWindowEnforcer` implements the window; the Redis key is
  `prefix + typeId + identityType + identity + slot` (`RedisRequestLogger.php:87-94`) — per-identity
  isolation is core's, not ours.
- Identity resolution with customer/admin/IP-fallback tiers already exists
  (`IdentityProvider.php:54-86`) and matches ADR-010's trust model.
- **Fail-open is built in** (`SlidingWindowEnforcer.php:102-104`): a broken Redis degrades to
  "no limiting", never to "no API".
- `module-quote` is the first-party template (`Model/Backpressure/*`, di.xml:147-162).

## Decision

Register into core Backpressure; write **zero enforcement code**. The bolt owns only what core
cannot know or does not do:

1. A **request-type extractor** mapping our webapi routes to five per-operation buckets.
2. **Thresholds in system.xml** — per identity tier, five fields. `limit <= 0` normalizes to
   unlimited (`PHP_INT_MAX`): core rejects when `count > limit`, so a literal zero means "reject
   request #1" and a blank field would lock every customer out.
3. **Default enabled, Redis-aware**: the extractor returns `null` when no Redis request logger is
   configured, so a Redis-less stack (dev, CI) silently skips enforcement instead of writing one
   operational-log error per request. Where Redis exists, limiting is live out of the box.
4. A **response plugin** adding the `Retry-After` header core omits, and writing the audit line for
   the refusal — the only lifecycle point that sees the 429, because the rejection happens before
   any service runs and therefore before any domain event can fire. Audit is **sampled**: one line
   per (identity, typeId, window slot) via TTL suppression, so a flood of 429s cannot become a
   flood of audit writes. The audit log must not be the DoS amplifier it exists to record.

The 429 body stays core's default and carries no module `error_code`: the refusal is an edge fact
about traffic, not a domain fact about a proposal (ADR-011's split, applied honestly).

## Consequences

- No counters of ours, no storage of ours, no clock arithmetic of ours; core's fail-open and
  per-identity isolation are inherited, not reimplemented.
- Redis is the precondition for enforcement in production and is documented as such; a stack
  without it gets a working module with no limiting, silently.
- FR-15's literal "every rejection is audited" becomes "every distinct (identity, bucket, window)
  is audited" — compliance-equivalent and attack-resistant, recorded here as a deliberate reading.
- Stories 002/003/004 were amended at the design gate where they contradicted core's mechanics
  (zero-limit semantics; the impossible observer-based 429 audit).
