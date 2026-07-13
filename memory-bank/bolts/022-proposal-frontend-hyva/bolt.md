---
id: 022-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 008-live-verification-fixes
created: '2026-07-13T22:55:00Z'
started: '2026-07-13T21:40:00Z'
completed: '2026-07-13T22:50:00Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T21:45:00Z'
    artifact: none — live diagnosis with the user per defect (sections mechanism trace, Hyvä totals switchboard trace, Weee/FPT pattern read); narrated in the story
  - name: implement
    completed: '2026-07-13T22:50:00Z'
    artifact: commits 6e4745a, c933f22, f4f0828
test_debt: 'TEST STAGE SKIPPED (standing user decision 2026-07-13) — FeeTotal unit test, email/guest-print totals wiring, and re-verification of defect 3 owed; see story 008 + bolt 020/021 test-reports'
requires_bolts:
  - 021-proposal-frontend-hyva
enables_bolts: []
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 2
  max_dependencies: 2
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 008-live-verification-fixes
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 022-proposal-frontend-hyva

## Overview

**Recorded retroactively — process correction.** Three defects the user found live-testing
against bolt 021's skipped-verification debt were fixed ad hoc (commits `6e4745a`, `c933f22`,
`f4f0828`) without a story or bolt owning them; this record backfills the accounting the same
way bolt 017 formalized its own live session. Working mode was the user's standing "go on
without tests" directive: implement + live-verify with the user, log all remaining test debt.

## Objective

After an order lands, no page shows stale lock UI; and the negotiated fee appears as its own
totals row everywhere money is displayed — cart, order, invoice, credit memo, storefront and
admin — so no document ever carries a grand total its visible rows cannot explain.

## Stories Included

- [x] **008-live-verification-fixes**: sections invalidation on order placement; the cart fee
  row (Hyvä segment template + totals_sort); the document fee row (Weee-pattern FeeTotal block
  + 10 layouts) - Priority: Must

## Bolt Type

**Type**: Simple Construction Bolt
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [x] **1. Plan**: live per-defect diagnosis with the user (no separate artifact)
- [x] **2. Implement**: three commits, each defect fixed and committed individually
- [ ] **3. Test**: SKIPPED (standing user decision) — debt in story 008 / test-reports

## Success Criteria

- Lock badge clears on order placement without manual reload (user-verified live)
- Cart fee row renders for negotiated carts only (user-verified live)
- Order/invoice/creditmemo fee rows sum with the other rows to the grand total (awaiting the
  user's re-test)
- Regression gates green at each commit: 501/501 unit, PHPCS clean, CSS rebuilt
