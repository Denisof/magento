---
stage: plan
bolt: 003-slider-frontend-hyva
created: 2026-03-06T00:00:00Z
---

## Implementation Plan: Slider Frontend (Hyva)

### Objective

Deliver the complete Hyva storefront slider: ViewModel + Block with FPC tags, layout XML, widget integration, Alpine.js slider component with auto-play/navigation/transitions, text overlay, and responsive Tailwind CSS styling. Multiple independent instances per page.

### Deliverables

**Story 001 — ViewModel & Layout XML** (Group 1, parallel with 002):
- `ViewModel/SliderViewModel.php` — Implements `ArgumentInterface`; methods: `getBanners(int $sliderId): array`, `getAutoPlayInterval(): int`, `getMediaUrl(): string`
- `Block/SliderBlock.php` — Extends `Template`, implements `IdentityInterface`; `getIdentities()` returns `['mycompany_bannerslider_' . $sliderId]`
- `view/frontend/layout/default.xml` — Reference container `content`, add slider block (disabled by default, enabled via widget or specific handles)
- `view/frontend/layout/cms_index_index.xml` — Homepage handle placing a default slider (optional, configurable via slider_id argument)

**Story 002 — Widget Integration** (Group 1, parallel with 001):
- `etc/widget.xml` — Widget declaration `mycompany_bannerslider_slider` with `slider_id` parameter (select type)
- `Model/Source/SliderSource.php` — Source model for widget dropdown — lists all active Sliders by name
- Widget renders using the same Block + ViewModel + template as layout XML placement

**Story 003 — Alpine.js Slider Component** (Group 2, parallel with 004):
- `view/frontend/templates/slider/slider.phtml` — Main template with Alpine.js `x-data` component
- Alpine component API:
  ```
  slider(totalSlides, autoPlayMs) {
    current: 0,
    autoPlayTimer: null,
    init() — start auto-play timer
    next() — advance to next slide (wraps)
    prev() — go to previous slide (wraps)
    goTo(index) — jump to specific slide
    startAutoPlay() — set interval
    stopAutoPlay() — clear interval
    destroy() — cleanup on x-destroy (Hyva pattern)
  }
  ```
- CSS transitions: `transition-transform duration-500 ease-in-out` with `translateX(-${current * 100}%)`
- Each instance gets scoped `x-data` — no `Alpine.store()`, no global state

**Story 004 — Text Overlay Support** (Group 2, parallel with 003):
- Conditional rendering in `slider.phtml`: only show overlay `<div>` when banner has title or subtitle
- XSS-safe output: `$escaper->escapeHtml($banner->getTitle())`, `$escaper->escapeHtml($banner->getSubtitle())`
- Overlay positioned absolute, bottom of slide, semi-transparent background
- Tailwind classes: `absolute bottom-0 left-0 right-0 bg-black/50 text-white p-4 md:p-6`

**Story 005 — Responsive Mobile Styles** (Group 3, sequential):
- Slider container: `relative overflow-hidden w-full`
- Arrows: `hidden md:flex` (visible on desktop, hidden on mobile — swipe instead)
- Dots: always visible, `flex justify-center gap-2 mt-4`
- Touch: rely on CSS `scroll-snap` or Alpine `x-on:touchstart/touchend` for swipe
- Aspect ratio: `aspect-[16/9] md:aspect-[21/9]` for banner images
- Full-width: no horizontal overflow on any viewport

**Hyva Tailwind Registration** (prerequisite for all stories — ADDED via DEFECT-001 hotfix):
- `view/frontend/tailwind/tailwind-source.css` — Marker file for Hyva module discovery
- `Observer/RegisterModuleForHyvaConfig.php` — Registers module in `app/etc/hyva-themes.json` via `hyva_config_generate_before` event
- `etc/frontend/events.xml` — Observer declaration
- Without this, NO Tailwind classes from the module's templates will be compiled

### Dependencies

- `001-slider-data-layer`: `BannerRepositoryInterface::getActiveBySlider()`, `SliderInterface`, `BannerInterface` (all complete)
- `Magento_Widget`: Widget framework for CMS page placement
- System config `mycompany_bannerslider/general/autoplay_interval` (created by bolt 002, story 006 — if bolt 003 runs before 002 finishes, ViewModel should use a fallback default of 5000ms)
- `$escaper` object available in all Hyva templates by default

### Technical Approach

- **ViewModel over Block**: All data logic in `SliderViewModel` (Hyva best practice). Block only provides `getIdentities()` for FPC.
- **FPC cache tags**: Block implements `IdentityInterface`. `getIdentities()` returns `[SliderCacheTagProvider::CACHE_TAG_PREFIX . $sliderId]`. This ensures page-level FPC entries are tagged per-slider.
- **Alpine.js scoped state**: Each slider instance creates its own `x-data` closure. Two sliders on the same page get independent `current`, `autoPlayTimer`, and navigation.
- **Auto-play**: `setInterval()` in `init()`. Cleared on `stopAutoPlay()` (mouseenter) and `destroy()` (page navigation in Hyva SPA mode).
- **Widget integration**: Widget XML defines `slider_id` param → passed as block argument → consumed by ViewModel via `$block->getData('slider_id')`.
- **Image URLs**: ViewModel provides `getMediaUrl()` which prepends `pub/media/mycompany/bannerslider/` to the banner's `image` field.
- **No jQuery, no RequireJS**: Pure Alpine.js + Tailwind CSS only.

### Acceptance Criteria

- [ ] Slider renders on Hyva homepage with active banners from DB
- [ ] Auto-play advances slides at configured interval (ms from system config, default 5000)
- [ ] Prev/Next arrows navigate slides; wrap at boundaries
- [ ] Dot indicators reflect current slide index
- [ ] Two widgets on same page show different sliders independently (separate `x-data` scopes)
- [ ] Banners with title/subtitle show overlay; image-only banners show no overlay
- [ ] All text output escaped via `$escaper->escapeHtml()`, URLs via `$escaper->escapeUrl()`
- [ ] Empty slider (no active banners) renders without errors — hidden or "no banners" message
- [ ] Slider is full-width, responsive, no horizontal overflow on mobile
- [ ] Arrows hidden on mobile, visible on desktop (md: breakpoint)
- [ ] FPC cache hit on second page load
- [ ] No JS errors in browser console
- [ ] Widget can be inserted in any CMS page/block targeting a specific Slider ID
