---
intent: 001-banner-slider
phase: inception
status: complete
created: 2026-03-06T00:00:00Z
updated: 2026-03-06T00:00:00Z
---

# System Context: Banner Slider

## Actors

- **Admin User** (Human): Magento backend administrator. Manages sliders and banners via the Admin Panel. Creates, edits, enables/disables, and deletes banner content.
- **Customer / Visitor** (Human): Storefront user who views the rendered banner slider on CMS pages. No direct interaction with the module beyond passive viewing and clicking banner links.
- **Magento Framework** (System): Provides the module's runtime — DI container, event system, FPC, layout XML, widget framework, media uploader.
- **Magento Cron** (System): Not directly used by this module, but FPC invalidation may interact with scheduled cache warmers.

## External Systems

None. This module is fully self-contained within Magento. No third-party API integrations, no external services.

| System | Direction | Data Exchanged | Protocol |
|--------|-----------|----------------|----------|
| Magento Admin Panel | Inbound | Slider/Banner CRUD, image uploads | HTTP/Form POST |
| Magento FPC (Redis) | Outbound | Cached HTML blocks per Slider ID | Magento Cache API |
| Magento Media Storage | Outbound | Banner image files | File system (`pub/media/`) |
| Hyva Storefront | Outbound | Rendered HTML + Alpine.js component | Magento Block/Template |

## Data Flows

### Inbound (to module)

- Admin creates/edits a **Slider** (name, status) → saved to `mycompany_bannerslider_slider` table
- Admin creates/edits a **Banner** (title, subtitle, image, link, sort_order, status, slider_id) → saved to `mycompany_bannerslider_banner` table
- Admin uploads a banner image → stored at `pub/media/mycompany/bannerslider/{filename}`
- Layout XML or Widget config supplies `slider_id` to Block class on storefront request

### Outbound (from module)

- Block class loads enabled banners for requested Slider ID from repository
- HTML rendered with Alpine.js slider component, banner images, text overlays, navigation
- Cache tags (`mycompany_bannerslider_{slider_id}`) emitted with block response for FPC
- On admin save/delete: cache tag invalidation signal sent to FPC type list

## Context Diagram

```mermaid
C4Context
    title System Context - Banner Slider (MyCompany_BannerSlider)

    Person(admin, "Admin User", "Manages sliders and banners via Magento Admin")
    Person(customer, "Customer / Visitor", "Views banner slider on storefront")

    System(bannerSlider, "MyCompany_BannerSlider", "Magento 2 module providing banner slider with admin UI and Hyva frontend component")

    System_Ext(magento, "Magento Platform", "DI, Events, FPC, Layout XML, Widget Framework, Media Uploader")
    System_Ext(redis, "Redis (FPC db 2)", "Full-page cache store")
    System_Ext(mysql, "MySQL 8.0", "Persistent storage for slider and banner data")
    System_Ext(hyva, "Hyva Theme", "Alpine.js + Tailwind CSS frontend")

    Rel(admin, bannerSlider, "Creates/edits sliders and banners", "Admin UI")
    Rel(customer, bannerSlider, "Views rendered slider", "HTTP / Storefront")
    Rel(bannerSlider, mysql, "Reads/writes slider and banner data", "Magento ORM")
    Rel(bannerSlider, redis, "Invalidates FPC cache tags", "Magento Cache API")
    Rel(bannerSlider, hyva, "Renders Alpine.js slider component", "Block / Template")
    Rel(magento, bannerSlider, "Provides DI, events, layout, widgets", "Framework")
```

## Boundary Decisions

- **In boundary**: Slider entity, Banner entity, Admin UI, Alpine.js storefront component, FPC integration, Widget
- **Out of boundary**: Image CDN delivery (handled by Magento/server), Email/marketing integration, Third-party sliders
- **Not in scope for MVP**: Multi-store banner scoping, video banners, date scheduling

## Risks & Constraints

| Risk | Likelihood | Mitigation |
|------|-----------|------------|
| Hyva child theme not active | Low | Verify before construction phase |
| FPC disabled in dev environment | Medium | Redis db 2 must be configured in Warden |
| Admin ACL misconfiguration blocks access | Low | Define ACL resource before grid/form |
