---
unit: 001-slider-data-layer
intent: 001-banner-slider
unit_type: module
phase: inception
status: draft
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# Unit Brief: Slider Data Layer

## Purpose

Module foundation for `MyCompany_BannerSlider`. Provides the DB schema, Slider and Banner flat-table models, ResourceModels, collection classes, repository implementations, service contract interfaces, and FPC cache tag integration. All other units depend on this layer.

## Scope

### In Scope
- Module registration (`etc/module.xml`, `registration.php`, `composer.json`)
- Slider entity: flat table `mycompany_bannerslider_slider` (id, name, status, created_at, updated_at)
- Banner entity: flat table `mycompany_bannerslider_banner` (id, slider_id, title, subtitle, image, link_url, link_target, alt_text, sort_order, status, created_at, updated_at)
- Setup schema patches for both tables
- Model/ResourceModel/Collection classes for both entities
- Repository interfaces (`SliderRepositoryInterface`, `BannerRepositoryInterface`) in `Api/`
- Data interfaces (`SliderInterface`, `BannerInterface`) in `Api/Data/`
- Repository implementations with status/sort_order filtering for storefront
- FPC cache tag emission (`Identities` interface on Block) and cache invalidation observers on save/delete events

### Out of Scope
- Admin UI (handled by `002-slider-admin-ui`)
- Storefront rendering (handled by `003-slider-frontend-hyva`)
- Image file handling (handled by `002-slider-admin-ui`)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-1 (data) | Slider entity CRUD — data model, repository, schema | Must |
| FR-2 (data) | Banner entity CRUD — data model, repository, schema with slider_id FK | Must |
| FR-9 | FPC cache tag per Slider ID; invalidation on save/delete | Must |
| FR-10 | Status filtering (enabled only) and sort_order ASC for storefront queries | Must |

---

## Domain Concepts

### Key Entities

| Entity | Description | Attributes |
|--------|-------------|------------|
| Slider | A named group of banners, targets a page section | id, name, status, created_at, updated_at |
| Banner | A single slide within a Slider | id, slider_id, title, subtitle, image, link_url, link_target, alt_text, sort_order, status, created_at, updated_at |

### Key Operations

| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| `SliderRepository::getById` | Load a slider by ID | slider_id (int) | SliderInterface |
| `SliderRepository::getList` | List sliders with criteria | SearchCriteriaInterface | SliderSearchResultsInterface |
| `BannerRepository::getActiveBySlider` | Load enabled banners for a slider, ordered by sort_order ASC | slider_id (int) | BannerInterface[] |
| Cache invalidation | Emit tag `mycompany_bannerslider_{id}`; invalidate on save/delete | Slider/Banner model | Cache flush for affected tag |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 6 |
| Must Have | 6 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Priority | Status |
|----------|-------|----------|--------|
| 001-module-registration | Module registration & DI config | Must | Planned |
| 002-slider-db-schema-and-model | Slider DB schema, model, resource model | Must | Planned |
| 003-banner-db-schema-and-model | Banner DB schema, model, resource model | Must | Planned |
| 004-slider-repository | Slider service contract & repository | Must | Planned |
| 005-banner-repository | Banner service contract & repository | Must | Planned |
| 006-fpc-cache-invalidation | FPC cache tag emission & invalidation | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| None | First unit — no dependencies |

### Depended By
| Unit | Reason |
|------|--------|
| 002-slider-admin-ui | Uses repositories and models for admin grids/forms |
| 003-slider-frontend-hyva | Uses BannerRepository to load active banners for storefront |

### External Dependencies
| System | Purpose | Risk |
|--------|---------|------|
| MySQL 8.0 | Persistent storage | Low — standard Magento setup |
| Magento FPC (Redis db 2) | Cache tag invalidation | Medium — must be enabled in Warden |

---

## Technical Context

### Suggested Technology
- Flat tables (not EAV) — banners/sliders are simple entities, EAV overhead not justified
- `\Magento\Framework\Model\AbstractModel` + `\Magento\Framework\Model\ResourceModel\Db\AbstractDb`
- Repository pattern with `\Magento\Framework\Api\SearchCriteria`
- Cache tags via `\Magento\Framework\DataObject\IdentityInterface` on Block (used by `003`)
- Observer on `mycompany_bannerslider_slider_save_after`, `mycompany_bannerslider_banner_save_after`, and equivalent delete events → invalidate cache tags

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| 002-slider-admin-ui | Internal API | PHP repository interfaces |
| 003-slider-frontend-hyva | Internal API | PHP repository interfaces |
| Magento FPC | Cache | `\Magento\Framework\App\Cache\TypeListInterface` |

### Data Storage
| Data | Type | Volume | Retention |
|------|------|--------|-----------|
| Sliders | MySQL flat table | < 100 rows | Permanent |
| Banners | MySQL flat table | < 500 rows | Permanent |
| Images | File system | Varies | Permanent (managed by admin) |

---

## Constraints

- Flat tables only — no EAV
- Module namespace: `MyCompany_BannerSlider`
- All cache invalidation must be tag-scoped (no full cache flush)
- `declare(strict_types=1)` in all PHP files
- PHPStan level 6 compliant

---

## Success Criteria

### Functional
- [ ] `bin/magento setup:upgrade` runs without error, tables created
- [ ] Slider and Banner CRUD works via repository in integration tests
- [ ] `BannerRepository::getActiveBySlider(1)` returns only enabled banners in sort_order ASC
- [ ] Saving/deleting a Banner invalidates the parent Slider's FPC cache tag

### Non-Functional
- [ ] PHPStan level 6 passes on all module files
- [ ] PHPCS Magento2 standard passes
- [ ] PHPMD passes on all module files

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 001-slider-data-layer | ddd-construction-bolt | 001–006 | Complete data layer in one bolt |
