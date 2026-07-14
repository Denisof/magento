---
id: 001-slider-data-layer
unit: 001-slider-data-layer
intent: 001-banner-slider
type: ddd-construction-bolt
status: complete
stories:
  - 001-module-registration
  - 002-slider-db-schema-and-model
  - 003-banner-db-schema-and-model
  - 004-slider-repository
  - 005-banner-repository
  - 006-fpc-cache-invalidation
created: 2026-03-06T00:00:00Z
started: 2026-03-06T00:00:00Z
completed: 2026-03-06T00:00:00Z
current_stage: complete
stages_completed:
  - name: domain-model
    completed: 2026-03-06T00:00:00Z
    artifact: ddd-01-domain-model.md
  - name: technical-design
    completed: 2026-03-06T00:00:00Z
    artifact: ddd-02-technical-design.md
  - name: adr-analysis
    completed: 2026-03-06T00:00:00Z
    artifact: adr-001-tag-scoped-fpc-invalidation.md
  - name: implement
    completed: 2026-03-06T00:00:00Z
    artifact: app/code/MyCompany/BannerSlider/
  - name: test
    completed: 2026-03-06T00:00:00Z
    artifact: ddd-03-test-report.md

requires_bolts: []
enables_bolts: [002-slider-admin-ui, 003-slider-frontend-hyva]
requires_units: []
blocks: false

complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 2
  testing_scope: 2

stories_execution:
  - group: 1
    parallel: false
    stories:
      - id: 001-module-registration
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 2
    parallel: true
    stories:
      - id: 002-slider-db-schema-and-model
        story_type: model
        agent: magento-model-developer
        domain_context: null
      - id: 003-banner-db-schema-and-model
        story_type: model
        agent: magento-model-developer
        domain_context: null
  - group: 3
    parallel: true
    stories:
      - id: 004-slider-repository
        story_type: module
        agent: magento-module-developer
        domain_context: null
      - id: 005-banner-repository
        story_type: module
        agent: magento-module-developer
        domain_context: null
  - group: 4
    parallel: false
    stories:
      - id: 006-fpc-cache-invalidation
        story_type: module
        agent: magento-module-developer
        domain_context: null
---

# Bolt: 001-slider-data-layer

## Overview

Foundation bolt for the `MyCompany_BannerSlider` module. Establishes the complete data layer: module registration, DB schema for Slider and Banner entities, ORM models, service contract repositories, and FPC cache tag integration.

## Objective

Deliver a fully functional Magento 2 data layer for Banner Slider that all other units depend on. After this bolt, the module is installed, tables exist, and data can be read/written through repository interfaces.

## Stories Included

- **001-module-registration**: Module registration & DI config (Must)
- **002-slider-db-schema-and-model**: Slider DB schema, flat model, resource model, collection (Must)
- **003-banner-db-schema-and-model**: Banner DB schema with FK, flat model, resource model, collection (Must)
- **004-slider-repository**: SliderRepositoryInterface + implementation (Must)
- **005-banner-repository**: BannerRepositoryInterface + getActiveBySlider (Must)
- **006-fpc-cache-invalidation**: FPC cache tag emission via observers on save/delete events (Must)

## Bolt Type

**Type**: DDD Construction Bolt (has `model` and `module` story types)
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/ddd-construction-bolt.md`

## Stages

- [ ] **1. Domain Model**: Define entities, aggregates, relationships → `ddd-01-domain-model.md`
- [ ] **2. Technical Design**: Architecture, file structure, interfaces → `ddd-02-technical-design.md`
- [ ] **3. Implement**: Generate all PHP files for stories 001–006
- [ ] **4. Test**: PHPUnit unit tests for repositories and models → `ddd-03-test-report.md`

## Dependencies

### Requires
- None (first bolt — no dependencies)

### Enables
- 002-slider-admin-ui (admin UI needs repositories and models)
- 003-slider-frontend-hyva (frontend needs BannerRepository)

## Success Criteria

- [ ] `bin/magento setup:upgrade` succeeds; tables `mycompany_bannerslider_slider` and `mycompany_bannerslider_banner` created
- [ ] `BannerRepositoryInterface::getActiveBySlider(id)` returns enabled banners in sort_order ASC
- [ ] Saving a banner triggers FPC tag invalidation for its parent slider
- [ ] PHPUnit tests pass for all repository methods
- [ ] PHPCS + PHPStan + PHPMD pass

## Notes

- Use flat tables (not EAV) for both entities
- Repository interfaces go in `Api/`, data interfaces in `Api/Data/`
- Schema patches must be idempotent
