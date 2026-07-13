---
id: 020-proposal-management-api
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 007-disable-endpoint-and-terms-gating
created: '2026-07-13T15:03:02Z'
started: '2026-07-13T21:00:00Z'
completed: '2026-07-13T20:59:52Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T21:05:00Z'
    artifact: none — one-story bolt executed straight from ddd-02 of bolt 019 + the story; no separate plan file
  - name: implement
    completed: '2026-07-13T21:25:00Z'
    artifact: webapi.xml disable route, extractor+di.xml proposal-disable bucket, API_DOCUMENTATION.md, postman collection
test_debt: TEST STAGE SKIPPED BY USER 2026-07-13 ("go on with bolts without tests") — see test-report.md for the exact API tests owed
requires_bolts:
  - 019-checkout-materialization
  - 009-proposal-management-api
enables_bolts:
  - 021-proposal-frontend-hyva
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 2
  max_dependencies: 2
  testing_scope: 3
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 007-disable-endpoint-and-terms-gating
        story_type: api
        agent: magento-api-developer
        domain_context: null
---

# Bolt: 020-proposal-management-api

## Overview

Revision 2, REST surface: the customer plane gains `POST /V1/sales-proposals/mine/:id/disable`
(≤3-line delegation to the unit-003 disable service) and the enable route's documented contract
changes to the status-conditional terms gate. Includes the one-line `proposal-disable` typeId
addition to the completed unit-006 Backpressure extractor (cross-unit ≤3-line change).

## Objective

Both routes behave per FR-12/FR-17: disable happy path 200 with the updated representation; 400
`proposal_not_enabled` / `terms_not_accepted` matrices; 401/403 per auth plane with no data leak;
429 with Retry-After; API_DOCUMENTATION.md speaks the renamed status vocabulary.

## Stories Included

- [ ] **007-disable-endpoint-and-terms-gating**: webapi.xml + acl.xml route, delegation, error codes,
  rate-limit typeId, API tests - Priority: Must

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan** (`implementation-plan.md`)
- [ ] **2. Implement**: route, ErrorCode, extractor typeId, docs — with API tests in the same commits
- [ ] **3. Test** (`test-report.md`): per-endpoint matrix incl. cross-customer denial and 429

## Success Criteria

- API tests green: happy path, 401, 403 cross-customer, 400 matrix, 429 Retry-After for the disable route
- Enable route accepts an `accepted` proposal without `accept_terms`; still 400 on `open` without it
- PHPUnit + PHPCS green before every commit
