---
id: 005-banner-repository
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: module
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: [003-banner-db-schema-and-model]
---

# Story: 005-banner-repository

## User Story

**As a** Magento developer
**I want** a `BannerRepositoryInterface` with a concrete implementation including a storefront-specific method
**So that** the admin UI and Hyva frontend can access Banner data through a stable contract

## Acceptance Criteria

- [ ] **Given** a valid banner ID, **When** `BannerRepositoryInterface::getById($id)` is called, **Then** a `BannerInterface` is returned
- [ ] **Given** a non-existent banner ID, **When** `getById($id)` is called, **Then** `NoSuchEntityException` is thrown
- [ ] **Given** a `BannerInterface`, **When** `save($banner)` is called, **Then** the record is persisted
- [ ] **Given** an existing banner ID, **When** `deleteById($id)` is called, **Then** the record is removed
- [ ] **Given** a slider_id=1 with 3 enabled banners and 1 disabled, **When** `getActiveBySlider(1)` is called, **Then** exactly 3 `BannerInterface` objects are returned, ordered by `sort_order ASC`
- [ ] **Given** a slider with no enabled banners, **When** `getActiveBySlider($id)` is called, **Then** an empty array is returned (no exception)
- [ ] **Given** the DI config, **When** `BannerRepositoryInterface` is requested, **Then** `BannerRepository` is injected

## Technical Notes

- `Api/BannerRepositoryInterface.php` — `getById`, `save`, `delete`, `deleteById`, `getList`, `getActiveBySlider(int $sliderId): array`
- `Api/Data/BannerInterface.php` — constants + getters/setters for all banner fields
- `Model/BannerRepository.php` — implementation; `getActiveBySlider` uses collection with `addFieldToFilter('status', 1)`, `addFieldToFilter('slider_id', $sliderId)`, `setOrder('sort_order', 'ASC')`
- DI binding: `BannerRepositoryInterface` → `BannerRepository`, `BannerInterface` → `Banner`

## Dependencies

### Requires
- 003-banner-db-schema-and-model

### Enables
- 002-slider-admin-ui (banner grid data provider)
- 003-slider-frontend-hyva (getActiveBySlider for storefront rendering)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `getActiveBySlider` with invalid slider_id | Returns empty array |
| Banners with identical sort_order | Returned in DB insertion order (no crash) |
| Banner image field is empty | Validation should reject on save via LocalizedException |

## Out of Scope

- Image file deletion on banner delete (not in MVP)
- Pagination of `getActiveBySlider` (max 20 banners per slider, pagination not needed)
