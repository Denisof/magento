---
id: 006-fpc-cache-invalidation
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: module
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: [004-slider-repository, 005-banner-repository]
---

# Story: 006-fpc-cache-invalidation

## User Story

**As a** store admin
**I want** the storefront banner slider cache to be automatically invalidated when I save or delete a slider or banner
**So that** the storefront reflects my changes after the next page load without manual cache flushing

## Acceptance Criteria

- [ ] **Given** a slider block rendered and cached in FPC, **When** any banner belonging to that slider is saved in admin, **Then** the FPC cache for that slider's tag (`mycompany_bannerslider_{slider_id}`) is invalidated
- [ ] **Given** a slider block is cached, **When** the slider itself is saved in admin, **Then** the FPC cache for that slider's tag is invalidated
- [ ] **Given** a banner is deleted, **When** deletion completes, **Then** the parent slider's cache tag is invalidated
- [ ] **Given** a slider is deleted, **When** deletion completes, **Then** the slider's cache tag is invalidated
- [ ] **Given** slider A's cache is invalidated, **When** slider B exists on another page, **Then** slider B's cache is NOT affected (tag-scoped, not full flush)
- [ ] **Given** cache invalidation runs, **When** complete, **Then** `\Magento\PageCache\Model\Cache\Type::TYPE_IDENTIFIER` is marked as invalidated (not cleaned), triggering Varnish BAN or FPC rebuild on next request

## Technical Notes

- Cache tag format: `mycompany_bannerslider_{slider_id}` (emitted by Block's `getIdentities()` in unit 003)
- Invalidation mechanism: Observer on `mycompany_bannerslider_slider_save_after`, `mycompany_bannerslider_slider_delete_after`, `mycompany_bannerslider_banner_save_after`, `mycompany_bannerslider_banner_delete_after`
- Observer injects `\Magento\Framework\App\Cache\TypeListInterface` and calls `invalidate(['full_page'])`
- Tag cleaning: inject `\Magento\Framework\App\CacheInterface` and call `clean([\Zend_Cache::CLEANING_MODE_MATCHING_TAG], [$tag])` for targeted clean — OR use `\Magento\PageCache\Model\Cache\Type` for Varnish-aware invalidation
- Events dispatched from Model's `_afterSave` / `_afterDelete` or via Observers on Magento model events
- Register events in `etc/frontend/events.xml` and `etc/adminhtml/events.xml`

## Dependencies

### Requires
- 004-slider-repository
- 005-banner-repository

### Enables
- 003-slider-frontend-hyva (cache tags emitted there; invalidation triggered here)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| FPC disabled | Observer runs but no-op (TypeListInterface handles gracefully) |
| Banner save fails (exception) | Observer not triggered (after save only fires on success) |
| Mass delete of banners | Each banner delete triggers observer individually |

## Out of Scope

- Varnish ESI integration
- Cache warming after invalidation
