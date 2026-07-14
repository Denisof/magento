---
id: 004-slider-repository
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: module
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: [002-slider-db-schema-and-model]
---

# Story: 004-slider-repository

## User Story

**As a** Magento developer
**I want** a `SliderRepositoryInterface` with a concrete implementation
**So that** other units and future code interact with Slider data through a stable service contract, not directly through models

## Acceptance Criteria

- [ ] **Given** a valid slider ID, **When** `SliderRepositoryInterface::getById($id)` is called, **Then** a `SliderInterface` object is returned
- [ ] **Given** a non-existent slider ID, **When** `getById($id)` is called, **Then** `\Magento\Framework\Exception\NoSuchEntityException` is thrown
- [ ] **Given** a `SliderInterface` object, **When** `save($slider)` is called, **Then** the record is persisted and the saved object returned
- [ ] **Given** an existing slider ID, **When** `deleteById($id)` is called, **Then** the record is removed from DB
- [ ] **Given** a `SearchCriteriaInterface`, **When** `getList($criteria)` is called, **Then** a `SliderSearchResultsInterface` is returned with correct items and total count
- [ ] **Given** the DI config, **When** `SliderRepositoryInterface` is requested, **Then** `SliderRepository` implementation is injected

## Technical Notes

- `Api/SliderRepositoryInterface.php` — declare `getById`, `save`, `delete`, `deleteById`, `getList`
- `Api/Data/SliderInterface.php` — constants + getters/setters for all fields
- `Model/SliderRepository.php` — implementation
- `Model/Slider/DataProvider.php` — stub for admin UI data provider (may be extended in admin-ui unit)
- DI binding in `etc/di.xml`: `SliderRepositoryInterface` → `SliderRepository`, `SliderInterface` → `Slider`
- Use `\Magento\Framework\Api\SearchCriteriaBuilder` pattern for `getList`

## Dependencies

### Requires
- 002-slider-db-schema-and-model

### Enables
- 002-slider-admin-ui (admin grid data provider)
- 003-slider-frontend-hyva (slider lookup)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `getById(0)` | Throws `NoSuchEntityException` |
| `save` with missing required field | Throws `\Magento\Framework\Exception\LocalizedException` |
| `getList` with no results | Returns empty results object (total_count=0) |

## Out of Scope

- Banner-specific filtering (separate repository story)
- Admin grid data provider implementation details
