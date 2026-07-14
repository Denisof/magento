---
id: 002-slider-admin-ui
unit: 002-slider-admin-ui
intent: 001-banner-slider
type: simple-construction-bolt
status: complete
stories:
  - 001-admin-menu-and-acl
  - 002-sliders-admin-grid
  - 003-slider-admin-form
  - 004-banners-admin-grid
  - 005-banner-admin-form-with-image-upload
  - 006-autoplay-system-config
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
      - id: 001-admin-menu-and-acl
        story_type: admin-ui
        agent: magento-ui-component-developer
        domain_context: null
      - id: 006-autoplay-system-config
        story_type: configuration
        agent: magento-module-developer
        domain_context: magento-configuration-analyst
  - group: 2
    parallel: true
    stories:
      - id: 002-sliders-admin-grid
        story_type: admin-ui
        agent: magento-ui-component-developer
        domain_context: null
      - id: 004-banners-admin-grid
        story_type: admin-ui
        agent: magento-ui-component-developer
        domain_context: null
  - group: 3
    parallel: true
    stories:
      - id: 003-slider-admin-form
        story_type: admin-ui
        agent: magento-ui-component-developer
        domain_context: null
      - id: 005-banner-admin-form-with-image-upload
        story_type: admin-ui
        agent: magento-ui-component-developer
        domain_context: null
---

# Bolt: 002-slider-admin-ui

## Overview

Admin UI bolt for `MyCompany_BannerSlider`. Delivers the complete Magento Admin Panel interface: menu, ACL, Sliders grid + form, Banners grid + form with image upload, and system config for auto-play interval.

## Objective

After this bolt, store admins can fully manage sliders and banners through the Admin Panel, upload banner images, and configure auto-play interval — with no developer intervention required.

## Stories Included

- **001-admin-menu-and-acl**: Admin menu under Content + ACL resource (Must)
- **002-sliders-admin-grid**: Sliders UI component grid with mass actions (Must)
- **003-slider-admin-form**: Slider create/edit form (Must)
- **004-banners-admin-grid**: Banners grid with Slider filter + mass actions (Must)
- **005-banner-admin-form-with-image-upload**: Banner form with media uploader (Must)
- **006-autoplay-system-config**: System config section for auto-play interval (Must)

## Bolt Type

**Type**: Simple Construction Bolt (all `admin-ui` and `configuration` story types)
**Definition**: `.specsmd/aidlc-magento/templates/construction/bolt-types/simple-construction-bolt.md`

## Stages

- [ ] **1. Plan**: Define file structure, UI component XML, controller list → `implementation-plan.md`
- [ ] **2. Implement**: Generate all admin XML, controllers, data providers, upload handler
- [ ] **3. Test**: Manual verification checklist + PHPUnit for controllers

## Dependencies

### Requires
- **001-slider-data-layer** (Required): Repositories and models must exist before data providers can be built

### Enables
- None (leaf unit)

## Success Criteria

- [ ] Admin can navigate to Content > Banner Slider > Sliders and Banners
- [ ] Full CRUD for sliders and banners works in admin
- [ ] Image upload stores file at `pub/media/mycompany/bannerslider/` with preview
- [ ] MIME validation rejects non-image uploads
- [ ] System config saves auto-play interval and default is 5
- [ ] Non-authorized admin role gets 403

## Notes

- Build menu + ACL first (story 001) before grids/forms
- System config (story 006) is independent — can be built in parallel with menu/ACL
- Image uploader follows `Magento_Catalog` pattern for compatibility
