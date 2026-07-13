---
id: 012-api-rate-limiting
unit: 006-api-rate-limiting
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 001-request-type-extractor
  - 002-limit-config-manager
  - 003-backpressure-config-wiring
  - 004-retry-after-plugin
created: 2026-07-11T20:45:00Z
started: 2026-07-12T23:00:00Z
completed: '2026-07-13T01:30:00Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T20:44:55Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-12T20:44:55Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-12T23:59:00Z'
    artifact: adr-014-rate-limiting-rides-core-backpressure.md
  - name: implement
    completed: '2026-07-13T00:45:00Z'
    artifact: Model/Backpressure/*, Plugin/Webapi/AddRetryAfterHeader.php, etc/di.xml, etc/webapi_rest/di.xml, etc/adminhtml/system.xml, etc/config.xml (38 unit tests)
  - name: test
    completed: '2026-07-13T01:30:00Z'
    artifact: ddd-03-test-report.md (38/38 unit tests, PSR-12 clean; 429/Retry-After path verified by unit+wiring only, live-HTTP run deferred to user)

requires_bolts:
  - 005-proposal-management-api
enables_bolts: []
requires_units:
  - 002-proposal-management-api
blocks: true

complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 3
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: true
    stories:
      - id: 001-request-type-extractor
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 002-limit-config-manager
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 2
    parallel: true
    stories:
      - id: 003-backpressure-config-wiring
        story_type: configuration
        agent: magento-module-developer
        domain_context: magento-configuration-analyst
      - id: 004-retry-after-plugin
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 012-api-rate-limiting

## Overview

Complete native Backpressure wiring in one bolt: extractor, per-identity limit
config, system.xml + di.xml composites, and the Retry-After plugin.

## Objective

Module REST routes are rate-limited pre-dispatch by core `SlidingWindowEnforcer`
with admin-configurable per-identity thresholds; breaches return 429 + `Retry-After`;
non-module routes and fail-open behavior untouched.

## Stories Included

- **001-request-type-extractor**: typeIds for module service methods (Must)
- **002-limit-config-manager**: Per-identity limits from store config (Must)
- **003-backpressure-config-wiring**: system.xml + di.xml composites + README Redis note (Must)
- **004-retry-after-plugin**: Retry-After on 429 (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [x] **1. Domain Model**: Complete → ddd-01-domain-model.md
- [x] **2. Technical Design**: Complete → ddd-02-technical-design.md
- [x] **3. ADR Analysis** (optional): Complete → adr-014-rate-limiting-rides-core-backpressure.md
- [x] **4. Implement**: Complete → Model/Backpressure/, Plugin/Webapi/, etc/di.xml, etc/webapi_rest/di.xml, etc/adminhtml/system.xml, etc/config.xml
- [x] **5. Test**: Complete → ddd-03-test-report.md

## Dependencies

### Requires
- 005-proposal-management-api (routes/service contracts the extractor matches)

### Enables
- None (terminal protection layer)

## Success Criteria

- [~] API test: request #101 in window → 429 + Retry-After; non-module routes
  unaffected; thresholds changeable in admin — **verified by unit tests + DI/config wiring
  inspection only; the live-HTTP run (`Test/Api/RateLimitTest.php`) is deferred to the user**
  (ddd-03-test-report.md). Do not read this as a plain checkmark: the real `SlidingWindowEnforcer`
  behavior against a Redis-backed stack has not been exercised this session.
- [x] Unit tests: extractor matches only module typeIds; per-identity resolution
  (customer/admin/IP fallback) — 38/38 passing, see ddd-03-test-report.md
- [x] Fail-open verified with unavailable logger — covered by
  `WebapiRequestTypeExtractorTest`; also the standing precondition of the deferred API run, since
  `env.php` currently has no `backpressure/logger/type` entry

## Notes

Zero enforcement code — registration only (~150 LOC + ~20 LOC plugin). Template:
`vendor/magento/module-quote/etc/di.xml:147-159`. Verified on this 2.4.7 install:
enforcement at `module-webapi/Controller/Rest/RequestValidator.php:137`; core sets
no Retry-After anywhere; `Retry-After = period − (gmtTimestamp mod period)`.
