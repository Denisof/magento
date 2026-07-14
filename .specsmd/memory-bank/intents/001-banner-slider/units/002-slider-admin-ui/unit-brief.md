---
unit: 002-slider-admin-ui
intent: 001-banner-slider
unit_type: admin-ui
phase: inception
status: draft
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# Unit Brief: Slider Admin UI

## Purpose

All Magento Admin Panel UI for the Banner Slider module: menu entries, ACL resources, Sliders grid + form, Banners grid + form (with image uploader), and the system configuration section for auto-play interval.

## Scope

### In Scope
- Admin menu: Content > Banner Slider > Sliders / Banners
- ACL resource tree: `MyCompany_BannerSlider::manage`
- Sliders UI component grid (list, mass-enable, mass-disable, mass-delete)
- Slider UI component form (name, status fields)
- Banners UI component grid (list, filter by Slider, mass actions)
- Banner UI component form (slider select, title, subtitle, image upload, link URL, link target, alt text, sort order, status)
- Image uploader field for banner image (`pub/media/mycompany/bannerslider/`)
- System config section: Stores > Configuration > MyCompany > Banner Slider > Auto-play Interval

### Out of Scope
- Data models and repositories (handled by `001-slider-data-layer`)
- Storefront rendering (handled by `003-slider-frontend-hyva`)

---

## Assigned Requirements

| FR | Requirement | Priority |
|----|-------------|----------|
| FR-1 (UI) | Sliders admin grid + form (CRUD, mass actions) | Must |
| FR-2 (UI) | Banners admin grid + form (CRUD, filter by Slider, mass actions) | Must |
| FR-3 | Banner image upload (media uploader, MIME validation, 5MB max, preview) | Must |
| FR-8 | Auto-play interval system config (Stores > Config, default 5s) | Must |

---

## Domain Concepts

### Key Operations

| Operation | Description | Inputs | Outputs |
|-----------|-------------|--------|---------|
| List Sliders | Render UI component grid backed by Slider collection | HTTP GET | Admin grid HTML |
| Save Slider | Persist slider via repository after form submit | Form POST data | Redirect + success message |
| List Banners | Render UI component grid with Slider filter | HTTP GET | Admin grid HTML |
| Save Banner | Persist banner + image via repository | Form POST + file | Redirect + success message |
| Mass Delete | Delete selected records | Selected IDs | Redirect + count message |
| Mass Enable/Disable | Toggle status on selected records | Selected IDs + action | Redirect + count message |
| Upload Image | Store image to media directory | Multipart file | Image path string |

---

## Story Summary

| Metric | Count |
|--------|-------|
| Total Stories | 6 |
| Must Have | 6 |
| Should Have | 0 |
| Could Have | 0 |

### Stories

| Story ID | Title | Priority | Status |
|----------|-------|----------|--------|
| 001-admin-menu-and-acl | Admin menu entries and ACL resources | Must | Planned |
| 002-sliders-admin-grid | Sliders UI component grid | Must | Planned |
| 003-slider-admin-form | Slider create/edit UI component form | Must | Planned |
| 004-banners-admin-grid | Banners UI component grid with slider filter | Must | Planned |
| 005-banner-admin-form-with-image-upload | Banner form with image uploader field | Must | Planned |
| 006-autoplay-system-config | Auto-play interval system config section | Must | Planned |

---

## Dependencies

### Depends On
| Unit | Reason |
|------|--------|
| 001-slider-data-layer | Repositories and models backing the admin grids/forms |

### Depended By
| Unit | Reason |
|------|--------|
| None | Admin UI is a leaf unit |

---

## Technical Context

### Suggested Technology
- Magento UI Components (XML-driven grids and forms in `view/adminhtml/ui_component/`)
- `DataProvider` classes extending `\Magento\Ui\DataProvider\AbstractDataProvider`
- Admin controllers extending `\Magento\Backend\App\Action`
- Image upload via `\Magento\Catalog\Model\ImageUploader` (or custom uploader using same pattern)
- System config via `etc/adminhtml/system.xml` + `etc/config.xml` for defaults

### Integration Points
| Integration | Type | Protocol |
|-------------|------|----------|
| 001-slider-data-layer | Repository calls | PHP |
| Magento Media Uploader | File storage | File system |

---

## Constraints

- All admin controllers must check `MyCompany_BannerSlider::manage` ACL
- Image MIME validation server-side (not just extension check)
- Image stored at `pub/media/mycompany/bannerslider/`
- UI component XML follows Magento 2.4 conventions (no deprecated patterns)

---

## Success Criteria

### Functional
- [ ] Admin can navigate Content > Banner Slider > Sliders and see the grid
- [ ] Admin can create, edit, delete a Slider; mass actions work
- [ ] Admin can create, edit, delete a Banner with image upload; image preview shown
- [ ] Banner grid can be filtered by Slider
- [ ] System config auto-play field saves and retrieves correctly
- [ ] Non-admin role without ACL is denied access (403)

---

## Bolt Suggestions

| Bolt | Type | Stories | Objective |
|------|------|---------|-----------|
| 002-slider-admin-ui | simple-construction-bolt | 001–006 | Complete admin UI in one bolt |
