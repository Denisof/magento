---
id: 003-proposal-domain
unit: 001-proposal-domain
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 006-lifecycle-state-machine
  - 007-domain-events
  - 008-audit-trail-observer
  - 009-expiration-cron
created: '2026-07-11T20:45:00Z'
started: '2026-07-12T01:15:00Z'
completed: '2026-07-12T08:57:40Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-12T01:20:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-12T01:30:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-12T01:35:00Z'
    artifact: adr-007-dispatch-after-commit-audit-fails-soft.md, adr-008-no-self-transitions.md, adr-009-expiry-decided-by-predicate-persisted-by-cron.md
  - name: implement
    completed: '2026-07-12T02:00:00Z'
    artifact: StateMachine, 7 event payloads, audit observer/formatter/handler, ExpiryChecker, cron (110 unit tests)
  - name: test
    completed: '2026-07-12T09:00:00Z'
    artifact: ddd-03-test-report.md (114 unit + 41 integration; 1 critical + 4 other defects fixed)
requires_bolts:
  - 002-proposal-domain
enables_bolts:
  - 004-proposal-management-api
  - 007-checkout-materialization
  - 010-cart-lock-guard
requires_units: []
blocks: true
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 2
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 006-lifecycle-state-machine
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 2
    parallel: true
    stories:
      - id: 007-domain-events
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 009-expiration-cron
        story_type: cron
        agent: magento-cronjob-developer
        domain_context: null
  - group: 3
    parallel: false
    stories:
      - id: 008-audit-trail-observer
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 003-proposal-domain

## Overview

Lifecycle and observability core: the state machine as sole status writer, typed
domain events, the JSON audit-trail observer, and the expiration cron.

## Objective

Full transition matrix enforced and unit-tested; every transition dispatches exactly
one typed event and one audit JSON line; expiration flips via indexed cron batch and
is derived at read time so guard/display never lag.

## Stories Included

- **006-lifecycle-state-machine**: State machine + transition matrix (Must)
- **007-domain-events**: Typed payloads + dispatch (Must)
- **008-audit-trail-observer**: JSON audit log observer (Must)
- **009-expiration-cron**: Cron + read-time expiry derivation (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → Model/StateMachine, Event/, Observer/, Cron/
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- 002-proposal-domain (repository persistence)

### Enables
- 004-proposal-management-api (services call open/revoke transitions)
- 007-checkout-materialization (open→activated transition)
- 010-cart-lock-guard (block event + audit infrastructure)

## Success Criteria

- [ ] Illegal transitions throw `InvalidTransitionException` (full matrix unit-tested)
- [ ] Status written only by StateMachine (architecture rule)
- [ ] Audit lines parse as JSON with who/what/when/IP/result; separate from
  operational log
- [ ] Expiry boundary tests: exactly-now, timezone (UTC stored, store TZ rendered)

## Notes

Unit 001 complete after this bolt.
