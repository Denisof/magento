---
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
unit_type: frontend-hyva
phase: inception
status: draft
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# Unit Brief: Slider Frontend (Hyva)

## Purpose

Hyva storefront implementation of the banner slider. Provides a thin ViewModel/Block class, layout XML, Magento widget integration, and an Alpine.js slider component with Tailwind CSS styling. Supports multiple independent instances per page, optional text overlay, responsive design, and FPC cache tag emission.

## Scope

### In Scope
- `ViewModel` class implementing `\Magento\Framework\View\Element\Block\ArgumentInterface` — loads active banners via `BannerRepository`, exposes auto-play interval from system config
- Block class extending `\Magento\Framework\View\Element\Template` — emits FPC cache tags per Slider ID via `IdentityInterface`
- Layout XML: default handle placing slider block (configurable)
- Widget: `etc/widget.xml` declaring Banner Slider widget with Slider ID param
- Hyva `.phtml` template rendering banners as an Alpine.js component
- Alpine.js slider logic: auto-play timer, prev/next navigation, dot indicators, slide transitions
- Text overlay: conditionally rendered title/subtitle on each slide
- Responsive styling: Tailwind CSS classes, mobile-first, arrows hidden on mobile
- Independent scoping: each slider instance has its own `x-data` scope

### Out of Scope
- Data models and repositories (handled by `001-slider-data-layer`)
- Admin UI (handled by `002-slider-admin-ui`)
- Server-side image resizing/CDN (not in MVP scope)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-4 | Text overlay (title + subtitle) on banner images | Must |
| FR-5 | Alpine.js slider: auto-play, prev/next, dots, CSS transitions | Must |
| FR-6 | Multiple independent slider instances per page (scoped Alpine state) | Must |
| FR-7 | Widget + layout XML integration | Must |

---

## Domain Concepts

### Key Operations

| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| `ViewModel::getBanners` | Load active banners for slider_id, sorted | slider_id (int) | BannerInterface[] |
| `ViewModel::getAutoPlayInterval` | Fetch interval from system config | - | int (seconds) |
| `Block::getIdentities` | Return FPC cache tags for this slider | - | string[] (`mycompany_bannerslider_{id}`) |
| Alpine `slider()` component | Manages slide index, auto-play timer, navigation | — | Reactive DOM updates |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 5 |
| Must Have | 5 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Priority | Status |
|----------|-------|----------|--------|
| 001-viewmodel-and-layout-xml | ViewModel, Block, layout XML setup | Must | Planned |
| 002-widget-integration | Widget XML and widget block configuration | Must | Planned |
| 003-alpine-slider-component | Alpine.js slider with auto-play and navigation | Must | Planned |
| 004-text-overlay-support | Conditional title/subtitle text overlay on slides | Must | Planned |
| 005-responsive-mobile-styles | Responsive Tailwind CSS, mobile arrow behavior | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-slider-data-layer | `BannerRepositoryInterface` for loading active banners |

### Depended By
| Unit | Reason |
|------|--------|
| None | Frontend is a leaf unit |

---

## Technical Context

### Suggested Technology
- `ViewModel` implementing `\Magento\Framework\View\Element\Block\ArgumentInterface` (Hyva best practice over Block subclass for logic)
- Block extending `\Magento\Framework\View\Element\Template` with `\Magento\Framework\DataObject\IdentityInterface` for FPC tags
- Alpine.js 3.x `x-data` component with local state (no global store)
- Tailwind CSS JIT: utility classes only, no custom CSS unless necessary
- Template at `view/frontend/templates/slider/slider.phtml`
- Widget defined in `etc/widget.xml` with `slider_id` parameter (select field showing active sliders)

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| 001-slider-data-layer | PHP method call | `BannerRepositoryInterface` |
| Magento System Config | PHP | `\Magento\Framework\App\Config\ScopeConfigInterface` |
| Magento FPC | Cache tags | `IdentityInterface::getIdentities()` |

---

## Constraints

- No jQuery, no RequireJS in frontend code
- Each Alpine component instance must be fully self-contained (`x-data` with no shared global state)
- Auto-play timer must be cleared on component destroy (`x-init` cleanup)
- All banner text output escaped via `$escaper->escapeHtml()`
- All banner URLs escaped via `$escaper->escapeUrl()`
- **Module MUST register with Hyva Tailwind build** via `hyva_config_generate_before` observer + `view/frontend/tailwind/tailwind-source.css` — without this, Tailwind JIT will not scan the module's templates and utility classes will silently fail to compile (see DEFECT-001 in bolt 003)

---

## Success Criteria

### Functional
- [ ] Banner slider renders correctly on Hyva homepage with active banners
- [ ] Auto-play advances slides automatically using configured interval
- [ ] Prev/Next arrows navigate slides independently
- [ ] Dot indicators reflect current slide
- [ ] Two slider widgets on same page operate independently (different slider IDs, separate timers)
- [ ] Banners with title/subtitle show text overlay; image-only banners show no overlay
- [ ] Empty slider (no active banners) renders without errors or broken layout
- [ ] Widget can be inserted in any CMS page and targets correct Slider

### Non-Functional
- [ ] No JS errors in browser console
- [ ] Tailwind classes render correctly (JIT compilation)
- [ ] Slider block serves from FPC after first render
- [ ] Cache invalidates after admin banner save

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 003-slider-frontend-hyva | simple-construction-bolt | 001–005 | Complete Hyva frontend in one bolt |
