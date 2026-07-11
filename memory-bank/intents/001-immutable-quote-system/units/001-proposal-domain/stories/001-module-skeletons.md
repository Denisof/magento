---
id: 001-module-skeletons
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 001-proposal-domain
implemented: true
depends_on: []
---

# Story: 001-module-skeletons

## User Story

**As a** developer
**I want** registered, load-ordered skeletons for the `Vendor_SalesProposalApi` and `Vendor_SalesProposal` backend modules
**So that** every subsequent story (contracts, schema, services) has a valid module foundation to build on

## Acceptance Criteria

- [ ] **Given** a clean Magento 2.4.7 install, **When** `bin/magento module:enable Vendor_SalesProposalApi Vendor_SalesProposal && bin/magento setup:upgrade` runs, **Then** both modules appear as enabled in `bin/magento module:status` with no errors
- [ ] **Given** the two `etc/module.xml` files, **When** module load order is resolved, **Then** `Vendor_SalesProposal` declares `<sequence>` on `Vendor_SalesProposalApi` so the Api (contracts) module always loads first
- [ ] **Given** each module directory, **When** inspected, **Then** it contains `registration.php` (using `ComponentRegistrar::MODULE`), `etc/module.xml`, and a `composer.json` with correct `psr-4` autoload mapping, `magento2-module` type, and `registration.php` in `autoload.files`
- [ ] **Given** the repository root, **When** `git status` is run after `setup:upgrade` and DI compilation, **Then** no generated code, `vendor/`, `var/`, IDE files, or `.DS_Store` are tracked (covered by `.gitignore`)
- [ ] **Given** any PHP file in either module, **When** linted, **Then** it starts with `declare(strict_types=1);` and passes `vendor/bin/phpcs --standard=PSR12`

## Technical Notes

- Two-module split per intent constraints: `Vendor_SalesProposalApi` holds contracts (`Api/`, `Api/Data/`), and — per FR-12 / MSI precedent — will later host `webapi.xml` and `acl.xml`; `Vendor_SalesProposal` holds the domain implementation
- `module.xml`: no `setup_version` attribute (declarative schema era, Magento 2.4.x); sequence only in the implementation module (`Vendor_SalesProposal` sequences `Vendor_SalesProposalApi` and `Magento_Quote`/`Magento_Sales` are NOT required yet — add only when a real dependency exists)
- `composer.json` for each module: `require` on `php: ~8.1.0||~8.2.0||~8.3.0` and `magento/framework`; the implementation module additionally requires the Api module package
- `.gitignore` posture established in this story: `vendor/`, `var/`, `generated/`, `pub/static/`, `.idea/`, `.DS_Store` — kept from the first commit per project git standards
- All work lands on branch `feature/immutable-quote-system`

## Dependencies

### Requires
- None (first story)

### Enables
- 002-di-preferences-and-acl-root (DI wiring needs both module skeletons)
- 003-proposal-db-schema (schema file lives in `Vendor_SalesProposal/etc`)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Api module enabled without the implementation module | Api module still installs cleanly (contracts-only module has no runtime dependency on the domain module) |
| Modules enabled in the "wrong" CLI order | `<sequence>` in module.xml guarantees Api config loads first regardless of enable order |
| `setup:di:compile` on skeletons only | Compiles green — no dangling class references in skeleton config |

## Out of Scope

- Any interface/class content beyond empty skeletons (contracts are wired in 002)
- `webapi.xml`, ACL children, system.xml (unit 002)
- Hyvä frontend module `Vendor_SalesProposalHyva` (unit 007)
