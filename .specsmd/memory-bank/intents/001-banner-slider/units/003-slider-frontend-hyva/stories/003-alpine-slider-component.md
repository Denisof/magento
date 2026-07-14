---
id: 003-alpine-slider-component
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
story_type: frontend-hyva
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 003-slider-frontend-hyva
implemented: false
depends_on: [001-viewmodel-and-layout-xml]
---

# Story: 003-alpine-slider-component

## User Story

**As a** storefront visitor
**I want** to see a banner slider that automatically advances and has navigation controls
**So that** I can view all promotional banners and manually navigate between them

## Acceptance Criteria

- [ ] **Given** the slider has 3+ active banners, **When** the page loads, **Then** the first banner is displayed and auto-play begins using the configured interval
- [ ] **Given** auto-play is running, **When** the interval elapses, **Then** the next slide is shown with a smooth CSS transition (fade or slide)
- [ ] **Given** I am on the last slide and auto-play advances, **When** the interval elapses, **Then** the slider wraps back to the first slide
- [ ] **Given** I click the "Next" arrow, **When** clicked, **Then** the next slide is shown immediately and auto-play resets
- [ ] **Given** I click the "Previous" arrow, **When** clicked, **Then** the previous slide is shown and auto-play resets
- [ ] **Given** dot indicators are displayed, **When** a slide is active, **Then** the corresponding dot is visually highlighted
- [ ] **Given** I click a dot, **When** clicked, **Then** the corresponding slide is shown and auto-play resets
- [ ] **Given** two slider instances on the same page, **When** I navigate one, **Then** the other slider is unaffected
- [ ] **Given** the slider has only 1 banner, **When** rendered, **Then** navigation arrows and dots are hidden (no point navigating)

## Technical Notes

- Alpine.js component defined as inline `x-data` function in the template (not global store)
- State: `{ currentIndex: 0, total: {banners.count}, interval: null }`
- Auto-play: `setInterval()` in `x-init`, cleared on component destroy via `$cleanup` (Alpine 3 lifecycle)
- Navigation: `next()`, `prev()` methods with wrapping; reset interval on manual navigation
- Transition: CSS `transition-all duration-500` on slide wrapper, or `x-transition` directives
- Dots: rendered from banners array, `@click="goTo(index)"` handlers
- Scoping: each instance has own `x-data` — no `Alpine.store()` usage
- No jQuery, no RequireJS, no third-party slider library

## Dependencies

### Requires
- 001-viewmodel-and-layout-xml

### Enables
- 004-text-overlay-support
- 005-responsive-mobile-styles

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| 0 active banners | Slider renders empty div, no JS errors |
| 1 active banner | Banner shown, no arrows/dots, auto-play still runs (no-op) |
| Page hidden (tab switch) | Auto-play continues (MVP — no `visibilitychange` handling) |
| Very fast interval (< 500ms) | Transition may overlap — no crash, visual artifact only |

## Out of Scope

- Touch/swipe gesture support (covered in story 005 as mobile consideration)
- Pause on hover
