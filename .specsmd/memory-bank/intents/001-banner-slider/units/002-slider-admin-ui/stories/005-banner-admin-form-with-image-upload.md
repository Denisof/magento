---
id: 005-banner-admin-form-with-image-upload
unit: 002-slider-admin-ui
intent: 001-banner-slider
story_type: admin-ui
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 002-slider-admin-ui
implemented: false
depends_on: [004-banners-admin-grid]
---

# Story: 005-banner-admin-form-with-image-upload

## User Story

**As a** store admin
**I want** a form to create and edit Banners including image upload with preview
**So that** I can fully configure each banner slide with content and imagery

## Acceptance Criteria

- [ ] **Given** I open the Banner create form, **When** the form loads, **Then** I see fields: Slider (required select), Title (text, optional), Subtitle (text, optional), Image (uploader, required), Link URL (text, optional), Link Target (select: `_self`/`_blank`), Alt Text (text, optional), Sort Order (number, default 0), Status (Yes/No, default Yes)
- [ ] **Given** I upload a JPG/PNG/WebP image under 5MB, **When** upload completes, **Then** a preview of the image is shown and the path is stored
- [ ] **Given** I upload a file that is not JPG/PNG/WebP, **When** upload is attempted, **Then** an error "Invalid file type" is shown
- [ ] **Given** I upload a file over 5MB, **When** upload is attempted, **Then** an error "File size exceeds limit" is shown
- [ ] **Given** I submit the form without selecting an image, **When** save is attempted, **Then** a validation error "Image is required" is shown
- [ ] **Given** I save a valid banner, **When** save completes, **Then** the image is stored at `pub/media/mycompany/bannerslider/{filename}` and the relative path saved in DB
- [ ] **Given** I edit an existing banner, **When** the form loads, **Then** the current image preview is shown

## Technical Notes

- UI Component form: `view/adminhtml/ui_component/mycompany_bannerslider_banner_form.xml`
- Image uploader: use `\Magento\Catalog\Model\ImageUploader` pattern (or copy with custom base path `mycompany/bannerslider`)
- Upload controller: `Controller/Adminhtml/Banner/Upload.php` — handles AJAX image upload, returns JSON with file path
- Save controller: `Controller/Adminhtml/Banner/Save.php` — moves tmp image to final path, saves via `BannerRepositoryInterface`
- Server-side MIME check: `image/jpeg`, `image/png`, `image/webp` only
- Max file size: 5MB (5242880 bytes)
- Slider select field: loaded from all sliders collection

## Dependencies

### Requires
- 004-banners-admin-grid

### Enables
- None

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Upload interrupted mid-transfer | Temp file cleaned up, error message shown |
| Same filename uploaded twice | Magento uploader appends suffix to avoid collision |
| Slider dropdown empty (no sliders yet) | Show message "Please create a slider first" |

## Out of Scope

- Image resizing or thumbnail generation
- Multiple image upload per banner
