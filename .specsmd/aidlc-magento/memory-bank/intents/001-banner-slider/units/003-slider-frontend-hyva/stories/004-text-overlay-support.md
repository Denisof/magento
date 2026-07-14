---
id: 004-text-overlay-support
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
story_type: frontend-hyva
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 003-slider-frontend-hyva
implemented: false
depends_on: [003-alpine-slider-component]
---

# Story: 004-text-overlay-support

## User Story

**As a** storefront visitor
**I want** to see title and subtitle text overlaid on banner images when configured
**So that** promotional messaging is communicated directly on the banner

## Acceptance Criteria

- [ ] **Given** a banner has a Title set, **When** it is displayed, **Then** the title text appears overlaid on the image (e.g., bottom-left or center)
- [ ] **Given** a banner has both Title and Subtitle set, **When** displayed, **Then** both title and subtitle are shown in the overlay area
- [ ] **Given** a banner has no Title and no Subtitle, **When** displayed, **Then** no overlay element is rendered in the DOM (not just hidden — truly absent)
- [ ] **Given** overlay text contains HTML characters (`<`, `>`, `&`), **When** rendered, **Then** characters are escaped via `$escaper->escapeHtml()` — no XSS
- [ ] **Given** a very long title (100+ chars), **When** displayed, **Then** text is truncated or wraps within the overlay without breaking layout

## Technical Notes

- Overlay rendered inside each slide `<div>` as a conditionally present child element
- PHP-side conditional: `<?php if ($banner->getTitle() || $banner->getSubtitle()): ?>`
- Tailwind classes for overlay: `absolute bottom-0 left-0 right-0 bg-black/50 text-white p-4` (or similar)
- Title: `<h2 class="text-xl font-bold">`, Subtitle: `<p class="text-sm mt-1">`
- Both fields escaped with `$escaper->escapeHtml()`
- Overlay container uses `absolute` positioning; slide wrapper uses `relative`

## Dependencies

### Requires
- 003-alpine-slider-component

### Enables
- None

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Title set, subtitle empty | Only title rendered in overlay |
| Subtitle set, title empty | Only subtitle rendered (title element omitted) |
| Overlay text color vs image | Semi-transparent dark background ensures readability |

## Out of Scope

- Per-banner overlay position configuration
- Rich text / HTML in title/subtitle (plain text only)
- CTA button within overlay
