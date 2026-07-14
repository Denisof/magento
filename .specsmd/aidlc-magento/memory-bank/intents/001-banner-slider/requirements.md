---
intent: 001-banner-slider
phase: inception
status: inception-complete
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# Requirements: Banner Slider

## Intent Overview

A custom Magento 2 module (`MyCompany_BannerSlider`) providing a banner/hero slider component for the Hyva theme. Store admins manage **Sliders** (groups) and their **Banners** via a full Magento Admin UI. Multiple slider instances can be placed on a single page — each widget targets a specific Slider group. Banners are rendered as an Alpine.js-powered slider with optional text overlay. Blocks are FPC-cached and cache is invalidated when slider or banner data changes.

## Business Goals

| Goal | Success Metric | Priority |
|------|----------------|----------|
| Enable marketing to manage promotional banners without developer help | Admin can create/edit/delete sliders and banners independently | Must |
| Display banners on storefront with smooth auto-play transitions | Slider auto-plays on load, correct on Hyva pages | Must |
| Support multiple independent slider instances per page | Two widgets on same page show different banner sets | Must |
| Support mobile and desktop viewports | Slider is fully responsive at all breakpoints | Must |
| Deliver cached performance with correct invalidation | Banners served from FPC; cache clears on admin save | Must |

---

## Functional Requirements

### FR-1: Slider Management (Admin)
- **Description**: Admin users manage Sliders (groups) via a grid under Content > Banner Slider > Sliders
- **Acceptance Criteria**:
  - Admin grid lists all sliders with columns: ID, Name, Status, Auto-play Interval, Created At
  - Admin can create a slider with: Name, Status (enabled/disabled)
  - Admin can edit and delete sliders
  - Deleting a slider also deletes its associated banners (cascade)
  - Mass enable/disable/delete actions available
- **Priority**: Must

### FR-2: Banner Management (Admin)
- **Description**: Admin users manage Banners within a Slider via a grid under Content > Banner Slider > Banners
- **Acceptance Criteria**:
  - Admin grid lists all banners with columns: ID, Title, Slider (name), Status, Sort Order, Created At
  - Admin can create a banner with: Slider (select), Title, Subtitle (optional), Image (upload), Link URL (optional), Link Target (_self/_blank), Alt Text, Sort Order, Status
  - Admin can edit and delete banners (single and mass)
  - Mass enable/disable/delete actions available
  - Admin can filter banner grid by Slider
- **Priority**: Must

### FR-3: Banner Image Upload
- **Description**: Banner images uploaded via Magento's native media uploader in the banner admin form
- **Acceptance Criteria**:
  - Accepts JPG, PNG, WebP formats; server-side MIME validation enforced
  - Uploaded images stored in `pub/media/mycompany/bannerslider/`
  - Image preview shown in form after upload
  - Max file size: 5MB
- **Priority**: Must

### FR-4: Text Overlay Support
- **Description**: Each banner optionally displays a title and subtitle text overlaid on the image
- **Acceptance Criteria**:
  - If Title is set, it renders as an overlay on the banner image
  - If Subtitle is set, it renders below the title in the overlay
  - If neither Title nor Subtitle is set, no overlay element is rendered (image-only display)
  - Overlay text is escaped for XSS safety
  - Overlay styling uses Tailwind CSS classes (semi-transparent background, centered or bottom-aligned)
- **Priority**: Must

### FR-5: Storefront Slider Component (Hyva / Alpine.js)
- **Description**: Active banners for a given Slider group are rendered as an Alpine.js slider
- **Acceptance Criteria**:
  - Displays all enabled banners for the targeted Slider, in ascending sort order
  - Auto-play is always enabled; interval uses value from Stores > Configuration
  - Previous/Next navigation arrows displayed on desktop; hidden on mobile (touch/swipe only)
  - Dot/indicator navigation displayed
  - Smooth CSS transition between slides — no jQuery, no RequireJS
  - Banner image links to configured URL when set (opens in configured target)
  - Alt text applied to banner images
  - If a Slider has no active banners, block renders empty without breaking layout
- **Priority**: Must

### FR-6: Multiple Slider Instances Per Page
- **Description**: Multiple slider widget instances can coexist on a single page, each targeting a different Slider group
- **Acceptance Criteria**:
  - Each Alpine.js component instance is scoped independently (no shared state between instances)
  - Two sliders on the same page operate independently (separate auto-play timers, navigation)
  - Widget configuration allows selecting which Slider group to display
- **Priority**: Must

### FR-7: Widget & Layout XML Integration
- **Description**: Banner Slider is available as a Magento widget and as a layout XML block
- **Acceptance Criteria**:
  - Widget type "Banner Slider" appears in CMS widget insertion dialog
  - Widget has a configuration parameter: Slider (dropdown/select of active sliders)
  - Widget renders correctly on any CMS page or block where inserted
  - Block can also be placed via layout XML with `slider_id` argument
- **Priority**: Must

### FR-8: Auto-play Configuration
- **Description**: Auto-play interval is configurable site-wide via Stores > Configuration
- **Acceptance Criteria**:
  - Config path: Stores > Configuration > MyCompany > Banner Slider > Auto-play Interval (seconds)
  - Default value: 5 seconds
  - Value is passed to Alpine.js component via block argument
  - Changing the config value and flushing cache updates all sliders
- **Priority**: Must

### FR-9: Full-Page Cache Integration
- **Description**: Slider blocks are FPC-cached and cache is invalidated when banner or slider data changes
- **Acceptance Criteria**:
  - Slider block is cached with Magento FPC using a unique cache tag per Slider ID (e.g., `mycompany_bannerslider_{id}`)
  - Saving or deleting a Banner triggers cache invalidation for the parent Slider's tag
  - Saving or deleting a Slider triggers cache invalidation for that Slider's tag
  - Cache invalidation uses Magento's `\Magento\Framework\App\Cache\TypeListInterface`
  - FPC invalidation does not flush entire cache — only affected slider tags
- **Priority**: Must

### FR-10: Sort Order & Status
- **Description**: Only enabled banners are shown on the storefront, in ascending sort order
- **Acceptance Criteria**:
  - Disabled banners excluded from storefront output
  - Banners ordered by `sort_order` ASC
  - Sort order editable in admin banner form
- **Priority**: Must

---

## Non-Functional Requirements

### Performance
| Requirement | Metric | Target |
|-------------|--------|--------|
| Slider block (cached) | Time added to page load | ~0ms (served from FPC) |
| Slider block (cache miss) | Block render time | < 100ms |
| Admin grid load | Page load for up to 100 banners | < 2s |

### Scalability
| Requirement | Metric | Target |
|-------------|--------|--------|
| Banner count per slider | Records | Up to 20 banners per slider without degradation |
| Concurrent page loads | Cache hit rate | > 95% under normal traffic (FPC) |

### Security
| Requirement | Standard | Notes |
|-------------|----------|-------|
| Admin ACL | Magento RBAC | `MyCompany_BannerSlider::manage` ACL resource required |
| Output escaping | Magento escaper | All text fields escaped via `$escaper->escapeHtml()` / `escapeUrl()` in templates |
| Image upload | MIME validation | Server-side MIME type check; no executable file types permitted |

### Reliability
| Requirement | Metric | Target |
|-------------|--------|--------|
| Empty state | No active banners | Block renders empty, no JS errors, no layout breakage |
| Cache invalidation | Correctness | Storefront reflects admin changes after next page load post-invalidation |

---

## Constraints

### Technical Constraints
- Module namespace: `MyCompany_BannerSlider` (vendor: `MyCompany`, module: `BannerSlider`)
- Frontend: Alpine.js only — no jQuery, no RequireJS, no third-party slider libraries
- Styling: Tailwind CSS utility classes (Hyva theme)
- Compatible with Magento 2.4.7, PHP 8.3
- No `<preference>` rewrites of Hyva core templates
- Each Alpine.js slider component must be self-contained (scoped state, no global variables)

### Business Constraints
- Auto-play always enabled (no per-slider toggle for MVP)
- No video banner support for MVP (images only)
- No date/time scheduling for MVP (status only)

---

## Assumptions

| Assumption | Risk if Invalid | Mitigation |
|------------|-----------------|------------|
| Hyva child theme is active and functional | Module frontend templates won't render | Verify before construction |
| FPC is enabled in the environment (Redis db 2) | Cache invalidation logic untestable | Confirm Warden Redis config |
| Single store view scope for MVP (no multi-store per-slider config) | Multi-store projects need scoped banners | Capture as future enhancement |

---

## Open Questions

| Question | Owner | Due Date | Resolution |
|----------|-------|----------|------------|
| Should banners support video (MP4) in addition to images? | Product | Before construction | Out of scope for MVP |
| Multi-store view banner scoping needed? | Product | Before construction | Out of scope for MVP |
