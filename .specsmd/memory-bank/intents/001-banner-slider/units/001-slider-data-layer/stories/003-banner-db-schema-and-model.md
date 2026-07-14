---
id: 003-banner-db-schema-and-model
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: model
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: [001-module-registration, 002-slider-db-schema-and-model]
---

# Story: 003-banner-db-schema-and-model

## User Story

**As a** Magento developer
**I want** a `Banner` entity with a flat DB table, Model, ResourceModel, and Collection
**So that** Banner data (including the FK to Slider) can be persisted and queried via Magento's ORM

## Acceptance Criteria

- [ ] **Given** `bin/magento setup:upgrade` is run, **When** complete, **Then** table `mycompany_bannerslider_banner` exists with columns: `banner_id` (PK auto-increment), `slider_id` (int FK to `mycompany_bannerslider_slider.slider_id` ON DELETE CASCADE), `title` (varchar 255 nullable), `subtitle` (varchar 255 nullable), `image` (varchar 255 NOT NULL), `link_url` (varchar 2048 nullable), `link_target` (varchar 10 default `_self`), `alt_text` (varchar 255 nullable), `sort_order` (int default 0), `status` (smallint default 1), `created_at` (timestamp), `updated_at` (timestamp)
- [ ] **Given** a banner is saved with a valid `slider_id`, **When** the parent slider is deleted, **Then** the banner is also deleted (CASCADE)
- [ ] **Given** a banner collection for slider_id=1, **When** filtered by `status=1` and ordered by `sort_order ASC`, **Then** only active banners in correct order are returned

## Technical Notes

- Schema patch: `Setup/Patch/Schema/CreateBannerTable.php` — must declare dependency on `CreateSliderTable` via `getDependencies()`
- Model: `Model/Banner.php` extending `\Magento\Framework\Model\AbstractModel`
- ResourceModel: `Model/ResourceModel/Banner.php`, main table `mycompany_bannerslider_banner`, ID field `banner_id`
- Collection: `Model/ResourceModel/Banner/Collection.php`
- FK constraint: `slider_id` references `mycompany_bannerslider_slider(slider_id)` ON DELETE CASCADE
- Table engine: InnoDB, charset utf8mb4

## Dependencies

### Requires
- 001-module-registration
- 002-slider-db-schema-and-model (FK dependency)

### Enables
- 005-banner-repository

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| `slider_id` references non-existent slider | DB FK constraint violation on insert |
| Deleting parent slider | All child banners deleted via CASCADE |
| `sort_order` not set | Default 0 applied |
| Banner with no title/subtitle | Nullable fields, empty string or null accepted |

## Out of Scope

- Repository interface (separate story)
- Image file storage (handled by admin-ui unit)
