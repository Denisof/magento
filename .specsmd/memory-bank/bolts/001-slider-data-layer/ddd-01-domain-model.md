---
stage: domain-model
bolt: 001-slider-data-layer
created: 2026-03-06T00:00:00Z
---

## Static Domain Model: Slider Data Layer

---

### Entities

#### Slider

Represents a named, togglable container that groups one or more Banners into a displayable carousel unit.

| Property | PHP Type | Column | Constraints | Notes |
|---|---|---|---|---|
| `id` | `?int` | `slider_id` | PK, AUTO_INCREMENT, UNSIGNED | Null before persistence |
| `name` | `string` | `name` | NOT NULL, VARCHAR(255) | Human-readable label; must not be empty |
| `status` | `int` | `status` | NOT NULL, SMALLINT, DEFAULT 1 | 1 = enabled, 0 = disabled; must be 0 or 1 |
| `created_at` | `?string` | `created_at` | NOT NULL, TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | ISO-8601 string; set once on insert; never updated |
| `updated_at` | `?string` | `updated_at` | NOT NULL, TIMESTAMP, ON UPDATE CURRENT_TIMESTAMP | ISO-8601 string; refreshed by ORM on every save |

**Business Rules — Slider**
- `name` must be a non-empty string of at most 255 characters.
- `status` must be exactly `0` (disabled) or `1` (enabled). Any other value is invalid.
- `created_at` is immutable after initial persist; the application layer must not overwrite it.
- A Slider with `status = 0` must not appear on the storefront.
- Deleting a Slider cascades to all child Banners (enforced at DB level via FK ON DELETE CASCADE).

---

#### Banner

Represents a single visual slide belonging to exactly one Slider. A Banner carries all display content (image, copy, link) and a sort position within its Slider.

| Property | PHP Type | Column | Constraints | Notes |
|---|---|---|---|---|
| `id` | `?int` | `banner_id` | PK, AUTO_INCREMENT, UNSIGNED | Null before persistence |
| `slider_id` | `int` | `slider_id` | NOT NULL, UNSIGNED, FK → `mycompany_bannerslider_slider.slider_id` | Must reference an existing Slider |
| `title` | `string` | `title` | NOT NULL, VARCHAR(255) | Primary headline; must not be empty |
| `subtitle` | `?string` | `subtitle` | NULLABLE, VARCHAR(255) | Optional secondary line |
| `image` | `string` | `image` | NOT NULL, VARCHAR(512) | Relative media path; must not be empty |
| `link_url` | `?string` | `link_url` | NULLABLE, VARCHAR(2048) | Absolute or root-relative URL; null means no link |
| `link_target` | `string` | `link_target` | NOT NULL, VARCHAR(16), DEFAULT `_self` | Must be `_self` or `_blank` |
| `alt_text` | `string` | `alt_text` | NOT NULL, VARCHAR(255) | Accessibility text for `<img alt>`; must not be empty |
| `sort_order` | `int` | `sort_order` | NOT NULL, INT, DEFAULT 0, UNSIGNED | Must be >= 0; lower values render first |
| `status` | `int` | `status` | NOT NULL, SMALLINT, DEFAULT 1 | 1 = enabled, 0 = disabled; must be 0 or 1 |
| `created_at` | `?string` | `created_at` | NOT NULL, TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | ISO-8601 string; set once on insert |
| `updated_at` | `?string` | `updated_at` | NOT NULL, TIMESTAMP, ON UPDATE CURRENT_TIMESTAMP | ISO-8601 string; refreshed on every save |

**Business Rules — Banner**
- `slider_id` must reference an existing, persisted Slider. Orphan banners are not permitted.
- `title` must be a non-empty string of at most 255 characters.
- `image` must be a non-empty string referencing a path inside the Magento media directory.
- `link_target` must be one of the enumerated values `_self` or `_blank`.
- `alt_text` must be a non-empty string (accessibility requirement).
- `sort_order` must be a non-negative integer (>= 0).
- `status` must be exactly `0` or `1`.
- A Banner with `status = 0` must not be returned by `getActiveBySlider()`.
- Banners are ordered ascending by `sort_order` then ascending by `banner_id` when retrieved for display.

---

### Value Objects

No standalone value objects are introduced in this bolt. The following field-level concepts behave as constrained scalars rather than rich value objects; they are documented here to capture invariants.

#### StatusValue
- Wraps `int` with domain values `STATUS_ENABLED = 1` and `STATUS_DISABLED = 0`.
- Enforced via constants on `SliderInterface` and `BannerInterface`.
- Not a separate class in this bolt; modelled as interface constants.

#### LinkTarget
- Allowed values: `'_self'` (default, same tab) and `'_blank'` (new tab).
- Enforced as constants `LINK_TARGET_SELF = '_self'` and `LINK_TARGET_BLANK = '_blank'` on `BannerInterface`.

#### CacheTag
- Pattern: `mycompany_bannerslider_{slider_id}` where `{slider_id}` is the integer Slider identifier.
- Computed at runtime; not persisted.
- Used exclusively for FPC tag-scoped invalidation.

---

### Aggregates

#### Slider Aggregate

```
Aggregate Root: Slider
  └── Banners[]   (child entities, owned by this Slider)
```

**Boundaries**
- `Slider` is the aggregate root. All mutations to Banners that affect the Slider's cache identity (save, delete, status change) must route through the Slider aggregate boundary so that FPC observers receive a consistent event payload carrying the affected `slider_id`.
- A Banner cannot exist outside the boundary of a Slider. A Banner's lifecycle is fully contained within its parent Slider's lifecycle.
- The `SliderRepository` is the sole persistence entry point for the aggregate root.
- The `BannerRepository` is permitted as a secondary persistence entry point for individual Banner operations, but it must always carry a valid `slider_id` and must dispatch events that reference the parent Slider for cache invalidation purposes.

**Invariants within the aggregate**
- All Banners within a Slider share the same `slider_id` FK value.
- Deleting a Slider automatically deletes all its Banners (DB-level CASCADE).
- Saving a Banner (create, update, delete) invalidates the FPC cache for the parent Slider (`mycompany_bannerslider_{slider_id}`).

---

### Domain Events

These events are dispatched via Magento's `Magento\Framework\Event\ManagerInterface`. They are the trigger points consumed by FPC cache-invalidation observers defined in Story 006.

#### `mycompany_bannerslider_slider_save_after`

Fired after a Slider is successfully persisted (both create and update).

| Payload Key | Type | Description |
|---|---|---|
| `slider` | `SliderInterface` | The fully-hydrated Slider entity that was saved |

**Consumer**: FPC observer reads `slider->getId()` to build the tag `mycompany_bannerslider_{id}` and calls `Magento\Framework\App\Cache\TypeListInterface::invalidate()` scoped to that tag.

---

#### `mycompany_bannerslider_slider_delete_before`

Fired before a Slider is deleted, while the entity is still available in memory with its `id` populated.

| Payload Key | Type | Description |
|---|---|---|
| `slider` | `SliderInterface` | The Slider entity about to be deleted |

**Consumer**: FPC observer captures `slider->getId()` before the row is removed and invalidates `mycompany_bannerslider_{id}`.

**Rationale for `_before`**: After deletion the `id` may no longer be retrievable from the database; capturing it before deletion guarantees the tag is available for invalidation.

---

#### `mycompany_bannerslider_banner_save_after`

Fired after a Banner is successfully persisted.

| Payload Key | Type | Description |
|---|---|---|
| `banner` | `BannerInterface` | The fully-hydrated Banner entity that was saved |

**Consumer**: FPC observer reads `banner->getSliderId()` to derive and invalidate the parent Slider's FPC tag.

---

#### `mycompany_bannerslider_banner_delete_before`

Fired before a Banner is deleted.

| Payload Key | Type | Description |
|---|---|---|
| `banner` | `BannerInterface` | The Banner entity about to be deleted |

**Consumer**: FPC observer reads `banner->getSliderId()` and invalidates `mycompany_bannerslider_{slider_id}`.

---

### Domain Services

#### SliderCacheTagProvider

**Responsibility**: Derives the FPC cache tag string for a given Slider identifier. Centralises the tag-naming convention so that both the model layer and observer layer use an identical string.

**Signature**:
```php
public function getTagForSlider(int $sliderId): string;
// Returns: 'mycompany_bannerslider_' . $sliderId
```

**Consumers**: `FpcCacheInvalidationObserver`, `Slider::getIdentities()`, `Banner::getIdentities()`.

---

#### BannerSortOrderNormalizer _(deferred)_

**Responsibility**: Ensures `sort_order` values within a Slider remain non-negative and contiguous when bulk-reordering is performed. Implementation deferred to a future bolt. In this bolt, `sort_order` is validated as >= 0 only at the model level.

---

### Repository Interfaces

All interfaces reside in `MyCompany\BannerSlider\Api\`. Data interfaces reside in `MyCompany\BannerSlider\Api\Data\`. Implementations reside in `MyCompany\BannerSlider\Model\`.

#### `Api/Data/SliderInterface`

```php
interface SliderInterface
{
    public const TABLE_NAME       = 'mycompany_bannerslider_slider';
    public const FIELD_ID         = 'slider_id';
    public const FIELD_NAME       = 'name';
    public const FIELD_STATUS     = 'status';
    public const FIELD_CREATED_AT = 'created_at';
    public const FIELD_UPDATED_AT = 'updated_at';
    public const STATUS_ENABLED   = 1;
    public const STATUS_DISABLED  = 0;

    public function getId(): ?int;
    public function setId(int $id): self;
    public function getName(): string;
    public function setName(string $name): self;
    public function getStatus(): int;
    public function setStatus(int $status): self;
    public function getCreatedAt(): ?string;
    public function setCreatedAt(string $createdAt): self;
    public function getUpdatedAt(): ?string;
    public function setUpdatedAt(string $updatedAt): self;
}
```

#### `Api/Data/SliderSearchResultsInterface`

```php
interface SliderSearchResultsInterface extends \Magento\Framework\Api\SearchResultsInterface
{
    /** @return SliderInterface[] */
    public function getItems(): array;
    /** @param SliderInterface[] $items */
    public function setItems(array $items): self;
}
```

#### `Api/Data/BannerInterface`

```php
interface BannerInterface
{
    public const TABLE_NAME         = 'mycompany_bannerslider_banner';
    public const FIELD_ID           = 'banner_id';
    public const FIELD_SLIDER_ID    = 'slider_id';
    public const FIELD_TITLE        = 'title';
    public const FIELD_SUBTITLE     = 'subtitle';
    public const FIELD_IMAGE        = 'image';
    public const FIELD_LINK_URL     = 'link_url';
    public const FIELD_LINK_TARGET  = 'link_target';
    public const FIELD_ALT_TEXT     = 'alt_text';
    public const FIELD_SORT_ORDER   = 'sort_order';
    public const FIELD_STATUS       = 'status';
    public const FIELD_CREATED_AT   = 'created_at';
    public const FIELD_UPDATED_AT   = 'updated_at';
    public const STATUS_ENABLED     = 1;
    public const STATUS_DISABLED    = 0;
    public const LINK_TARGET_SELF   = '_self';
    public const LINK_TARGET_BLANK  = '_blank';

    public function getId(): ?int;
    public function setId(int $id): self;
    public function getSliderId(): int;
    public function setSliderId(int $sliderId): self;
    public function getTitle(): string;
    public function setTitle(string $title): self;
    public function getSubtitle(): ?string;
    public function setSubtitle(?string $subtitle): self;
    public function getImage(): string;
    public function setImage(string $image): self;
    public function getLinkUrl(): ?string;
    public function setLinkUrl(?string $linkUrl): self;
    public function getLinkTarget(): string;
    public function setLinkTarget(string $linkTarget): self;
    public function getAltText(): string;
    public function setAltText(string $altText): self;
    public function getSortOrder(): int;
    public function setSortOrder(int $sortOrder): self;
    public function getStatus(): int;
    public function setStatus(int $status): self;
    public function getCreatedAt(): ?string;
    public function setCreatedAt(string $createdAt): self;
    public function getUpdatedAt(): ?string;
    public function setUpdatedAt(string $updatedAt): self;
}
```

#### `Api/Data/BannerSearchResultsInterface`

```php
interface BannerSearchResultsInterface extends \Magento\Framework\Api\SearchResultsInterface
{
    /** @return BannerInterface[] */
    public function getItems(): array;
    /** @param BannerInterface[] $items */
    public function setItems(array $items): self;
}
```

#### `Api/SliderRepositoryInterface`

```php
interface SliderRepositoryInterface
{
    /** @throws CouldNotSaveException */
    public function save(SliderInterface $slider): SliderInterface;

    /** @throws NoSuchEntityException */
    public function getById(int $sliderId): SliderInterface;

    public function getList(SearchCriteriaInterface $searchCriteria): SliderSearchResultsInterface;

    /** @throws CouldNotDeleteException */
    public function delete(SliderInterface $slider): bool;

    /** @throws NoSuchEntityException, CouldNotDeleteException */
    public function deleteById(int $sliderId): bool;
}
```

#### `Api/BannerRepositoryInterface`

```php
interface BannerRepositoryInterface
{
    /** @throws CouldNotSaveException */
    public function save(BannerInterface $banner): BannerInterface;

    /** @throws NoSuchEntityException */
    public function getById(int $bannerId): BannerInterface;

    public function getList(SearchCriteriaInterface $searchCriteria): BannerSearchResultsInterface;

    /**
     * Return all enabled Banners for a Slider, ordered by sort_order ASC, banner_id ASC.
     * @return BannerInterface[]
     * @throws NoSuchEntityException When no Slider with the given ID exists.
     */
    public function getActiveBySlider(int $sliderId): array;

    /** @throws CouldNotDeleteException */
    public function delete(BannerInterface $banner): bool;

    /** @throws NoSuchEntityException, CouldNotDeleteException */
    public function deleteById(int $bannerId): bool;
}
```

---

### Ubiquitous Language

| Term | Definition |
|---|---|
| **Slider** | A named, status-controlled container grouping one or more Banners into a single carousel widget. |
| **Banner** | A single visual slide within a Slider. Carries image, headline, subtitle, CTA link, and alt text. |
| **Active Banner** | A Banner with `status = STATUS_ENABLED (1)`. Only active Banners are rendered on the storefront. |
| **Enabled Slider** | A Slider with `status = STATUS_ENABLED (1)`. A disabled Slider suppresses all its Banners. |
| **Aggregate Root** | The Slider entity — controls the lifecycle of its owned Banners. All cache-invalidation events reference the Slider's identity. |
| **CacheTag** | String `mycompany_bannerslider_{slider_id}` used to target FPC entries depending on a specific Slider. |
| **Tag-scoped Invalidation** | Invalidating only FPC entries tagged with a specific Slider's cache tag — not the entire FPC block. |
| **FPC Observer** | Magento event observer listening to Slider/Banner save/delete events, triggering tag-scoped FPC invalidation. |
| **ResourceModel** | Class extending `AbstractDb` handling raw SQL for a single flat table. |
| **Collection** | Class extending `AbstractCollection` providing filtered, paginated access to multiple entity rows. |
| **Repository** | Implementation of `*RepositoryInterface` abstracting persistence from the service layer. |
| **SearchCriteria** | `SearchCriteriaInterface` object encoding filter groups, sort orders, page size, and current page. |
| **Service Contract** | Interface in `Api/` or `Api/Data/` defining a stable public API; implementations may change freely. |
| **sort_order** | Non-negative integer determining Banner display sequence within a Slider. Lower values appear first. |
| **link_target** | Attribute controlling how Banner CTA opens: `_self` (same tab) or `_blank` (new tab). |
| **Cascade Delete** | DB-level `ON DELETE CASCADE` ensuring Banner rows are removed when their parent Slider is deleted. |
| **Domain Event** | Named occurrence dispatched via `EventManagerInterface` when a significant state change happens. |
| **getIdentities()** | Method returning FPC cache tags for a model, used by Magento's HTTP cache layer. |
| **Flat Table** | Relational DB table with fixed, predetermined columns — used exclusively here for performance over EAV. |
