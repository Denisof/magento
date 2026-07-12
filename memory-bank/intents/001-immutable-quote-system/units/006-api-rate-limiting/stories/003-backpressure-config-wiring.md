---
id: 003-backpressure-config-wiring
unit: 006-api-rate-limiting
intent: 001-immutable-quote-system
story_type: configuration
status: ready
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 012-api-rate-limiting
implemented: false
depends_on: [001-request-type-extractor, 002-limit-config-manager]
---

# Story: 003-backpressure-config-wiring

## User Story

**As a** store administrator
**I want** proposal rate-limit thresholds configurable in the admin and the extractor/config manager wired into core's Backpressure composites
**So that** the native `SlidingWindowEnforcer` actually enforces admin-tunable limits on the module's REST routes without any custom enforcement code

## Acceptance Criteria

- [ ] **Given** the admin configuration UI, **When** an administrator opens the module's system.xml section, **Then** enable flag, per-identity limits (customer / admin / IP), and period fields are editable at store scope, and saved values take effect on subsequent API requests without code changes (FR-13: thresholds admin-configurable)
- [ ] **Given** a fresh install with no admin changes, **When** config is read, **Then** `config.xml` defaults yield 100 requests per 3600 seconds for every identity tier
- [ ] **Given** di.xml wiring is deployed, **When** a module REST route is dispatched with Redis backpressure logger configured and the window budget exhausted, **Then** request #101 within the window is rejected pre-dispatch with HTTP 429 by core enforcement — proving the composite registration is effective end to end
- [ ] **Given** the same deployment, **When** any non-module REST route (e.g. core cart or catalog endpoints) is called at any volume, **Then** it is unaffected by this module's registration (extractor returns null; no limit applied)
- [ ] **Given** env.php has no `backpressure/logger/type=redis` (request logger unavailable), **When** module routes are called past the threshold, **Then** requests proceed normally — fail-open, verified per FR-13 / NFR Reliability

## Technical Notes

- di.xml items, mirroring `vendor/magento/module-quote/etc/di.xml:147-162`:
  - `Magento\Framework\App\Backpressure\SlidingWindow\CompositeLimitConfigManager` — `configs` array: one `<item name="{typeId}">` per module typeId pointing at `ProposalLimitConfigManager` (story 002)
  - `Magento\Framework\Webapi\Backpressure\CompositeRequestTypeExtractor` — `extractors` array: `<item name="sales_proposal">` pointing at the module's `WebapiRequestTypeExtractor` (story 001)
  - Place webapi-facing wiring in the appropriate area (`etc/webapi_rest/di.xml` for the extractor composite; note the Quote template uses global `etc/di.xml` — follow whichever scope resolves in this install, webapi_rest preferred so admin/frontend areas load nothing)
- `system.xml`: admin section/group with enable flag, customer/admin/IP limits, period (seconds); `config.xml`: defaults `100` / `3600`, enabled. ACL for the config section rides the module's existing admin resource.
- Core enforcement is automatic pre-dispatch at `vendor/magento/module-webapi/Controller/Rest/RequestValidator.php:137` — this unit writes ZERO enforcement code, only this registration.
- README deployment note (required deliverable): Redis counter backend `backpressure/logger/type=redis` in env.php is required; without it the limiter is inert (fail-open) and never blocks — matching the FR-13 assumption table.
- Integration/API-level verification of the 429 path belongs to the unit's API tests (request #101 → 429); this story makes that test possible.

## Dependencies

### Requires
- 001-request-type-extractor (class registered into `CompositeRequestTypeExtractor`)
- 002-limit-config-manager (class registered into `CompositeLimitConfigManager`; reads the fields defined here)

### Enables
- 004-retry-after-plugin (enforcement must be live for the 429 the plugin decorates to exist)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Redis logger not configured in env.php | Limiter inert, all requests proceed (fail-open); README documents the requirement |
| Admin sets threshold mid-window | New value read on next request via store config; no cache-clear code needed beyond standard config cache flush |
| Two composites, one wired and one missed | Treated as a defect: 429 without limit config (or vice versa) — API test asserts both registrations together via the end-to-end 429 |
| Enforcement disabled via the enable flag | Extractor returns null (story 001 gate); zero overhead beyond core composite iteration on all routes |

## Out of Scope

- Extractor and config manager class implementations (stories 001, 002)
- Retry-After header (story 004)
- Custom enforcement, window math, or counter storage code (core framework)
- Rate limiting of non-module routes; changing core `sales/backpressure/*` settings
- Audit logging of 429s — NOT via unit 001's audit observer, which is structurally impossible: the 429 is thrown pre-dispatch (`RequestValidator::checkBackpressure()`), before any service runs, so no `salesproposal_*` event ever fires. Throttle auditing is owned by story 004's Retry-After plugin, the only lifecycle point that sees the rejection (corrected at the bolt-012 design gate)
