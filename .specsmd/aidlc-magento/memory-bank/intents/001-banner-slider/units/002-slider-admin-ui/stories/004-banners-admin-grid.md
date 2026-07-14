---
id: 004-banners-admin-grid
unit: 002-slider-admin-ui
intent: 001-banner-slider
story_type: admin-ui
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 002-slider-admin-ui
implemented: false
depends_on: [001-admin-menu-and-acl]
---

# Story: 004-banners-admin-grid

## User Story

**As a** store admin
**I want** a grid listing all Banners with filtering by Slider and mass actions
**So that** I can manage individual banners and bulk-operate on them

## Acceptance Criteria

- [ ] **Given** I navigate to Content > Banner Slider > Banners, **When** the page loads, **Then** a grid shows all banners with columns: ID, Title, Slider (name), Status, Sort Order, Created At
- [ ] **Given** banners exist, **When** I filter by Slider using a dropdown, **Then** only banners from that slider are shown
- [ ] **Given** I select banners, **When** I use mass actions Delete / Enable / Disable, **Then** the action is applied and a count message shown
- [ ] **Given** I click "Add New Banner", **When** the page loads, **Then** I am taken to the Banner create form
- [ ] **Given** I click "Edit" on a row, **When** the page loads, **Then** I am taken to the Banner edit form

## Technical Notes

- UI Component grid: `view/adminhtml/ui_component/mycompany_bannerslider_banner_listing.xml`
- DataProvider: `MyCompany\BannerSlider\Ui\Component\Listing\DataProvider\BannerDataProvider` — joins slider name via collection join
- Slider filter: select/dropdown populated from all sliders
- Mass action controllers: `Controller/Adminhtml/Banner/MassDelete.php`, `MassStatus.php`

## Dependencies

### Requires
- 001-admin-menu-and-acl

### Enables
- 005-banner-admin-form-with-image-upload

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| No banners exist | Empty grid with "Add New Banner" CTA |
| Slider is deleted while viewing banners grid | Banners cascade deleted, grid refreshes empty |

## Out of Scope

- Inline sort_order drag-and-drop
