---
id: 018-proposal-domain
unit: 001-proposal-domain
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 011-lifecycle-split-state-machine
created: '2026-07-13T15:03:02Z'
started: '2026-07-13T15:59:07Z'
completed: '2026-07-13T18:00:07Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-13T16:05:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-13T16:12:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-13T16:15:00Z'
    artifact: ADR-015 amended in place (bolts/010-cart-lock-guard/adr-015-…md) + decision index
  - name: implement
    completed: '2026-07-13T17:30:00Z'
    artifact: source code (see ddd-02 change inventory; grep proof in ddd-03)
  - name: test
    completed: '2026-07-13T17:58:59Z'
    artifact: ddd-03-test-report.md
requires_bolts:
  - 003-proposal-domain
enables_bolts:
  - 019-checkout-materialization
  - 020-proposal-management-api
  - 021-proposal-frontend-hyva
requires_units: []
blocks: true
complexity:
  avg_complexity: 4
  avg_uncertainty: 3
  max_dependencies: 3
  testing_scope: 4
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 011-lifecycle-split-state-machine
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 018-proposal-domain

## Overview

Revision 2 of the intent (CP1/CP2 2026-07-13): the single `activated` status conflated "terms
accepted, offer binding" with "this proposal's cart is my current active cart", which produced the
user-reported defects — several proposals reading "Activated" at once, no exit from a locked cart, and
a terms re-prompt on what is really a cart switch. This bolt executes the domain half of the split in
the one class that writes status.

## Objective

The `StateMachine` matrix reads `draft → open → enabled`, `enabled ⇄ accepted`, `enabled → ordered`
(+ revoked from draft/open, expired from open); `salesproposal_enabled` (with source status) and
`salesproposal_disabled` (with auto-demotion marker) are the events; no `activated` vocabulary
survives anywhere — including the schema (`enabled_at`) and pre-existing rows (data patch mapping
active-cart-linked rows to `enabled`, the rest to `accepted`, audited).

## Stories Included

- [ ] **011-lifecycle-split-state-machine**: matrix rewrite, constants/payload/event/audit rename,
  new disabled payload, declarative `activated_at → enabled_at` schema rename (absorbed from story
  012) - Priority: Must

> **Scope change (user, 2026-07-13, Stage 2 checkpoint)**: story 012's data patch (remap of existing
> `activated` rows + per-row audit) is **deferred** — no data migration wanted right now. The
> db_schema column rename moves into story 011 (the renamed code requires it). Pre-existing
> `activated` rows, if any, are handled by a documented manual UPDATE / dev-data reset, and the
> state machine will report them as corrupt until then (by design).

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model** (`ddd-01-domain-model.md`): the split lifecycle, single-enabled-per-customer
  invariant, event vocabulary, migration mapping rules
- [ ] **2. Technical Design** (`ddd-02-technical-design.md`): rename inventory (constants, interfaces,
  payloads, events.xml, audit strings), patch SQL strategy, downstream-seam impact check (guard and
  pricing key off linkage, not status — must stay true)
- [ ] **3. Implement**: code + unit/integration tests in the same commits
- [ ] **4. Test Report** (`ddd-03-test-report.md`): full-matrix sweep evidence, migration integration
  test, grep proof that no live `activated` vocabulary remains

## Success Criteria

- Full transition-matrix unit sweep green (legal + illegal, including `accepted → ordered` illegal)
- Integration: enabling B demotes A with its own event + audit line; at most one `enabled` per customer
- Migration test: old-vocabulary fixture rows remap correctly; patch idempotent; audit lines written
- PHPUnit + PHPCS (PSR-12) green before every commit
