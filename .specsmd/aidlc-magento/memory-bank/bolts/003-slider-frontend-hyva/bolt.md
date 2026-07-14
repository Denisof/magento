---
id: 003-slider-frontend-hyva
unit: 003-slider-frontend-hyva
intent: 001-banner-slider
type: simple-construction-bolt
status: complete
stories:
  - 001-viewmodel-and-layout-xml
  - 002-widget-integration
  - 003-alpine-slider-component
  - 004-text-overlay-support
  - 005-responsive-mobile-styles
created: 2026-03-06T00:00:00Z
started: 2026-03-06T00:00:00Z
completed: 2026-03-06T00:00:00Z
current_stage: test
stages_completed:
  - name: plan
    completed: 2026-03-06T00:00:00Z
    artifact: implementation-plan.md
  - name: implement
    completed: 2026-03-06T00:00:00Z
  - name: test
    completed: 2026-03-06T00:00:00Z
    artifact: test-report.md
  - name: hotfix
    completed: 2026-03-08T16:36:00Z
    artifact: test-report.md
    note: "DEFECT-001: Missing Hyva Tailwind module registration — slider CSS classes not compiled"

requires_bolts: [001-slider-data-layer]
enables_bolts: []
requires_units: []
blocks: false

complexity:
  avg_complexity: 2
  avg_uncertainty: 1
  max_dependencies: 1
  testing_scope: 1

stories_execution:
  - group: 1
    parallel: true
    stories:
      - id: 001-viewmodel-and-layout-xml
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
      - id: 002-widget-integration
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
  - group: 2
    parallel: true
    stories:
      - id: 003-alpine-slider-component
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
      - id: 004-text-overlay-support
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
  - group: 3
    parallel: false
    stories:
      - id: 005-responsive-mobile-styles
        story_type: frontend-hyva
        agent: magento-theme-developer
        domain_context: null
---

# Bolt: 003-slider-frontend-hyva

## Overview

Hyva frontend bolt for `MyCompany_BannerSlider`. Delivers the complete storefront experience: ViewModel/Block with FPC tags, layout XML, widget integration, Alpine.js slider component with auto-play and navigation, text overlay, and responsive Tailwind CSS styling.

## Objective

After this bolt, the banner slider renders correctly on the Hyva storefront — FPC-cached, Alpine.js-powered, fully responsive, with text overlay and widget placement support. Multiple independent instances can coexist on a single page.

## Stories Included

- **001-viewmodel-and-layout-xml**: ViewModel, Block (FPC tags), layout XML, homepage placement (Must)
- **002-widget-integration**: `etc/widget.xml`, Sliders source model, widget rendering (Must)
- **003-alpine-slider-component**: Alpine.js slider, auto-play, prev/next, dots, independent scoping (Must)
- **004-text-overlay-support**: Conditional title/subtitle overlay, XSS-safe (Must)
- **005-responsive-mobile-styles**: Tailwind responsive classes, arrow visibility, touch targets (Must)

## Bolt Type

**Type**: Simple Construction Bolt (all `frontend-hyva` story types)
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan**: Define template structure, Alpine.js component API, Tailwind class list → `implementation-plan.md`
- [ ] **2. Implement**: Generate ViewModel, Block, layout XML, widget XML, slider.phtml with Alpine.js
- [ ] **3. Test**: Browser verification checklist — render, auto-play, navigation, overlay, responsive, multiple instances

## Dependencies

### Requires
- **001-slider-data-layer** (Required): `BannerRepositoryInterface` must exist for ViewModel to call

### Enables
- None (leaf unit — can be built in parallel with 002-slider-admin-ui after 001 completes)

## Success Criteria

- [ ] Slider renders on Hyva homepage with active banners from DB
- [ ] Auto-play advances slides at configured interval (milliseconds from system config)
- [ ] Prev/Next arrows and dot navigation work independently
- [ ] Two widgets on same page show different sliders independently
- [ ] Title/subtitle overlay present on banners with text; absent on image-only banners
- [ ] All text output XSS-escaped
- [ ] Slider is full-width, responsive, no horizontal overflow on mobile
- [ ] FPC cache hit on second page load; invalidation after admin banner save

## Defects

### DEFECT-001: Missing Hyva Tailwind Module Registration (2026-03-08)

**Severity**: Critical (slider visually broken — all slides visible simultaneously)

**Root cause**: Story 003 implementation omitted Hyva Tailwind module registration. The module's `.phtml` templates were not in the Tailwind JIT scan path, so classes like `min-w-full` (critical for single-slide visibility) were never compiled into `styles.css`.

**Missed files**:
1. `view/frontend/tailwind/tailwind-source.css` — Hyva module CSS registration marker
2. `Observer/RegisterModuleForHyvaConfig.php` — Observer to register module in `app/etc/hyva-themes.json`
3. `etc/frontend/events.xml` — Observer declaration for `hyva_config_generate_before` event

**Fix applied**: Created all 3 files, ran `bin/magento hyva:config:generate` + `npm run build` in theme tailwind directory. Verified slider renders correctly with browser testing.

**Process gap**: Test stage performed static code review only — no actual browser verification was done despite the test report marking all functional checks as passing.

**Lesson learned**: All `frontend-hyva` story types MUST include Hyva Tailwind registration as a prerequisite. Browser-based testing (not just code review) is required for frontend bolts.

## Notes

- Use `x-data` inline Alpine.js (not `Alpine.store`) for scoping
- All Tailwind classes must appear literally in `.phtml` for JIT compilation
- **Module MUST register with Hyva's Tailwind build via `hyva_config_generate_before` observer**
- ViewModel is preferred over Block for data logic (Hyva best practice)
- Widget `slider_id` param is passed as block argument and consumed by ViewModel
