---
id: 001-admin-menu-and-acl
unit: 002-slider-admin-ui
intent: 001-banner-slider
story_type: admin-ui
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 002-slider-admin-ui
implemented: false
depends_on: []
---

# Story: 001-admin-menu-and-acl

## User Story

**As a** Magento admin
**I want** Banner Slider menu entries in the Admin Panel and proper ACL resources
**So that** I can navigate to slider and banner management and access is controlled by role permissions

## Acceptance Criteria

- [ ] **Given** I am logged into Magento Admin with full permissions, **When** I open the Content menu, **Then** I see a "Banner Slider" sub-menu with "Sliders" and "Banners" items
- [ ] **Given** I click "Sliders" in the menu, **When** the page loads, **Then** I am taken to the Sliders grid (`admin/bannerslider/slider/index`)
- [ ] **Given** I click "Banners" in the menu, **When** the page loads, **Then** I am taken to the Banners grid (`admin/bannerslider/banner/index`)
- [ ] **Given** an admin role without `MyCompany_BannerSlider::manage` ACL, **When** the user tries to access the grids, **Then** they receive a 403 Access Denied page
- [ ] **Given** the ACL tree in System > Permissions > User Roles, **When** viewing available resources, **Then** `MyCompany > Banner Slider > Manage` appears as a selectable resource

## Technical Notes

- `etc/adminhtml/menu.xml` — add under `Magento_Backend::content` parent
- `etc/acl.xml` — define `MyCompany_BannerSlider::manage` under `Magento_Backend::admin`
- Admin controllers must call `$this->_isAllowed()` returning `MyCompany_BannerSlider::manage`
- URL structure: `admin/bannerslider/slider/index`, `admin/bannerslider/banner/index`
- Router: `etc/adminhtml/routes.xml` with `frontName="bannerslider"`

## Dependencies

### Requires
- None (can be built independently)

### Enables
- 002-sliders-admin-grid
- 004-banners-admin-grid

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Admin has no roles assigned | Access denied to all Banner Slider pages |
| Menu item clicked while session expired | Redirected to admin login |

## Out of Scope

- Granular per-action ACL (single resource covers all Banner Slider admin actions for MVP)
