---
stage: plan
bolt: 002-slider-admin-ui
created: 2026-03-06T00:00:00Z
---

## Implementation Plan: Slider Admin UI

### Objective

Deliver the complete Magento Admin Panel interface for the Banner Slider module: menu entries, ACL, UI component grids + forms for Sliders and Banners, image upload handling, and system configuration for auto-play interval.

### Deliverables

**Story 001 — Admin Menu & ACL** (Group 1, parallel with 006):
- `etc/adminhtml/menu.xml` — Menu under Content > Banner Slider > Sliders / Banners
- `etc/acl.xml` — `MyCompany_BannerSlider::manage` ACL resource under `Magento_Backend::content`
- `etc/adminhtml/routes.xml` — Admin route `mycompany_bannerslider`

**Story 006 — Auto-play System Config** (Group 1, parallel with 001):
- `etc/adminhtml/system.xml` — Section: mycompany_bannerslider, Group: general, Field: autoplay_interval (text, validate-digits, default 5)
- `etc/config.xml` — Default value `5` for `mycompany_bannerslider/general/autoplay_interval`

**Story 002 — Sliders Admin Grid** (Group 2, parallel with 004):
- `view/adminhtml/ui_component/mycompany_bannerslider_slider_listing.xml` — UI component grid
- `Model/Slider/DataProvider.php` — Grid data provider extending `AbstractDataProvider`
- `Controller/Adminhtml/Slider/Index.php` — Grid page controller
- `Controller/Adminhtml/Slider/MassDelete.php` — Mass delete action
- `Controller/Adminhtml/Slider/MassEnable.php` — Mass status enable
- `Controller/Adminhtml/Slider/MassDisable.php` — Mass status disable

**Story 004 — Banners Admin Grid** (Group 2, parallel with 002):
- `view/adminhtml/ui_component/mycompany_bannerslider_banner_listing.xml` — Grid with Slider column filter
- `Model/Banner/DataProvider.php` — Grid data provider
- `Controller/Adminhtml/Banner/Index.php` — Grid page controller
- `Controller/Adminhtml/Banner/MassDelete.php` — Mass delete
- `Controller/Adminhtml/Banner/MassEnable.php` — Mass enable
- `Controller/Adminhtml/Banner/MassDisable.php` — Mass disable

**Story 003 — Slider Admin Form** (Group 3, parallel with 005):
- `view/adminhtml/ui_component/mycompany_bannerslider_slider_form.xml` — Form with name + status fields
- `Model/Slider/FormDataProvider.php` — Form data provider
- `Controller/Adminhtml/Slider/NewAction.php` — New slider page
- `Controller/Adminhtml/Slider/Edit.php` — Edit slider page
- `Controller/Adminhtml/Slider/Save.php` — Form save handler
- `Controller/Adminhtml/Slider/Delete.php` — Single delete
- `view/adminhtml/layout/mycompany_bannerslider_slider_edit.xml` — Layout XML for form page

**Story 005 — Banner Admin Form + Image Upload** (Group 3, parallel with 003):
- `view/adminhtml/ui_component/mycompany_bannerslider_banner_form.xml` — Form with all fields + image uploader
- `Model/Banner/FormDataProvider.php` — Form data provider with image URL resolution
- `Model/Banner/ImageUploader.php` — Image upload handler (move from tmp, MIME validation)
- `Controller/Adminhtml/Banner/NewAction.php` — New banner page
- `Controller/Adminhtml/Banner/Edit.php` — Edit banner page
- `Controller/Adminhtml/Banner/Save.php` — Form save with image handling
- `Controller/Adminhtml/Banner/Delete.php` — Single delete
- `Controller/Adminhtml/Banner/Upload.php` — AJAX image upload endpoint
- `view/adminhtml/layout/mycompany_bannerslider_banner_edit.xml` — Layout XML

### Dependencies

- `001-slider-data-layer`: SliderRepositoryInterface, BannerRepositoryInterface, SliderInterface, BannerInterface (all complete)
- `Magento_Ui`: UI component framework for grids/forms
- `Magento_Backend`: Admin controllers, menu, ACL
- `Magento_MediaStorage`: Image upload pipeline

### Technical Approach

- **Grid pattern**: UI component XML → `DataProvider` backed by Collection → auto-generates grid
- **Form pattern**: UI component XML → `FormDataProvider` backed by Repository → renders form fields
- **Image upload**: Follow `Magento_Catalog` image uploader pattern. Upload to tmp dir first (`Controller/Upload.php`), then move to permanent path on form save.
- **ACL**: Single resource `MyCompany_BannerSlider::manage` — all admin controllers check `_isAllowed()` against this
- **Mass actions**: Extend `\Magento\Backend\App\Action` with `Filter` + `CollectionFactory` pattern
- **System config**: `system.xml` with validate-digits, `config.xml` default, read via `ScopeConfigInterface`
- **Image storage path**: `pub/media/mycompany/bannerslider/`
- **MIME validation**: Server-side check for `image/jpeg`, `image/png`, `image/gif`, `image/webp`
- All controllers extend `\Magento\Backend\App\Action` with `ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage'`

### Acceptance Criteria

- [ ] Admin can navigate to Content > Banner Slider > Sliders and see the grid
- [ ] Admin can create, edit, delete a Slider via the form
- [ ] Mass enable/disable/delete work on the Sliders grid
- [ ] Admin can navigate to Content > Banner Slider > Banners and see the grid
- [ ] Banner grid can be filtered by Slider column
- [ ] Admin can create, edit, delete a Banner with image upload and preview
- [ ] Image upload validates MIME type server-side (rejects non-images)
- [ ] Image stored at `pub/media/mycompany/bannerslider/`
- [ ] System config field at Stores > Config > MyCompany > Banner Slider saves correctly
- [ ] Default auto-play interval is 5
- [ ] Non-authorized admin role gets 403 (ACL enforced)
