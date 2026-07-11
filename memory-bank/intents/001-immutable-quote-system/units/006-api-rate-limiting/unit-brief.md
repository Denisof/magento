---
unit: 006-api-rate-limiting
intent: 001-immutable-quote-system
unit_type: module
phase: inception
status: ready
created: 2026-07-11T20:35:00Z
updated: 2026-07-11T20:35:00Z
---

# Unit Brief: API Rate Limiting

## Purpose

Wire the module's REST routes into Magento's native Backpressure framework (2.4.6+):
a `RequestTypeExtractor` mapping the module's service-contract methods to typeIds, a
`LimitConfigManagerInterface` returning per-identity limits from system.xml config,
di.xml composite registration, and the `Retry-After` header plugin core doesn't
provide. ~150 LOC of registration code — zero enforcement code (SlidingWindowEnforcer
runs pre-dispatch automatically).

## Scope

### In Scope
- `WebapiRequestTypeExtractor`: matches module service classes/methods (e.g.
  `ProposalManagementInterface::create` → `proposal-create`), returns null otherwise
- `ProposalLimitConfigManager`: branches on `ContextInterface::getIdentityType()`
  (customer / admin / IP fallback for integrations) → `LimitConfig(limit, period)`
  from store config (default 100 req/hour)
- `system.xml` section + `config.xml` defaults (thresholds admin-configurable)
- di.xml items into `CompositeRequestTypeExtractor` + `CompositeLimitConfigManager`
  (Quote module's `OrderLimitConfigManager` wiring as template,
  `vendor/magento/module-quote/etc/di.xml:147-159`)
- Around-plugin on `Magento\Webapi\Controller\Rest\RequestValidator::validate()`:
  on 429 `WebapiException` for own typeIds, set
  `Retry-After = period − (gmtTimestamp mod period)` (slot end, from limit config —
  no Redis read), rethrow
- README deployment note: `backpressure/logger/type=redis` in env.php required;
  without it limiter is inert (fail-open)

### Out of Scope
- Any custom window math / enforcement (core `SlidingWindowEnforcer`); non-module
  routes; audit of 429s (unit 001's audit observer subscribes)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-13 | Rate limiting via native Backpressure + Retry-After | Must |

---

## Domain Concepts

### Key Entities
| Entity | Description | Attributes |
|--------|-------------|------------|
| typeId | Rate-limit bucket per operation | proposal-create, proposal-items, proposal-enable, … |
| LimitConfig | Threshold per identity type | limit, period (seconds) |

### Key Operations
| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| extract | Route → typeId | service class + method | typeId or null |
| readLimit | Identity-aware threshold | ContextInterface | LimitConfig |
| Retry-After plugin | Header on 429 | caught WebapiException | response header + rethrow |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 4 |
| Must Have | 4 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Type | Priority | Status |
|----------|-------|------|----------|--------|
| 001-request-type-extractor | typeId extractor for module methods | module | Must | Planned |
| 002-limit-config-manager | Per-identity limits from store config | module | Must | Planned |
| 003-backpressure-config-wiring | system.xml + config defaults + di.xml composites | configuration | Must | Planned |
| 004-retry-after-plugin | Retry-After header on 429 | module | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 002-proposal-management-api | Service contracts/routes the extractor matches |

### Depended By
| Unit | Reason |
|------|--------|
| — | Terminal protection layer |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| Redis | Backpressure counters | Medium — without it limiter inert (fail-open, documented) |
| Magento Backpressure framework | Enforcement engine | Low (2.4.6+ floor stated) |

---

## Technical Context

### Suggested Technology
Mirror `Magento\Quote\Model\Backpressure\{WebapiRequestTypeExtractor,
OrderLimitConfigManager}`; plugin declared in webapi_rest area di.xml only.

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| CompositeRequestTypeExtractor / CompositeLimitConfigManager | DI | di.xml items |
| RequestValidator | Plugin | around validate() |

### Data Storage
None — counters live in Redis via core `RedisRequestLogger`.

---

## Constraints

- Fail-open must be preserved (never degrade non-module routes) — reliability NFR
- Retry-After is a slot-end approximation under sliding-window smoothing — one-line
  note in ARCHITECTURE.md
- 429s must reach the audit log (event/observer path, unit 001)

---

## Success Criteria

### Functional
- [ ] API test: request #101 within window → 429 + `Retry-After`; non-module routes
  unaffected; thresholds changeable in admin
- [ ] Unit tests: extractor returns typeIds only for module methods; per-identity
  limit resolution (customer/admin/IP)
- [ ] Fail-open verified with unavailable logger

### Non-Functional
- [ ] Zero overhead on non-module routes beyond core composite iteration

### Quality
- [ ] ≥80% unit coverage; PHPUnit green; PSR-12 clean

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 012-api-rate-limiting | ddd | 001, 002, 003, 004 | Complete Backpressure wiring |

---

## Notes

Typed `module` (not `configuration`) per specialist review: FR-13 is mostly code;
system.xml is the smallest story. Verified against this install (2.4.7): enforcement
point `module-webapi/Controller/Rest/RequestValidator.php:137`, no Retry-After
anywhere in core.
