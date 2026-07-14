---
id: 002-slider-db-schema-and-model
unit: 001-slider-data-layer
intent: 001-banner-slider
story_type: model
status: draft
priority: must
created: 2026-03-06T00:00:00Z
assigned_bolt: 001-slider-data-layer
implemented: false
depends_on: [001-module-registration]
---

# Story: 002-slider-db-schema-and-model

## User Story

**As a** Magento developer
**I want** a `Slider` entity with a flat DB table, Model, ResourceModel, and Collection
**So that** Slider data can be persisted and retrieved using Magento's ORM layer

## Acceptance Criteria

- [ ] **Given** `bin/magento setup:upgrade` is run, **When** complete, **Then** table `mycompany_bannerslider_slider` exists with columns: `slider_id` (PK auto-increment), `name` (varchar 255 NOT NULL), `status` (smallint default 1), `created_at` (timestamp), `updated_at` (timestamp)
- [ ] **Given** the table exists, **When** `$sliderModel->load($id)` is called, **Then** the correct slider record is returned
- [ ] **Given** a slider model, **When** `$sliderModel->save()` is called, **Then** the record is inserted or updated in the DB
- [ ] **Given** a slider collection, **When** `->addFieldToFilter('status', 1)->load()` is called, **Then** only enabled sliders are returned

## Technical Notes

- Schema patch: `Setup/Patch/Schema/CreateSliderTable.php` implementing `\Magento\Framework\Setup\Patch\SchemaPatchInterface`
- Model: `Model/Slider.php` extending `\Magento\Framework\Model\AbstractModel`, `_init('MyCompany\BannerSlider\Model\ResourceModel\Slider')`
- ResourceModel: `Model/ResourceModel/Slider.php` extending `\Magento\Framework\Model\ResourceModel\Db\AbstractDb`, main table `mycompany_bannerslider_slider`, ID field `slider_id`
- Collection: `Model/ResourceModel/Slider/Collection.php` extending `\Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection`
- Table engine: InnoDB, charset utf8mb4

## Dependencies

### Requires
- 001-module-registration

### Enables
- 004-slider-repository
- 002-slider-admin-ui stories (grid/form data source)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Table already exists on re-upgrade | Schema patch is idempotent (check applied patches) |
| Slider name is empty string | DB constraint or model validation rejects it |
| Load non-existent slider ID | Returns empty model (no exception from load) |

## Out of Scope

- Repository interface (separate story)
- Admin UI data provider
