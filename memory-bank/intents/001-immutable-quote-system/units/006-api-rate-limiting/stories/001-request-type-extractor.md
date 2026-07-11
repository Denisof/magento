---
id: 001-request-type-extractor
unit: 006-api-rate-limiting
intent: 001-immutable-quote-system
story_type: module
status: ready
priority: must
created: 2026-07-11T20:40:00Z
assigned_bolt: 012-api-rate-limiting
implemented: false
depends_on: []
---

# Story: 001-request-type-extractor

## User Story

**As a** platform operator
**I want** the module's REST service-contract methods mapped to Backpressure typeIds
**So that** core's `SlidingWindowEnforcer` rate-limits proposal endpoints per operation while leaving every other REST route untouched

## Acceptance Criteria

- [ ] **Given** a REST call resolving to `ProposalManagementInterface::create`, **When** `extract($service, $method, $endpoint)` is invoked by `CompositeRequestTypeExtractor`, **Then** it returns typeId `proposal-create`
- [ ] **Given** any other module service-contract method (items management, enable, revoke, etc.), **When** `extract()` is invoked, **Then** the corresponding module typeId (e.g. `proposal-items`, `proposal-enable`) is returned per the service class + method mapping
- [ ] **Given** a service/method combination that does not belong to this module (e.g. `Magento\Quote\Api\CartManagementInterface::placeOrder` or any core route), **When** `extract()` is invoked, **Then** it returns `null` so the route is not registered for module backpressure
- [ ] **Given** the unit test suite, **When** the extractor is tested against the full matrix of module methods plus a sample of non-module services/methods, **Then** only module typeIds are ever returned and every non-module input yields `null`
- [ ] **Given** rate limiting is disabled in store config, **When** `extract()` is invoked for a module method, **Then** it returns `null` (no enforcement registration), mirroring `WebapiRequestTypeExtractor`'s `isEnforcementEnabled()` gate

## Technical Notes

- Implement `Vendor\SalesProposal\Model\Backpressure\WebapiRequestTypeExtractor` implementing `Magento\Framework\Webapi\Backpressure\BackpressureRequestTypeExtractorInterface` — mirror `Magento\Quote\Model\Backpressure\WebapiRequestTypeExtractor` (`vendor/magento/module-quote/Model/Backpressure/WebapiRequestTypeExtractor.php`), which matches on service interface FQCN + method name and consults its config manager's enabled flag.
- typeId constants live with the limit config manager (story 002), following `OrderLimitConfigManager::REQUEST_TYPE_ID` precedent; one typeId per operation bucket (e.g. `proposal-create`, `proposal-items`, `proposal-enable`).
- Match against the module's service contracts from unit 002-proposal-management-api (both sales-plane and customer-plane methods, per FR-12).
- Core enforcement is automatic pre-dispatch at `vendor/magento/module-webapi/Controller/Rest/RequestValidator.php:137` — this unit writes ZERO enforcement code, only registration. Returning a non-null typeId is what opts a route into enforcement.
- Constructor injection only; strict types; PSR-12; unit tests in `Test/Unit` in the same commit.

## Dependencies

### Requires
- None (within this unit; consumes service contracts from unit 002-proposal-management-api)

### Enables
- 003-backpressure-config-wiring (registers this extractor into `CompositeRequestTypeExtractor`)
- 004-retry-after-plugin (plugin acts only on this extractor's typeId set)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Same method name on a foreign service (e.g. another module's `create`) | Service FQCN does not match → `null`; no cross-module capture |
| Module service class but unknown/new method not in the mapping | `null` — unmapped methods are not silently bucketed |
| Enforcement disabled in config | `null` for module methods; limiter never engages |
| Extractor throws nothing on odd input (empty strings) | Returns `null`; never throws — must not degrade non-module routes (fail-open NFR) |

## Out of Scope

- Any window math or enforcement logic (core `SlidingWindowEnforcer` handles it)
- Limit values / identity resolution (story 002)
- di.xml composite registration (story 003)
- Retry-After header (story 004)
- Non-module (core or third-party) routes
