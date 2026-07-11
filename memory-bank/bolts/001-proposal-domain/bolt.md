---
id: 001-proposal-domain
unit: 001-proposal-domain
intent: 001-immutable-quote-system
type: ddd-construction-bolt
status: complete
stories:
  - 001-module-skeletons
  - 002-di-preferences-and-acl-root
created: '2026-07-11T20:45:00Z'
started: '2026-07-11T21:05:00Z'
completed: '2026-07-11T21:36:21Z'
current_stage: null
stages_completed:
  - name: domain-model
    completed: '2026-07-11T21:20:00Z'
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: '2026-07-11T21:30:00Z'
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: '2026-07-11T21:35:00Z'
    artifact: adr-001-preferences-ship-with-implementations.md, adr-002-custom-fees-json-column.md, adr-003-materializer-contract-in-api-module.md
  - name: implement
    completed: '2026-07-11T21:55:00Z'
    artifact: app/code/Vendor/SalesProposalApi, app/code/Vendor/SalesProposal
  - name: test
    completed: '2026-07-11T22:15:00Z'
    artifact: ddd-03-test-report.md
requires_bolts: []
enables_bolts:
  - 002-proposal-domain
requires_units: []
blocks: false
complexity:
  avg_complexity: 1
  avg_uncertainty: 1
  max_dependencies: 1
  testing_scope: 1
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 001-module-skeletons
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 2
    parallel: false
    stories:
      - id: 002-di-preferences-and-acl-root
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 001-proposal-domain

## Overview

Foundation bolt: bring `Vendor_SalesProposalApi` and `Vendor_SalesProposal` into
existence with correct load order, DI preferences, and the ACL umbrella root.

## Objective

Both backend modules register and enable cleanly (`setup:upgrade` green), interface
preferences resolve (including the `MaterializerInterface` contract stub in the Api
module), and the ACL root resource exists for unit 002 to attach children.

## Stories Included

- **001-module-skeletons**: Backend module skeletons + sequence (Must)
- **002-di-preferences-and-acl-root**: DI preferences + ACL umbrella root (Must)

## Bolt Type

**Type**: DDD Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Pending → ddd-01-domain-model.md
- [ ] **2. Technical Design**: Pending → ddd-02-technical-design.md
- [ ] **3. ADR Analysis** (optional): Pending
- [ ] **4. Implement**: Pending → app/code/Vendor/SalesProposalApi, app/code/Vendor/SalesProposal
- [ ] **5. Test**: Pending → ddd-03-test-report.md

## Dependencies

### Requires
- None (first bolt)

### Enables
- 002-proposal-domain (schema + persistence needs the skeletons)

## Success Criteria

- [ ] `bin/magento module:status` shows both modules enabled, Api sequenced first
- [ ] di.xml preferences compile (`setup:di:compile` green)
- [ ] Branch `feature/immutable-quote-system` created; initial commits follow
  Conventional Commits

## Notes

First bolt on the feature branch. Also establishes .gitignore posture (no generated/,
vendor/, var/, IDE files).
