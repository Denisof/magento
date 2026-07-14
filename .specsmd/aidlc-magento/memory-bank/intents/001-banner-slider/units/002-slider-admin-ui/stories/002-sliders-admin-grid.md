---
id: 002-sliders-admin-grid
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

# Story: 002-sliders-admin-grid

## User Story

**As a** store admin
**I want** a grid listing all Sliders with mass actions
**So that** I can see, filter, and bulk-manage my slider groups

## Acceptance Criteria

- [ ] **Given** I navigate to Content > Banner Slider > Sliders, **When** the page loads, **Then** a grid displays all sliders with columns: ID, Name, Status, Created At
- [ ] **Given** sliders exist, **When** I search/filter by Name, **Then** the grid filters correctly
- [ ] **Given** I select multiple sliders, **When** I choose "Delete" from mass actions, **Then** selected sliders are deleted and a success message shown
- [ ] **Given** I select multiple sliders, **When** I choose "Enable" or "Disable" from mass actions, **Then** their status is updated
- [ ] **Given** I click "Add New Slider", **When** the page loads, **Then** I am taken to the Slider create form
- [ ] **Given** I click "Edit" on a row, **When** the page loads, **Then** I am taken to the Slider edit form pre-filled with that slider's data

## Technical Notes

- UI Component grid: `view/adminhtml/ui_component/mycompany_bannerslider_slider_listing.xml`
- DataProvider: `MyCompany\BannerSlider\Ui\Component\Listing\DataProvider\SliderDataProvider`
- Mass action controller: `Controller/Adminhtml/Slider/MassDelete.php`, `MassStatus.php`
- Index controller: `Controller/Adminhtml/Slider/Index.php`
- Columns: `slider_id`, `name`, `status` (rendered as Yes/No), `created_at`

## Dependencies

### Requires
- 001-admin-menu-and-acl

### Enables
- 003-slider-admin-form

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| No sliders exist | Grid shows empty state message |
| Mass delete all sliders | All deleted, associated banners cascade deleted |

## Out of Scope

- Inline editing of grid cells
- Export to CSV
