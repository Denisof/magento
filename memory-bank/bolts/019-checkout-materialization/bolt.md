---
id: 019-checkout-materialization
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 006-re-enable-as-transition
  - 007-disable-resume-shopping
created: '2026-07-13T15:03:02Z'
started: '2026-07-13T18:20:00Z'
completed: '2026-07-13T20:52:57Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-13T18:25:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-13T18:35:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-13T18:35:00Z'
    artifact: none — no ADR-worthy decisions (executes ADR-007/008/009/010/013/015 as recorded); user-approved skip
  - name: implement
    completed: '2026-07-13T19:10:00Z'
    artifact: source code (ProposalDisabler, CartSwitcher.resumeOrdinaryCart, materializer 3-path rework, disable contract)
  - name: test
    completed: '2026-07-13T19:20:00Z'
    artifact: ddd-03-test-report.md
requires_bolts:
  - 018-proposal-domain
  - 008-checkout-materialization
enables_bolts:
  - 020-proposal-management-api
  - 021-proposal-frontend-hyva
requires_units:
  - 001-proposal-domain
blocks: true
complexity:
  avg_complexity: 4
  avg_uncertainty: 3
  max_dependencies: 4
  testing_scope: 4
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 006-re-enable-as-transition
        story_type: orders
        agent: magento-module-developer
        domain_context: null
      - id: 007-disable-resume-shopping
        story_type: orders
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 019-checkout-materialization

## Overview

Revision 2, service half: the materializer's re-enable stops being a status-silent convergence and
becomes the `accepted → enabled` transition (with auto-demotion of the customer's other enabled
proposal inside the same transaction), and the missing exit gets built — `disable()` parks the
proposal (`enabled → accepted`), keeps its locked cart, and restores the customer's most recent
ordinary kept cart or a fresh empty one (FR-17). Bolt 008's cart mechanics (switch-back,
vanished-cart re-materialization, byte-identical totals) are wrapped, not rewritten.

## Objective

Enable/disable/re-enable are three honest, transactional, audited operations: any enable leaves the
customer with exactly one `enabled` proposal whose cart is active; disable returns them to ordinary
shopping without losing either cart; `accept_terms` is demanded exactly once per proposal, at
`open → enabled`.

## Stories Included

- [ ] **006-re-enable-as-transition**: `accepted → enabled` through the StateMachine, auto-demotion,
  status-conditional terms gate, idempotent no-op on `enabled` - Priority: Must
- [ ] **007-disable-resume-shopping**: `ProposalManagementInterface::disable`, ordinary-kept-cart
  restore via linkage-negative lookup, fresh-cart fallback, rollback safety - Priority: Must

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model** (`ddd-01-domain-model.md`): operation sequences (enable with demotion,
  disable with restore), transaction boundaries, event choreography
- [ ] **2. Technical Design** (`ddd-02-technical-design.md`): materializer branch rework,
  `CartSwitcher::resumeOrdinaryCart` query plan (no N+1, linkage-negative check through the
  repository), guard-interplay proof, re-affirm the bounded ADR-007 dispatch-in-transaction deviation
  now covering demotion events
- [ ] **3. Implement**: code + tests in the same commits
- [ ] **4. Test Report** (`ddd-03-test-report.md`): round-trip (enable on non-empty cart → disable →
  original cart intact → re-enable → negotiated cart byte-identical), demotion invariant, failure
  rollback leaves the customer never cartless

## Success Criteria

- Integration round-trip green; at most one `enabled` proposal per customer at every step
- Disable on non-`enabled` proposal: 400-mapped domain exception `proposal_not_enabled`, audited, no state change
- `terms_accepted_at` never overwritten after first acceptance
- PHPUnit + PHPCS green before every commit
