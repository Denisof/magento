---
id: 023-proposal-frontend-hyva
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
type: simple-construction-bolt
status: complete
stories:
  - 009-rename-to-salesproposal-ui
created: '2026-07-13T23:10:00Z'
started: '2026-07-13T23:10:00Z'
completed: '2026-07-13T23:30:00Z'
current_stage: null
stages_completed:
  - name: plan
    completed: '2026-07-13T23:12:00Z'
    artifact: none — blast-radius survey (76 references, config.php, setup_module, hyva-themes.json) narrated in the story
  - name: implement
    completed: '2026-07-13T23:25:00Z'
    artifact: git mv + name sweep; FeeTotal block, 10 document layouts and totals_sort default relocated into the Ui module
  - name: test
    completed: '2026-07-13T23:30:00Z'
    artifact: existing suites as the refactor proof — 58/58 Ui unit, 501/501 domain unit, 11/11 Ui controller integration (fresh sandbox), PHPCS clean, hyva-themes.json discovers the new path, Tailwind rebuilt
requires_bolts:
  - 022-proposal-frontend-hyva
enables_bolts: []
requires_units: []
blocks: false
complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 1
  testing_scope: 2
stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 009-rename-to-salesproposal-ui
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 023-proposal-frontend-hyva

## Overview

User-requested refactor: `Vendor_SalesProposalHyva` renamed to `Vendor_SalesProposalUi` per the
Magento `*Ui` convention, and the UI-flavored code that had leaked into the domain module — the
`FeeTotal` display block, its 10 order/invoice/creditmemo layouts (frontend + adminhtml, from
bolt 022's defect 3), and the `sales/totals_sort` display default — moved into the Ui module
where it belongs. The domain module keeps no view/ directory and no display config; collection
order (sales.xml) stays with the collector.

## Objective

One module owns presentation, named by convention; zero live references to the old name (code,
config.php, setup_module registry, hyva-themes.json, deliverable docs); everything renders and
tests exactly as before.

## Notes

- `git mv` used throughout for history continuity; `setup_module` row UPDATEd in place
  (pre-production — avoids an orphan row plus a fresh-install duplicate).
- Memory-bank history is intentionally NOT rewritten: the unit keeps its historical id
  `007-proposal-frontend-hyva`, and pre-rename records keep the old module name as a fact of
  when they were written. This bolt is the rename record.
- Unlike bolts 020–022, no test stage was skipped here: a pure rename/move needs no NEW tests,
  and the existing suites ARE the refactor proof — all green.
