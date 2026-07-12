---
id: 004-retry-after-plugin
unit: 006-api-rate-limiting
intent: 001-immutable-quote-system
story_type: module
status: ready
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 012-api-rate-limiting
implemented: false
depends_on: [001-request-type-extractor]
---

# Story: 004-retry-after-plugin

## User Story

**As an** API client integrating with the proposal endpoints
**I want** 429 responses to carry a `Retry-After` header
**So that** my client can back off for the right interval instead of guessing, per FR-13 (core Backpressure sets no Retry-After anywhere)

## Acceptance Criteria

- [ ] **Given** a module route whose window budget is exhausted, **When** request #101 within the window is rejected, **Then** the response is HTTP 429 with a `Retry-After` header whose value is `period − (gmtTimestamp mod period)` seconds (time to the end of the current window slot), and the original `WebapiException` is rethrown unchanged
- [ ] **Given** the 429 originates from a typeId NOT in this module's set (e.g. core `quote-order`), **When** the plugin catches the exception, **Then** it rethrows without adding any header — other modules' backpressure behavior is untouched
- [ ] **Given** any non-429 exception or a successful `validate()` call, **When** the plugin runs, **Then** it is pass-through: no header, no swallowed exception, no behavior change
- [ ] **Given** the Retry-After computation, **When** the header value is produced, **Then** it is computed from the limit config (story 002) and the current GMT timestamp only — NO Redis read — and the slot-end approximation under sliding-window smoothing is documented (one-line note in ARCHITECTURE.md)
- [ ] **Given** the unit test suite, **When** the plugin is tested, **Then** it covers: 429 for own typeId (header set + rethrow), 429 for foreign typeId (no header), non-429 exception (pass-through), and the timestamp-to-seconds math at slot boundaries

## Technical Notes

- Around-plugin on `Magento\Webapi\Controller\Rest\RequestValidator::validate()` — the private `checkBackpressure()` (enforced at `vendor/magento/module-webapi/Controller/Rest/RequestValidator.php:137`) is not interceptable, so `validate()` is the seam. ~20 LOC.
- Flow: `try { return $proceed($request); } catch (WebapiException $e) { if 429 && current request maps to one of the module's typeIds (via story 001 extractor / typeId set): resolve LimitConfig, set `Retry-After = period − (gmtTimestamp mod period)` on the response, rethrow; else rethrow. }` Always rethrow — the plugin never converts the failure.
- Declare the plugin in `etc/webapi_rest/di.xml` only (REST area; zero load elsewhere). Plugin must be stateless, never mutate `$subject`, and lives outside the plugged class's module per project constraints.
- Retry-After is an approximation: `SlidingWindowEnforcer` smooths across the previous slot, so the true reset moment may differ slightly; slot-end is the documented, Redis-free upper bound (ARCHITECTURE.md note required).
- This unit writes ZERO enforcement code — the 429 itself comes from core pre-dispatch enforcement; this plugin only decorates it with a header.
- GMT timestamp via injected `Magento\Framework\Stdlib\DateTime\DateTime` (`gmtTimestamp()`); no `time()` calls, keeps the math unit-testable.

## Dependencies

### Requires
- 001-request-type-extractor (defines the module typeId set the plugin filters on)
- (Runtime, not implementation: 003-backpressure-config-wiring must be deployed for a real 429 to exist end to end)

### Enables
- None (terminal story of the unit)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| 429 raised for a non-module typeId | Rethrown untouched, no Retry-After — never alters other modules' routes |
| Request timestamp exactly at a slot boundary (`gmtTimestamp mod period == 0`) | Header value is `period` (full window), never 0 or negative |
| Limit config unreadable when building the header | Rethrow the 429 without the header — header is best-effort, plugin must never mask or replace the core exception (fail-open NFR) |
| Non-WebapiException thrown by `validate()` | Not caught / pass-through; plugin only handles the 429 `WebapiException` path |

## Out of Scope

- Reading live counters from Redis for an exact reset time (documented approximation instead)
- Emitting or altering the 429 itself (core enforcement); changing status codes or response body
- Retry-After on non-module routes or core typeIds (e.g. `quote-order`)
- ~~Audit logging of rate-limit rejections (unit 001's audit observer, FR-15)~~ **Pulled INTO this story at the bolt-012 design gate**: the observer can never see a 429 (thrown pre-dispatch, no event fires), so this plugin's catch path writes the audit line itself — sampled to one line per (identity, typeId, window slot) via TTL suppression, so a flood of 429s cannot flood the audit log (FR-15 satisfied by compliance-equivalent, attack-resistant recording)
