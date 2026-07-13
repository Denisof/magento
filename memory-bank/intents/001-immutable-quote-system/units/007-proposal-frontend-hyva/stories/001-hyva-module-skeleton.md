---
id: 001-hyva-module-skeleton
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: should
created: 2026-07-11T20:40:00Z
assigned_bolt: 013-proposal-frontend-hyva
implemented: true
depends_on: []
---

# Story: 001-hyva-module-skeleton

## User Story

**As a** developer
**I want** a `Vendor_SalesProposalHyva` module skeleton with Hyvä Tailwind registration
**So that** the presentational layer is theme-isolated in its own module and its Tailwind classes compile into the theme CSS

## Acceptance Criteria

- [ ] **Given** the codebase, **When** `bin/magento setup:upgrade` runs, **Then** `Vendor_SalesProposalHyva` is registered and enabled, with `registration.php`, `etc/module.xml` (sequence on `Vendor_SalesProposalApi` and `Vendor_SalesProposal`), and `composer.json` in place
- [ ] **Given** the module is enabled, **When** `bin/magento module:status` is checked, **Then** `Vendor_SalesProposalHyva` loads after `Vendor_SalesProposalApi` and `Vendor_SalesProposal` per the declared sequence
- [ ] **Given** the Hyvä theme build, **When** `hyva_config_generate_before` is dispatched, **Then** the module's observer appends its path to the Tailwind config so `view/frontend/tailwind/tailwind-source.css` and the module's `.phtml` templates are scanned during Tailwind compilation
- [ ] **Given** a Tailwind class used only in this module's templates, **When** the theme CSS is rebuilt, **Then** the class is present in the generated stylesheet (Tailwind purge does not strip it)
- [ ] **Given** the `Vendor_SalesProposalHyva` module is disabled, **When** the domain and REST API are exercised, **Then** they remain fully functional (frontend module is optional)

## Technical Notes

- Hyvä compatibility-module convention: theme-specific code isolated here; the domain (`Vendor_SalesProposal`) and contracts (`Vendor_SalesProposalApi`) carry zero Hyvä dependency
- Tailwind registration is mandatory: an `etc/frontend/events.xml` observer on `hyva_config_generate_before` registers the module in Hyvä's Tailwind merge config; without it Tailwind classes used in this module's templates will not compile
- `view/frontend/tailwind/tailwind-source.css` holds module-level Tailwind source (may be minimal); observer PHP follows project standards (`declare(strict_types=1);`, constructor injection, PSR-12)
- `composer.json` declares dependencies on the Api and implementation modules; suggest (not require) `hyva-themes/magento2-theme-module` per Hyvä convention
- No business logic, no templates yet — skeleton and build wiring only

## Dependencies

### Requires
- None (first story of this unit; consumes units 002/003/004 at the module-sequence level only)

### Enables
- 002-my-proposals-account-section (layout, ViewModels, templates)
- 003-enable-controller (frontend routes live in this module)
- 004-locked-cart-ux (cart templates and sections.xml)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Hyvä theme not installed on the stack | Module installs and enables without fatal errors; observer is inert (event never fires); domain/API unaffected |
| Tailwind observer not registered (misconfiguration) | Detectable in review/build: module path absent from generated Tailwind config; acceptance criterion fails — must not ship |
| Module enabled before Api/domain modules | `sequence` in module.xml enforces load order; setup:upgrade resolves correctly |

## Out of Scope

- Any template, ViewModel, controller, or layout XML (stories 002–004)
- Luma fallback theme (documented extension path only)
- Admin UI, guest access
- Any business rule or lock decision (server-side, units 002/003/004)
