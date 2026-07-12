---
id: 002-limit-config-manager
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

# Story: 002-limit-config-manager

## User Story

**As a** platform operator
**I want** per-identity rate-limit thresholds for proposal endpoints read from store configuration
**So that** customers, admins, and IP-identified integration callers each get an appropriate, admin-tunable request budget (default 100 requests/hour)

## Acceptance Criteria

- [ ] **Given** a backpressure context with `ContextInterface::IDENTITY_TYPE_CUSTOMER`, **When** `readLimit($context)` is called, **Then** it returns a `LimitConfig` built from the customer limit and period in store config
- [ ] **Given** a backpressure context with `ContextInterface::IDENTITY_TYPE_ADMIN`, **When** `readLimit($context)` is called, **Then** it returns a `LimitConfig` built from the admin limit and period in store config
- [ ] **Given** a backpressure context with `ContextInterface::IDENTITY_TYPE_IP` (integration/OAuth caller without a user identity falls back to IP), **When** `readLimit($context)` is called, **Then** it returns a `LimitConfig` built from the IP-tier limit and period in store config
- [ ] **Given** no admin has changed the configuration, **When** `readLimit()` is called for any identity type, **Then** the resolved config equals the default `LimitConfig(100, 3600)` — 100 requests per hour (defaults land in `config.xml`, story 003)
- [ ] **Given** the unit test suite, **When** per-identity resolution is tested for customer, admin, and IP contexts (and an unknown identity type), **Then** each branch is covered, including the illegal/unknown-identity path

## Technical Notes

- Implement `Vendor\SalesProposal\Model\Backpressure\ProposalLimitConfigManager` implementing `Magento\Framework\App\Backpressure\SlidingWindow\LimitConfigManagerInterface` — mirror `Magento\Quote\Model\Backpressure\OrderLimitConfigManager` (`vendor/magento/module-quote/Model/Backpressure/OrderLimitConfigManager.php`): switch on `$context->getIdentityType()`, read thresholds via injected `ScopeConfigInterface` (store scope), return `new LimitConfig($limit, $period)`; unknown identity type throws `RuntimeException` as in core.
- Expose `isEnforcementEnabled()` flag read (consumed by story 001's extractor) and the module typeId constants, following the `OrderLimitConfigManager::REQUEST_TYPE_ID` precedent.
- Config paths belong to the module's own system.xml section (fields delivered in story 003); this story defines the reads and the class contract.
- Core enforcement is automatic pre-dispatch at `vendor/magento/module-webapi/Controller/Rest/RequestValidator.php:137` — this unit writes ZERO enforcement code; this class only supplies numbers to `SlidingWindowEnforcer`.
- Strict types, PSR-12, constructor injection, PHPDoc; unit tests in `Test/Unit` in the same commit (≥80% coverage of the class).

## Dependencies

### Requires
- None (within this unit)

### Enables
- 003-backpressure-config-wiring (registers this manager into `CompositeLimitConfigManager`; supplies the system.xml/config.xml values it reads)
- 004-retry-after-plugin (reads the same limit config to compute seconds to window-slot end)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Unknown identity type in context | `RuntimeException` thrown (core precedent) — surfaces as a misconfiguration, never a silent zero limit |
| Config value missing/empty at store scope | Falls back to `config.xml` defaults (100/3600); cast to int, no fatals |
| Zero or negative configured limit | Normalized to UNLIMITED (`PHP_INT_MAX`), documented in the field comment (story 003). Amended at the bolt-012 design gate: core's `SlidingWindowEnforcer` rejects when `count > limit`, so a literal `0` means "reject request #1" — a blank or zeroed field would lock every customer out of the module, which is the opposite of a visible misconfiguration |
| Different store scopes with different thresholds | Store-scope read returns the current store's values |

## Out of Scope

- system.xml field definitions and config.xml defaults themselves (story 003)
- di.xml composite registration (story 003)
- Enforcement, counters, Redis interaction (core `SlidingWindowEnforcer` / `RedisRequestLogger`)
- Retry-After computation (story 004)
