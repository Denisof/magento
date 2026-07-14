---
id: 002-widget-integration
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

# Story: 002-widget-integration

## User Story

**As a** store admin
**I want** to insert a Banner Slider widget into any CMS page via the Admin widget insertion dialog
**So that** I can place different sliders on different pages without touching layout XML

## Acceptance Criteria

- [ ] **Given** I am editing a CMS page and open the widget insertion dialog, **When** I browse widget types, **Then** "Banner Slider" appears as an available widget type
- [ ] **Given** I select "Banner Slider" widget, **When** the widget options appear, **Then** I see a "Slider" dropdown listing all active sliders by name
- [ ] **Given** I select a slider and insert the widget, **When** the CMS page is saved and rendered on the storefront, **Then** the correct slider's banners are displayed
- [ ] **Given** two Banner Slider widgets on the same CMS page with different slider IDs, **When** the page renders, **Then** both sliders display independently with correct banners for each
- [ ] **Given** the selected slider has no active banners, **When** the widget renders, **Then** the block is empty with no errors

## Technical Notes

- `etc/widget.xml` — declare widget type `MyCompany\BannerSlider\Block\Slider` with parameter: `slider_id` (select field populated from `MyCompany\BannerSlider\Model\Config\Source\Sliders`)
- `Model/Config/Source/Sliders.php` — implements `\Magento\Framework\Option\ArrayInterface`, returns all sliders as options array
- Widget injects `slider_id` as block argument, which Block passes to ViewModel
- Multiple widgets work via independent `x-data` Alpine scopes (ensured in story 003)

## Dependencies

### Requires
- 001-viewmodel-and-layout-xml

### Enables
- None

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| No sliders exist in DB | Widget options shows empty dropdown with hint |
| Widget placed on page, then slider deleted | Block renders empty (getActiveBySlider returns []) |

## Out of Scope

- Widget preview in admin WYSIWYG
