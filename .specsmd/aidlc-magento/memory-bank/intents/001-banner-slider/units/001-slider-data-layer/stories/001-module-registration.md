---
id: 001-module-registration
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: module
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: []
---

# Story: 001-module-registration

## User Story

**As a** Magento developer
**I want** the `MyCompany_BannerSlider` module to be registered and bootstrapped correctly
**So that** Magento recognizes the module, loads its DI configuration, and it appears in `bin/magento module:status`

## Acceptance Criteria

- [ ] **Given** the module files exist, **When** `bin/magento setup:upgrade` is run, **Then** `MyCompany_BannerSlider` appears in the enabled modules list
- [ ] **Given** the module is enabled, **When** `bin/magento module:status` is run, **Then** `MyCompany_BannerSlider` is listed under enabled modules
- [ ] **Given** the `etc/di.xml` is present, **When** Magento compiles DI, **Then** no compilation errors occur
- [ ] **Given** `composer.json` is present, **When** Composer resolves dependencies, **Then** autoloading works for `MyCompany\BannerSlider` namespace

## Technical Notes

- Files to create:
  - `app/code/MyCompany/BannerSlider/registration.php` — `ComponentRegistrar::register`
  - `app/code/MyCompany/BannerSlider/etc/module.xml` — module declaration, sequence after `Magento_Backend`, `Magento_Cms`
  - `app/code/MyCompany/BannerSlider/composer.json` — autoload PSR-4 for `MyCompany\BannerSlider`
  - `app/code/MyCompany/BannerSlider/etc/di.xml` — empty root (preferences added by later stories)
- Module sequence: after `Magento_Backend`, `Magento_Cms`, `Magento_Widget`, `Magento_Store`
- `declare(strict_types=1)` in all PHP files

## Dependencies

### Requires
- None (foundational story)

### Enables
- 002-slider-db-schema-and-model
- 003-banner-db-schema-and-model

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Module already installed, re-running setup:upgrade | Idempotent — no duplicate errors |
| Missing registration.php | Module not loaded — error logged |

## Out of Scope

- Database tables (separate stories)
- Any business logic
