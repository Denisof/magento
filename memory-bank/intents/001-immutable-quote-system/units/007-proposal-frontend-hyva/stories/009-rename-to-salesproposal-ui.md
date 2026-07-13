---
id: 009-rename-to-salesproposal-ui
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: must
created: '2026-07-13T23:10:00Z'
assigned_bolt: 023-proposal-frontend-hyva
implemented: true
depends_on:
  - 008-live-verification-fixes
---

# Story: 009-rename-to-salesproposal-ui

> **User request (2026-07-13):** rename `Vendor_SalesProposalHyva` to `Vendor_SalesProposalUi`
> following the Magento `*Ui` module convention, AND move UI-related implementation there —
> the fee display block + document layouts + totals_sort default currently live in the domain
> module (`Vendor_SalesProposal`), violating the "presentation in the UI module" split.

## Acceptance Criteria

- [x] Module directory, `registration.php`, `module.xml`, `composer.json`, every PHP namespace,
      every `Vendor_SalesProposalHyva::` template/JS path, and the Tailwind source registration
      read `Vendor_SalesProposalUi` — zero live references to the old name outside history
- [x] `app/etc/config.php` and the `setup_module` registry row carry the new name (no orphan row,
      no duplicate registration)
- [x] MOVED into the Ui module: `Block\Sales\Order\FeeTotal` (+ namespace), the 10 order/invoice/
      creditmemo totals layouts (frontend + adminhtml), and the `sales/totals_sort` default —
      the domain module keeps no view/ dir and no display config
- [x] Hyvä build still discovers the module (`hyva:config:generate` + Tailwind rebuild green);
      storefront and admin pages render as before
- [x] Regression gates green: both unit suites, PHPCS, Hyvä controller integration tests
- [x] Deliverable docs (README/ARCHITECTURE) updated to the new module name

## Technical Notes

- `git mv` for history continuity; mechanical name sweep inside the moved module
- `setup_module` row UPDATEd in place (pre-production; avoids an orphan + fresh-install pair)
- Memory-bank history (stories/bolts/logs written before the rename) is NOT rewritten — the
  unit keeps its historical id `007-proposal-frontend-hyva`; this story is the rename record
