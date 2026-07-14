---
id: 001-viewmodel-and-layout-xml
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
story_type: frontend-hyva
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 003-slider-frontend-hyva
implemented: false
depends_on: []
---

# Story: 001-viewmodel-and-layout-xml

## User Story

**As a** Magento developer
**I want** a ViewModel and Block class for the banner slider with layout XML placement
**So that** the slider block can be placed on the storefront and load banner data with FPC cache support

## Acceptance Criteria

- [ ] **Given** layout XML places the slider block on `cms_index_index` (homepage), **When** the page loads, **Then** the slider block renders (even if no banners yet — empty state)
- [ ] **Given** the block is rendered, **When** FPC caches it, **Then** the block's `getIdentities()` returns `['mycompany_bannerslider_{slider_id}']` enabling tag-scoped cache
- [ ] **Given** a `slider_id` argument passed to the block, **When** `ViewModel::getBanners($sliderId)` is called, **Then** active banners are returned via `BannerRepositoryInterface::getActiveBySlider`
- [ ] **Given** the system config has `autoplay_interval = 4`, **When** `ViewModel::getAutoPlayInterval()` is called, **Then** it returns `4000` (milliseconds)
- [ ] **Given** `slider_id` is not set or invalid, **When** block renders, **Then** it renders empty without errors

## Technical Notes

- `ViewModel.php`: `MyCompany\BannerSlider\ViewModel\SliderViewModel` implementing `\Magento\Framework\View\Element\Block\ArgumentInterface`
  - `getBanners(int $sliderId): array` — calls `BannerRepositoryInterface::getActiveBySlider`
  - `getAutoPlayInterval(): int` — reads config, returns milliseconds
  - `getImageUrl(string $imagePath): string` — returns full media URL via `\Magento\Framework\UrlInterface`
- `Block.php`: `MyCompany\BannerSlider\Block\Slider` extending `\Magento\Framework\View\Element\Template` + `\Magento\Framework\DataObject\IdentityInterface`
  - `getIdentities()`: returns `['mycompany_bannerslider_' . $this->getData('slider_id')]`
- Layout XML: `view/frontend/layout/cms_index_index.xml` — places block in `content` container (can be overridden per deployment)
- Template: `view/frontend/templates/slider/slider.phtml` (stub — implemented in story 003)

## Dependencies

### Requires
- None (can be built with stub template)

### Enables
- 002-widget-integration
- 003-alpine-slider-component

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `slider_id` not set on block | `getIdentities()` returns generic tag, `getBanners()` returns empty |
| BannerRepository throws exception | Caught in ViewModel, returns empty array + logs error |

## Out of Scope

- Alpine.js component (story 003)
- Widget configuration (story 002)
