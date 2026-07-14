---
id: 005-responsive-mobile-styles
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
story_type: frontend-hyva
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 003-slider-frontend-hyva
implemented: false
depends_on: [003-alpine-slider-component, 004-text-overlay-support]
---

# Story: 005-responsive-mobile-styles

## User Story

**As a** storefront visitor on any device
**I want** the banner slider to look correct and be usable on mobile, tablet, and desktop
**So that** the slider is accessible and visually consistent regardless of screen size

## Acceptance Criteria

- [ ] **Given** I view the slider on a mobile screen (< 768px), **When** the page loads, **Then** the slider is full-width with correct aspect ratio and no horizontal overflow
- [ ] **Given** I view on mobile, **When** the slider is visible, **Then** prev/next arrows are hidden (touch/swipe is the primary interaction)
- [ ] **Given** I view on tablet/desktop (≥ 768px), **When** the slider is visible, **Then** prev/next arrows are displayed and functional
- [ ] **Given** dot indicators, **When** viewed on mobile, **Then** dots are large enough to tap (min 44x44px touch target)
- [ ] **Given** banner images, **When** rendered at different breakpoints, **Then** images use `object-fit: cover` to maintain aspect ratio without distortion
- [ ] **Given** text overlay on mobile, **When** displayed, **Then** overlay text is readable (appropriate font size, sufficient contrast)
- [ ] **Given** the slider wrapper, **When** at any breakpoint, **Then** there is no horizontal scroll introduced on the page

## Technical Notes

- Arrow visibility: `hidden md:flex` Tailwind classes on arrow button elements
- Slider wrapper: `w-full overflow-hidden` to prevent horizontal scroll
- Image: `<img class="w-full h-auto object-cover aspect-[16/5] md:aspect-[16/6]">` (or configured ratio)
- Dot size: `w-3 h-3 md:w-2 md:h-2` with larger tap area via padding
- Overlay font: `text-sm md:text-xl` for responsive type scaling
- Tailwind JIT: all classes must appear literally in template for JIT to include them (no dynamic class construction)
- Test breakpoints: 375px (mobile), 768px (tablet), 1280px (desktop)

## Dependencies

### Requires
- 003-alpine-slider-component
- 004-text-overlay-support

### Enables
- None (final story in unit)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Very tall image on mobile | `object-fit: cover` with fixed aspect ratio prevents layout shift |
| Landscape mobile orientation | Slider adapts, no overflow |
| Reduced motion preference | CSS transitions respect `prefers-reduced-motion` if possible |

## Out of Scope

- Touch swipe gesture implementation (arrows + dots are sufficient for MVP)
- Custom breakpoint configuration per slider
