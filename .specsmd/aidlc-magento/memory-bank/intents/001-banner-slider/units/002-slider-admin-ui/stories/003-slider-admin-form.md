---
id: 003-slider-admin-form
unit: 002-slider-admin-ui
intent: 001-banner-slider
story_type: admin-ui
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 002-slider-admin-ui
implemented: false
depends_on: [002-sliders-admin-grid]
---

# Story: 003-slider-admin-form

## User Story

**As a** store admin
**I want** a form to create and edit Sliders
**So that** I can manage slider groups with name and status

## Acceptance Criteria

- [ ] **Given** I click "Add New Slider", **When** the form loads, **Then** I see fields: Name (text, required), Status (Yes/No toggle, default Yes)
- [ ] **Given** I fill in Name and click "Save", **When** save completes, **Then** the slider is saved and I am redirected to the grid with a success message
- [ ] **Given** Name is left empty, **When** I click "Save", **Then** a validation error "This field is required" is shown
- [ ] **Given** I open an existing slider, **When** the form loads, **Then** all fields are pre-filled with current values
- [ ] **Given** I edit a slider and click "Save and Continue Edit", **When** save completes, **Then** I remain on the form with a success message
- [ ] **Given** I click "Back", **When** navigating, **Then** I am returned to the Sliders grid without saving

## Technical Notes

- UI Component form: `view/adminhtml/ui_component/mycompany_bannerslider_slider_form.xml`
- FormDataProvider: `MyCompany\BannerSlider\Ui\Component\Form\DataProvider\SliderFormDataProvider`
- Save controller: `Controller/Adminhtml/Slider/Save.php` — uses `SliderRepositoryInterface`
- Edit controller: `Controller/Adminhtml/Slider/Edit.php`
- New controller: `Controller/Adminhtml/Slider/NewAction.php`

## Dependencies

### Requires
- 002-sliders-admin-grid

### Enables
- None

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Duplicate slider name | Allowed (no unique constraint on name) |
| Save fails (DB error) | Error message shown, redirect to form with data retained |

## Out of Scope

- Banner management within slider form (handled by banners grid)
