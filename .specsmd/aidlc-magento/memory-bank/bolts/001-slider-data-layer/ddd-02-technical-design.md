---
stage: technical-design
bolt: 001-slider-data-layer
created: 2026-03-06T00:00:00Z
---

# DDD-02 Technical Design — `001-slider-data-layer`

Module: `MyCompany_BannerSlider`
PHP: 8.3 | Magento: 2.4.7 Open Source | MySQL: 8.0

---

## 1. Architecture Pattern

### Chosen Pattern: Magento Layered Architecture + Repository Pattern

The module follows Magento's native layered architecture, which separates concerns across four well-defined layers: Service Contract, Domain/Model, Infrastructure, and Event. This is the mandated enterprise pattern for Magento 2 modules.

**Justification for Repository Pattern:**

- The `SliderRepositoryInterface` and `BannerRepositoryInterface` service contracts decouple consumers from persistence mechanics, enabling future substitution of the infrastructure layer without breaking client code.
- Repositories encapsulate all `ResourceModel` I/O, keeping `Model` classes free of query logic and `Controller`/`Block` classes free of persistence concerns.
- `SearchCriteriaInterface` + `CollectionProcessorInterface` provides a uniform, framework-standard filtering/sorting/pagination API for both REST and GraphQL consumers.
- The pattern is required for Magento's Web API (`webapi.xml`) auto-binding and is enforced by Magento's MFTF and static analysis tooling.

**Magento ORM Stack Used:**

| Layer | Base Class | Role |
|---|---|---|
| Model | `Magento\Framework\Model\AbstractModel` | Entity identity, cache tags, event dispatch |
| ResourceModel | `Magento\Framework\Model\ResourceModel\Db\AbstractDb` | Single-table CRUD via `_getConnection()` |
| Collection | `Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection` | Filtered/sorted sets, `addFieldToFilter` |

The flat-table strategy (no EAV) is appropriate here because Slider and Banner attributes are fully known at design time, do not require runtime attribute extension, and benefit from simpler, faster SQL joins and ORDER BY operations.

---

## 2. Layer Structure

### Service Contract Layer — `Api/` and `Api/Data/`

Contains only PHP interfaces. No concrete implementations. These are the public API surface of the module.

```
Api/
├── Data/
│   ├── SliderInterface.php              — Field constants + getters/setters for Slider entity
│   ├── BannerInterface.php              — Field constants + getters/setters for Banner entity
│   ├── SliderSearchResultsInterface.php — Extends SearchResultsInterface, typed getItems(): array
│   └── BannerSearchResultsInterface.php — Extends SearchResultsInterface, typed getItems(): array
├── SliderRepositoryInterface.php        — save, getById, getList, delete, deleteById
└── BannerRepositoryInterface.php        — save, getById, getList, getActiveBySlider, delete, deleteById
```

These interfaces are registered as `<preference>` targets in `etc/di.xml`. No business logic lives here.

### Domain/Model Layer — `Model/`

Contains `AbstractModel` subclasses. Each model declares its event prefix (for `_eventPrefix`) and its resource model linkage in `_construct()`. Cache tag generation is delegated to `SliderCacheTagProvider`.

```
Model/
├── Slider.php                           — AbstractModel, getIdentities() via SliderCacheTagProvider
├── Banner.php                           — AbstractModel, getIdentities() resolves parent Slider tag
├── SliderRepository.php                 — Implements SliderRepositoryInterface
├── BannerRepository.php                 — Implements BannerRepositoryInterface
└── Service/
    └── SliderCacheTagProvider.php       — Domain service, pure tag computation
```

### Infrastructure Layer — `Model/ResourceModel/` and `Setup/Patch/Schema/`

Contains `AbstractDb` subclasses and `SchemaInterface` data patches. These are the only classes that interact with the database directly.

```
Model/ResourceModel/
├── Slider.php                           — AbstractDb, table: mycompany_bannerslider_slider, PK: slider_id
├── Banner.php                           — AbstractDb, table: mycompany_bannerslider_banner, PK: banner_id
├── Slider/
│   └── Collection.php                   — AbstractCollection for Slider
└── Banner/
    └── Collection.php                   — AbstractCollection for Banner, addSliderFilter()

Setup/Patch/Schema/
├── CreateSliderTable.php                — SchemaSetupInterface::createTable for slider
└── CreateBannerTable.php                — SchemaSetupInterface::createTable for banner + FK
```

### Event Layer — `Observer/` and `etc/events.xml`

All four domain events are dispatched inside the Repository methods. Observers are registered globally so they fire for both frontend and adminhtml contexts.

```
Observer/
├── InvalidateCacheOnSliderSave.php      — observes mycompany_bannerslider_slider_save_after
├── InvalidateCacheOnSliderDelete.php    — observes mycompany_bannerslider_slider_delete_before
├── InvalidateCacheOnBannerSave.php      — observes mycompany_bannerslider_banner_save_after
└── InvalidateCacheOnBannerDelete.php    — observes mycompany_bannerslider_banner_delete_before
```

Each observer calls `TypeListInterface::invalidate()` with the slider-scoped tag only. No full-cache flush is ever performed.

### DI Configuration — `etc/di.xml`

Maps all `Api/` interfaces to their `Model/` implementations via `<preference>`. Configures `CollectionProcessorInterface` injection for both repositories.

---

## 3. Complete File Structure

```
app/code/MyCompany/BannerSlider/
├── registration.php
├── composer.json
├── etc/
│   ├── module.xml
│   ├── di.xml
│   └── events.xml
├── Api/
│   ├── Data/
│   │   ├── SliderInterface.php
│   │   ├── BannerInterface.php
│   │   ├── SliderSearchResultsInterface.php
│   │   └── BannerSearchResultsInterface.php
│   ├── SliderRepositoryInterface.php
│   └── BannerRepositoryInterface.php
├── Model/
│   ├── Slider.php
│   ├── Banner.php
│   ├── SliderRepository.php
│   ├── BannerRepository.php
│   ├── Service/
│   │   └── SliderCacheTagProvider.php
│   └── ResourceModel/
│       ├── Slider.php
│       ├── Banner.php
│       ├── Slider/
│       │   └── Collection.php
│       └── Banner/
│           └── Collection.php
├── Setup/
│   └── Patch/
│       └── Schema/
│           ├── CreateSliderTable.php
│           └── CreateBannerTable.php
├── Observer/
│   ├── InvalidateCacheOnSliderSave.php
│   ├── InvalidateCacheOnSliderDelete.php
│   ├── InvalidateCacheOnBannerSave.php
│   └── InvalidateCacheOnBannerDelete.php
└── Test/
    └── Unit/
        ├── Model/
        │   ├── SliderRepositoryTest.php
        │   ├── BannerRepositoryTest.php
        │   └── Service/
        │       └── SliderCacheTagProviderTest.php
        └── Observer/
            ├── InvalidateCacheOnSliderSaveTest.php
            ├── InvalidateCacheOnSliderDeleteTest.php
            ├── InvalidateCacheOnBannerSaveTest.php
            └── InvalidateCacheOnBannerDeleteTest.php
```

**Total files: 31**

Story-to-file mapping:

| Story | Files |
|---|---|
| S1: Module Registration | `registration.php`, `composer.json`, `etc/module.xml` |
| S2: Slider DB + Model | `Setup/Patch/Schema/CreateSliderTable.php`, `Model/Slider.php`, `Model/ResourceModel/Slider.php`, `Model/ResourceModel/Slider/Collection.php`, `Api/Data/SliderInterface.php`, `Api/Data/SliderSearchResultsInterface.php` |
| S3: Banner DB + Model | `Setup/Patch/Schema/CreateBannerTable.php`, `Model/Banner.php`, `Model/ResourceModel/Banner.php`, `Model/ResourceModel/Banner/Collection.php`, `Api/Data/BannerInterface.php`, `Api/Data/BannerSearchResultsInterface.php` |
| S4: SliderRepository | `Api/SliderRepositoryInterface.php`, `Model/SliderRepository.php`, `Model/Service/SliderCacheTagProvider.php` |
| S5: BannerRepository | `Api/BannerRepositoryInterface.php`, `Model/BannerRepository.php` |
| S6: FPC Cache Invalidation | `Observer/InvalidateCacheOnSliderSave.php`, `Observer/InvalidateCacheOnSliderDelete.php`, `Observer/InvalidateCacheOnBannerSave.php`, `Observer/InvalidateCacheOnBannerDelete.php`, `etc/events.xml`, `etc/di.xml` |

---

## 4. DB Schema Design

Schema patches implement `\Magento\Framework\Setup\Patch\SchemaPatchInterface`. They run once and are recorded in the `patch_list` table. `db_schema.xml` is NOT used here because the project targets granular patch-based migrations that allow rollback and explicit dependency ordering.

### 4.1 CreateSliderTable

**File**: `app/code/MyCompany/BannerSlider/Setup/Patch/Schema/CreateSliderTable.php`
**Class**: `MyCompany\BannerSlider\Setup\Patch\Schema\CreateSliderTable`
**Implements**: `SchemaPatchInterface`

`getDependencies()`: returns `[]` — no prior schema patches required.

`getAliases()`: returns `[]` — no legacy patch names.

`apply()` design:

```
Table: mycompany_bannerslider_slider

Columns:
  slider_id    UNSIGNED INT   NOT NULL AUTO_INCREMENT   PK
  name         VARCHAR(255)   NOT NULL
  status       SMALLINT       NOT NULL   DEFAULT 1
  created_at   TIMESTAMP      NOT NULL   DEFAULT CURRENT_TIMESTAMP
  updated_at   TIMESTAMP      NOT NULL   DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP

Indexes:
  PRIMARY KEY (slider_id)
  INDEX IDX_MYCOMPANY_BANNERSLIDER_SLIDER_STATUS (status)
    — supports filtering by active sliders without full-table scan

Engine: InnoDB
Charset: utf8mb4
```

`SchemaSetupInterface` usage:
- `$setup->startSetup()`
- `$setup->getConnection()->newTable($setup->getTable('mycompany_bannerslider_slider'))`
- Add each column via `->addColumn()`
- Add index via `->addIndex($setup->getIdxName(...), ['status'])`
- `$setup->getConnection()->createTable($table)`
- `$setup->endSetup()`

### 4.2 CreateBannerTable

**File**: `app/code/MyCompany/BannerSlider/Setup/Patch/Schema/CreateBannerTable.php`
**Class**: `MyCompany\BannerSlider\Setup\Patch\Schema\CreateBannerTable`
**Implements**: `SchemaPatchInterface`

`getDependencies()`: returns `[CreateSliderTable::class]` — slider table must exist before FK can be created.

`getAliases()`: returns `[]`.

`apply()` design:

```
Table: mycompany_bannerslider_banner

Columns:
  banner_id    UNSIGNED INT    NOT NULL AUTO_INCREMENT   PK
  slider_id    UNSIGNED INT    NOT NULL                  FK → mycompany_bannerslider_slider.slider_id
  title        VARCHAR(255)    NOT NULL
  subtitle     VARCHAR(255)    NULL      DEFAULT NULL
  image        VARCHAR(512)    NOT NULL
  link_url     VARCHAR(2048)   NULL      DEFAULT NULL
  link_target  VARCHAR(16)     NOT NULL  DEFAULT '_self'
  alt_text     VARCHAR(255)    NOT NULL
  sort_order   UNSIGNED INT    NOT NULL  DEFAULT 0
  status       SMALLINT        NOT NULL  DEFAULT 1
  created_at   TIMESTAMP       NOT NULL  DEFAULT CURRENT_TIMESTAMP
  updated_at   TIMESTAMP       NOT NULL  DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP

Indexes:
  PRIMARY KEY (banner_id)
  INDEX IDX_MYCOMPANY_BANNERSLIDER_BANNER_SLIDER_ID (slider_id)
    — supports FK lookups and getActiveBySlider queries
  INDEX IDX_MYCOMPANY_BANNERSLIDER_BANNER_STATUS_SORT (status, sort_order)
    — composite index for the getActiveBySlider WHERE status=1 ORDER BY sort_order query

Foreign Key:
  FK_MYCOMPANY_BANNERSLIDER_BANNER_SLIDER_ID
  mycompany_bannerslider_banner.slider_id → mycompany_bannerslider_slider.slider_id
  ON DELETE CASCADE
  ON UPDATE NO ACTION
```

FK creation via:
```
$table->addForeignKey(
    $setup->getFkName(
        'mycompany_bannerslider_banner',
        'slider_id',
        'mycompany_bannerslider_slider',
        'slider_id'
    ),
    'slider_id',
    $setup->getTable('mycompany_bannerslider_slider'),
    'slider_id',
    \Magento\Framework\DB\Ddl\Table::ACTION_CASCADE
)
```

The `ACTION_CASCADE` constant maps to `ON DELETE CASCADE`. This removes the need for any application-level cascade logic in the repository layer.

---

## 5. Model / ResourceModel / Collection Design

### 5.1 Slider Model

**File**: `app/code/MyCompany/BannerSlider/Model/Slider.php`
**Class**: `MyCompany\BannerSlider\Model\Slider`
**Extends**: `Magento\Framework\Model\AbstractModel`
**Implements**: `MyCompany\BannerSlider\Api\Data\SliderInterface`, `Magento\Framework\DataObject\IdentityInterface`

Design details:

- `protected $_eventPrefix = 'mycompany_bannerslider_slider'` — used by AbstractModel to dispatch `{prefix}_load_after`, `{prefix}_save_before`, etc.
- `protected $_eventObject = 'slider'` — key under which the model is placed in event data.
- `_construct()`: calls `$this->_init(\MyCompany\BannerSlider\Model\ResourceModel\Slider::class)`
- Constructor: accepts `SliderCacheTagProvider $cacheTagProvider` as an additional dependency alongside the standard AbstractModel constructor arguments. The `SliderCacheTagProvider` is stored as a private property.
- `getIdentities(): array`: returns `[$this->cacheTagProvider->getTagForSlider((int)$this->getId())]`. Returns empty array if `getId()` is null/zero (unsaved entity).
- All getter/setter methods from `SliderInterface` delegate to `$this->getData()` / `$this->setData()` using the interface constants as keys.

### 5.2 Slider ResourceModel

**File**: `app/code/MyCompany/BannerSlider/Model/ResourceModel/Slider.php`
**Class**: `MyCompany\BannerSlider\Model\ResourceModel\Slider`
**Extends**: `Magento\Framework\Model\ResourceModel\Db\AbstractDb`

Design details:

- `_construct()`: calls `$this->_init('mycompany_bannerslider_slider', 'slider_id')`
- No additional methods required at this stage. CRUD is entirely inherited from `AbstractDb`.

### 5.3 Slider Collection

**File**: `app/code/MyCompany/BannerSlider/Model/ResourceModel/Slider/Collection.php`
**Class**: `MyCompany\BannerSlider\Model\ResourceModel\Slider\Collection`
**Extends**: `Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection`

Design details:

- `_construct()`: calls `$this->_init(\MyCompany\BannerSlider\Model\Slider::class, \MyCompany\BannerSlider\Model\ResourceModel\Slider::class)`
- No custom `_initSelect()` override needed — default SELECT * FROM table is sufficient for Slider.

### 5.4 Banner Model

**File**: `app/code/MyCompany/BannerSlider/Model/Banner.php`
**Class**: `MyCompany\BannerSlider\Model\Banner`
**Extends**: `Magento\Framework\Model\AbstractModel`
**Implements**: `MyCompany\BannerSlider\Api\Data\BannerInterface`, `Magento\Framework\DataObject\IdentityInterface`

Design details:

- `protected $_eventPrefix = 'mycompany_bannerslider_banner'`
- `protected $_eventObject = 'banner'`
- `_construct()`: calls `$this->_init(\MyCompany\BannerSlider\Model\ResourceModel\Banner::class)`
- Constructor: accepts `SliderCacheTagProvider $cacheTagProvider` as additional dependency.
- `getIdentities(): array`: Banner belongs to a Slider, so its cache identity is the parent Slider's tag. Returns `[$this->cacheTagProvider->getTagForSlider((int)$this->getSliderId())]`. Returns `[]` if `getSliderId()` is null/zero.
- Rationale: Invalidating the parent Slider's cache tag will cause all Slider-related FPC entries (which contain banners) to be invalidated. Banner does not have its own separate cache tag because banners are never rendered independently of their Slider in this module.
- All getter/setter methods from `BannerInterface` delegate to `getData()` / `setData()`.

### 5.5 Banner ResourceModel

**File**: `app/code/MyCompany/BannerSlider/Model/ResourceModel/Banner.php`
**Class**: `MyCompany\BannerSlider\Model\ResourceModel\Banner`
**Extends**: `Magento\Framework\Model\ResourceModel\Db\AbstractDb`

Design details:

- `_construct()`: calls `$this->_init('mycompany_bannerslider_banner', 'banner_id')`

### 5.6 Banner Collection

**File**: `app/code/MyCompany/BannerSlider/Model/ResourceModel/Banner/Collection.php`
**Class**: `MyCompany\BannerSlider\Model\ResourceModel\Banner\Collection`
**Extends**: `Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection`

Design details:

- `_construct()`: calls `$this->_init(\MyCompany\BannerSlider\Model\Banner::class, \MyCompany\BannerSlider\Model\ResourceModel\Banner::class)`
- `addSliderFilter(int $sliderId): static`: convenience method that calls `$this->addFieldToFilter('slider_id', $sliderId)` and returns `$this`. Used by `BannerRepository::getActiveBySlider()`.
- `addActiveFilter(): static`: calls `$this->addFieldToFilter('status', BannerInterface::STATUS_ENABLED)` and returns `$this`. Used in conjunction with `addSliderFilter`.
- No `_initSelect()` override required. The default SELECT covers all columns needed.

---

## 6. Repository Implementation Design

### 6.1 SliderRepository

**File**: `app/code/MyCompany/BannerSlider/Model/SliderRepository.php`
**Class**: `MyCompany\BannerSlider\Model\SliderRepository`
**Implements**: `MyCompany\BannerSlider\Api\SliderRepositoryInterface`

#### Constructor Dependencies

```
ResourceModel\Slider                       $resourceModel
SliderFactory                              $sliderFactory
SliderSearchResultsInterfaceFactory        $searchResultsFactory
ResourceModel\Slider\CollectionFactory     $collectionFactory
CollectionProcessorInterface               $collectionProcessor
EventManagerInterface                      $eventManager
```

All injected via constructor with `readonly` promotion. `EventManagerInterface` is `Magento\Framework\Event\ManagerInterface`.

#### `save(SliderInterface $slider): SliderInterface`

1. Dispatch event `mycompany_bannerslider_slider_save_after` with data `['slider' => $slider]` via `$this->eventManager->dispatch(...)`.

   Note: The event is dispatched AFTER the AbstractModel save-lifecycle events but logically represents the completion of the save intent from the repository's perspective. The dispatch occurs before the try/catch around the actual `$resourceModel->save()` call so that observers can react at the right semantic moment.

   Revised order:
   1. Call `$this->resourceModel->save($slider)` inside a try/catch.
   2. On success, dispatch `mycompany_bannerslider_slider_save_after`.
   3. On `\Exception`, throw `CouldNotSaveException` with translated message.

2. Return `$slider`.

#### `getById(int $sliderId): SliderInterface`

1. `$slider = $this->sliderFactory->create()`
2. `$this->resourceModel->load($slider, $sliderId)`
3. If `$slider->getId() === null`, throw `NoSuchEntityException::singleField('slider_id', $sliderId)`
4. Return `$slider`

#### `getList(SearchCriteriaInterface $searchCriteria): SliderSearchResultsInterface`

1. `$collection = $this->collectionFactory->create()`
2. `$this->collectionProcessor->process($searchCriteria, $collection)`
3. `$searchResults = $this->searchResultsFactory->create()`
4. `$searchResults->setSearchCriteria($searchCriteria)`
5. `$searchResults->setItems($collection->getItems())`
6. `$searchResults->setTotalCount($collection->getSize())`
7. Return `$searchResults`

#### `delete(SliderInterface $slider): bool`

1. Dispatch event `mycompany_bannerslider_slider_delete_before` with `['slider' => $slider]`.
2. Inside try/catch: `$this->resourceModel->delete($slider)`
3. On `\Exception`: throw `CouldNotDeleteException`
4. Return `true`

   The event is dispatched BEFORE the delete so observers can read the entity data (e.g., the `slider_id` for cache tag computation) before it is removed from the database.

#### `deleteById(int $sliderId): bool`

1. `return $this->delete($this->getById($sliderId))`

   `getById` will throw `NoSuchEntityException` if not found, which propagates naturally.

### 6.2 BannerRepository

**File**: `app/code/MyCompany/BannerSlider/Model/BannerRepository.php`
**Class**: `MyCompany\BannerSlider\Model\BannerRepository`
**Implements**: `MyCompany\BannerSlider\Api\BannerRepositoryInterface`

#### Constructor Dependencies

```
ResourceModel\Banner                       $resourceModel
BannerFactory                              $bannerFactory
BannerSearchResultsInterfaceFactory        $searchResultsFactory
ResourceModel\Banner\CollectionFactory     $collectionFactory
CollectionProcessorInterface               $collectionProcessor
SliderRepositoryInterface                  $sliderRepository
EventManagerInterface                      $eventManager
```

The `$sliderRepository` dependency is injected to validate parent Slider existence in `getActiveBySlider`. This is constructor injection, not ObjectManager.

#### `save(BannerInterface $banner): BannerInterface`

Same pattern as `SliderRepository::save()`:

1. `$this->resourceModel->save($banner)` inside try/catch → `CouldNotSaveException`
2. Dispatch `mycompany_bannerslider_banner_save_after` with `['banner' => $banner]`
3. Return `$banner`

#### `getById(int $bannerId): BannerInterface`

1. `$banner = $this->bannerFactory->create()`
2. `$this->resourceModel->load($banner, $bannerId)`
3. If `$banner->getId() === null`, throw `NoSuchEntityException::singleField('banner_id', $bannerId)`
4. Return `$banner`

#### `getList(SearchCriteriaInterface $searchCriteria): BannerSearchResultsInterface`

Same pattern as `SliderRepository::getList()` using Banner collection and Banner search results factory.

#### `getActiveBySlider(int $sliderId): array`

This method returns `BannerInterface[]`.

Design steps:

1. Validate parent: call `$this->sliderRepository->getById($sliderId)`. If the Slider does not exist, `getById` throws `NoSuchEntityException`, which propagates directly. No try/catch wrapping here — the exception IS the correct behavior.
2. `$collection = $this->collectionFactory->create()`
3. `$collection->addSliderFilter($sliderId)`
4. `$collection->addActiveFilter()`
5. `$collection->setOrder('sort_order', \Magento\Framework\Data\Collection::SORT_ORDER_ASC)`
6. `$collection->setOrder('banner_id', \Magento\Framework\Data\Collection::SORT_ORDER_ASC)` — secondary sort for stable ordering when sort_order values are equal.
7. Return `$collection->getItems()`

Return type: `array` (of `BannerInterface` instances). The `@return BannerInterface[]` docblock provides PHPStan with the element type for level 6 compliance.

#### `delete(BannerInterface $banner): bool`

1. Dispatch `mycompany_bannerslider_banner_delete_before` with `['banner' => $banner]`
2. `$this->resourceModel->delete($banner)` in try/catch → `CouldNotDeleteException`
3. Return `true`

#### `deleteById(int $bannerId): bool`

1. `return $this->delete($this->getById($bannerId))`

---

## 7. FPC Cache Invalidation Design

### 7.1 SliderCacheTagProvider

**File**: `app/code/MyCompany/BannerSlider/Model/Service/SliderCacheTagProvider.php`
**Class**: `MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider`

This is a pure stateless service — no constructor dependencies, no state.

Method signature:
```
public function getTagForSlider(int $sliderId): string
```

Implementation: returns `'mycompany_bannerslider_' . $sliderId`

This method is the single source of truth for cache tag naming. All other classes (Models, Observers) call this method rather than constructing the string inline. This ensures tag format consistency and makes future format changes a one-file change.

### 7.2 InvalidateCacheOnSliderSave

**File**: `app/code/MyCompany/BannerSlider/Observer/InvalidateCacheOnSliderSave.php`
**Class**: `MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderSave`
**Implements**: `Magento\Framework\Event\ObserverInterface`
**Observes**: `mycompany_bannerslider_slider_save_after`

Constructor dependencies:
```
TypeListInterface      $cacheTypeList
SliderCacheTagProvider $cacheTagProvider
```

`execute(Observer $observer): void`:
1. `$slider = $observer->getData('slider')` — cast check: if not `SliderInterface`, return early.
2. `$tag = $this->cacheTagProvider->getTagForSlider((int)$slider->getId())`
3. `$this->cacheTypeList->invalidate($tag)`

Note: `TypeListInterface` is `Magento\Framework\App\Cache\TypeListInterface`. Its `invalidate()` method accepts a cache type identifier string. For FPC, the tag-based invalidation uses the FPC cache type tag. The correct usage is to call `$this->cacheTypeList->invalidate('full_page')` after tagging — however, Magento's FPC tag-based invalidation works through `Magento\PageCache\Observer` patterns where tagged pages are invalidated via the HTTP Purge mechanism or the built-in FPC cache tag cleaner.

**Revised design for tag-scoped invalidation:**

Magento's built-in FPC tag invalidation uses `Magento\Framework\App\Cache\Tag\Resolver` and the `Magento\PageCache\Model\Cache\Type`. The correct approach for tag-scoped FPC invalidation within an observer is:

Constructor dependencies:
```
\Magento\Framework\App\Cache\Tag\Resolver          $tagResolver      — resolves tags from entities
\Magento\PageCache\Model\Cache\Type                $fullPageCache    — FPC cache instance
SliderCacheTagProvider                             $cacheTagProvider
```

`execute(Observer $observer): void`:
1. `$slider = $observer->getData('slider')`
2. If not `SliderInterface` instance or `getId()` is null, return.
3. `$tag = $this->cacheTagProvider->getTagForSlider((int)$slider->getId())`
4. `$this->fullPageCache->clean(\Zend_Cache::CLEANING_MODE_MATCHING_TAG, [$tag])`

This calls `Zend_Cache::CLEANING_MODE_MATCHING_TAG` which removes only cache entries tagged with the specific slider tag — never a full flush.

### 7.3 InvalidateCacheOnSliderDelete

**File**: `app/code/MyCompany/BannerSlider/Observer/InvalidateCacheOnSliderDelete.php`
**Class**: `MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderDelete`
**Implements**: `Magento\Framework\Event\ObserverInterface`
**Observes**: `mycompany_bannerslider_slider_delete_before`

Identical structure to `InvalidateCacheOnSliderSave`. The event fires before deletion so the `slider_id` is still available on the entity.

### 7.4 InvalidateCacheOnBannerSave

**File**: `app/code/MyCompany/BannerSlider/Observer/InvalidateCacheOnBannerSave.php`
**Class**: `MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerSave`
**Implements**: `Magento\Framework\Event\ObserverInterface`
**Observes**: `mycompany_bannerslider_banner_save_after`

Constructor dependencies:
```
\Magento\PageCache\Model\Cache\Type  $fullPageCache
SliderCacheTagProvider               $cacheTagProvider
```

`execute(Observer $observer): void`:
1. `$banner = $observer->getData('banner')`
2. If not `BannerInterface` or `getSliderId()` is null, return.
3. `$tag = $this->cacheTagProvider->getTagForSlider((int)$banner->getSliderId())`
4. `$this->fullPageCache->clean(\Zend_Cache::CLEANING_MODE_MATCHING_TAG, [$tag])`

Banners invalidate the PARENT Slider's tag, not a banner-specific tag. This is correct because banners are only displayed as part of a Slider block, so any FPC entry is tagged with the Slider's tag.

### 7.5 InvalidateCacheOnBannerDelete

**File**: `app/code/MyCompany/BannerSlider/Observer/InvalidateCacheOnBannerDelete.php`
**Class**: `MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerDelete`
**Implements**: `Magento\Framework\Event\ObserverInterface`
**Observes**: `mycompany_bannerslider_banner_delete_before`

Identical to `InvalidateCacheOnBannerSave`. Fires before deletion so `getSliderId()` is still populated.

---

## 8. DI Configuration Design

**File**: `app/code/MyCompany/BannerSlider/etc/di.xml`

### Preference Mappings

```xml
<!-- Service Contract → Implementation bindings -->

<preference for="MyCompany\BannerSlider\Api\Data\SliderInterface"
            type="MyCompany\BannerSlider\Model\Slider"/>

<preference for="MyCompany\BannerSlider\Api\Data\BannerInterface"
            type="MyCompany\BannerSlider\Model\Banner"/>

<preference for="MyCompany\BannerSlider\Api\SliderRepositoryInterface"
            type="MyCompany\BannerSlider\Model\SliderRepository"/>

<preference for="MyCompany\BannerSlider\Api\BannerRepositoryInterface"
            type="MyCompany\BannerSlider\Model\BannerRepository"/>

<preference for="MyCompany\BannerSlider\Api\Data\SliderSearchResultsInterface"
            type="Magento\Framework\Api\SearchResults"/>

<preference for="MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterface"
            type="Magento\Framework\Api\SearchResults"/>
```

Note: `Magento\Framework\Api\SearchResults` is the standard framework implementation of `SearchResultsInterface`. Both `SliderSearchResultsInterface` and `BannerSearchResultsInterface` extend `SearchResultsInterface`, so `Magento\Framework\Api\SearchResults` satisfies the contract. Custom implementations are only needed if additional methods are added to the interface.

### CollectionProcessorInterface Injection

The `CollectionProcessorInterface` concrete type used must be the one that handles filtering, sorting, and pagination from `SearchCriteria`. The standard implementation is:

```xml
<type name="MyCompany\BannerSlider\Model\SliderRepository">
    <arguments>
        <argument name="collectionProcessor"
                  xsi:type="object">
            Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor
        </argument>
    </arguments>
</type>

<type name="MyCompany\BannerSlider\Model\BannerRepository">
    <arguments>
        <argument name="collectionProcessor"
                  xsi:type="object">
            Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor
        </argument>
    </arguments>
</type>
```

If full SearchCriteria support (filter + sort + pagination) is required, use a virtual type combining all processors:

```xml
<virtualType name="MyCompany\BannerSlider\Model\Api\SearchCriteria\CollectionProcessor"
             type="Magento\Framework\Api\SearchCriteria\CollectionProcessor">
    <arguments>
        <argument name="processors" xsi:type="array">
            <item name="filters"
                  xsi:type="object">
                Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor
            </item>
            <item name="sorting"
                  xsi:type="object">
                Magento\Framework\Api\SearchCriteria\CollectionProcessor\SortOrderProcessor
            </item>
            <item name="pagination"
                  xsi:type="object">
                Magento\Framework\Api\SearchCriteria\CollectionProcessor\PaginationProcessor
            </item>
        </argument>
    </arguments>
</virtualType>

<type name="MyCompany\BannerSlider\Model\SliderRepository">
    <arguments>
        <argument name="collectionProcessor"
                  xsi:type="object">
            MyCompany\BannerSlider\Model\Api\SearchCriteria\CollectionProcessor
        </argument>
    </arguments>
</type>

<type name="MyCompany\BannerSlider\Model\BannerRepository">
    <arguments>
        <argument name="collectionProcessor"
                  xsi:type="object">
            MyCompany\BannerSlider\Model\Api\SearchCriteria\CollectionProcessor
        </argument>
    </arguments>
</type>
```

**Decision**: Use the virtual type combining filter + sort + pagination processors. This is the correct production-grade configuration and supports future REST API consumers.

### Plugin Registrations

No plugins are defined in this bolt. The module provides extension points via events but does not intercept core Magento methods.

---

## 9. Event Configuration Design

**File**: `app/code/MyCompany/BannerSlider/etc/events.xml`
**Area**: `global` (fires in both frontend and adminhtml)

All four domain events are registered in a single `etc/events.xml` (not `etc/frontend/events.xml` or `etc/adminhtml/events.xml`). This is correct because:
- Repository operations can be triggered from adminhtml (save/delete via admin panel).
- Repository operations can be triggered from frontend (if API endpoints are exposed).
- Cache invalidation must happen regardless of area context.

Event registration table:

| Event Name | Observer Class | Observer Name (XML) | Method |
|---|---|---|---|
| `mycompany_bannerslider_slider_save_after` | `MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderSave` | `mycompany_bannerslider_invalidate_cache_on_slider_save` | `execute` |
| `mycompany_bannerslider_slider_delete_before` | `MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderDelete` | `mycompany_bannerslider_invalidate_cache_on_slider_delete` | `execute` |
| `mycompany_bannerslider_banner_save_after` | `MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerSave` | `mycompany_bannerslider_invalidate_cache_on_banner_save` | `execute` |
| `mycompany_bannerslider_banner_delete_before` | `MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerDelete` | `mycompany_bannerslider_invalidate_cache_on_banner_delete` | `execute` |

XML structure:

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Event/etc/events.xsd">

    <event name="mycompany_bannerslider_slider_save_after">
        <observer name="mycompany_bannerslider_invalidate_cache_on_slider_save"
                  instance="MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderSave"/>
    </event>

    <event name="mycompany_bannerslider_slider_delete_before">
        <observer name="mycompany_bannerslider_invalidate_cache_on_slider_delete"
                  instance="MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderDelete"/>
    </event>

    <event name="mycompany_bannerslider_banner_save_after">
        <observer name="mycompany_bannerslider_invalidate_cache_on_banner_save"
                  instance="MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerSave"/>
    </event>

    <event name="mycompany_bannerslider_banner_delete_before">
        <observer name="mycompany_bannerslider_invalidate_cache_on_banner_delete"
                  instance="MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerDelete"/>
    </event>

</config>
```

---

## 10. Module Registration Design

### etc/module.xml

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
    <module name="MyCompany_BannerSlider" setup_version="1.0.0">
        <sequence>
            <module name="Magento_Store"/>
            <module name="Magento_PageCache"/>
        </sequence>
    </module>
</config>
```

`Magento_Store` is sequenced because store scope may be relevant for future extensions.
`Magento_PageCache` is sequenced because the module depends on `\Magento\PageCache\Model\Cache\Type`.

### registration.php

```php
<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'MyCompany_BannerSlider',
    __DIR__
);
```

### composer.json

```json
{
    "name": "mycompany/module-banner-slider",
    "description": "MyCompany Banner Slider module — data layer for Slider and Banner entities",
    "type": "magento2-module",
    "version": "1.0.0",
    "license": "proprietary",
    "require": {
        "php": ">=8.3.0",
        "magento/framework": ">=103.0.0",
        "magento/module-store": ">=101.0.0",
        "magento/module-page-cache": ">=100.3.0"
    },
    "autoload": {
        "files": [
            "registration.php"
        ],
        "psr-4": {
            "MyCompany\\BannerSlider\\": ""
        }
    }
}
```

Version constraints use `>=` rather than `~` or `^` to remain compatible with Magento patch releases. The framework version `103.0.0` corresponds to Magento 2.4.7.

---

## 11. NFR Implementation Plan

### Performance: Flat Tables + Indexed Columns

- Both tables use `UNSIGNED INT AUTO_INCREMENT` PKs — fastest single-column index lookup.
- `IDX_MYCOMPANY_BANNERSLIDER_SLIDER_STATUS`: Supports `WHERE status = 1` on slider listing pages without full-table scan.
- `IDX_MYCOMPANY_BANNERSLIDER_BANNER_SLIDER_ID`: Supports FK constraint enforcement and all JOIN/WHERE operations on `slider_id`.
- `IDX_MYCOMPANY_BANNERSLIDER_BANNER_STATUS_SORT`: Composite index covering the exact WHERE + ORDER BY pattern of `getActiveBySlider` (`WHERE status = 1 ORDER BY sort_order ASC, banner_id ASC`). MySQL 8.0 will use this index for covering-index optimization.
- `Collection::getItems()` returns a PHP array — no N+1 queries since the collection executes one SELECT with all filters applied via `addFieldToFilter`.
- Repository methods do not eager-load related entities unless explicitly requested. `getActiveBySlider` validates the Slider exists via `getById`, which does one additional SELECT — acceptable given the Slider result can be cached by the caller if needed.

### PHPStan Level 6 Compliance

- `declare(strict_types=1)` in every PHP file.
- All method parameters typed: `int`, `string`, `bool`, `array`, and object types.
- All return types declared: including `void`, `bool`, `array`, `?string`.
- `@return BannerInterface[]` docblock on `getActiveBySlider` for array element typing.
- `@throws NoSuchEntityException` on `getById` methods.
- `@throws CouldNotSaveException` on `save` methods.
- `@throws CouldNotDeleteException` on `delete` methods.
- Observer `execute()` returns `void`.
- No `mixed` types used anywhere.
- Repository constructors use constructor property promotion with `readonly` — PHPStan resolves these cleanly.

### PHPCS Magento2 Ruleset

- 4-space indentation throughout. No tabs.
- Lines ≤ 120 characters. Method chaining split across lines where needed.
- All public methods have PHPDoc with `@param`, `@return`, and `@throws` where applicable.
- Copyright header on every PHP file: `Copyright © 2026 MyCompany. All rights reserved.`
- Class opening brace on its own line (PSR-12).
- One blank line between method definitions.
- `use` statements sorted alphabetically within groups (framework, then module).
- No trailing whitespace. LF line endings. UTF-8 encoding.

### Tag-Scoped FPC Invalidation

- `\Magento\PageCache\Model\Cache\Type::clean(\Zend_Cache::CLEANING_MODE_MATCHING_TAG, [$tag])` removes only pages tagged with `mycompany_bannerslider_{id}`.
- Tags are applied to FPC entries by implementing `IdentityInterface` on the Model classes, which causes Magento's block caching to tag the FPC entry with `getIdentities()` results.
- The tag format `mycompany_bannerslider_{id}` is unique across all modules due to the vendor-prefix namespacing.
- No observer ever calls `TypeListInterface::invalidate('full_page')` or any variant that would flush the entire FPC.
- Slider delete dispatches `_delete_before` (not `_delete_after`) so the `slider_id` is accessible on the entity for tag computation before the DB row is removed.

### Cascade Delete — DB-Level Only

- The FK `ON DELETE CASCADE` defined in `CreateBannerTable::apply()` ensures MySQL automatically deletes all `mycompany_bannerslider_banner` rows when their parent `mycompany_bannerslider_slider` row is deleted.
- `SliderRepository::deleteById()` calls only `resourceModel->delete($slider)`. There is no application-level loop over banners.
- This means the `mycompany_bannerslider_banner_delete_before` events are NOT dispatched for cascade-deleted banners (MySQL bypasses application logic). This is the accepted trade-off for flat-table modules without EAV. If per-banner events on cascade are required, that would necessitate application-level deletion loops — out of scope for this bolt.
- The `mycompany_bannerslider_slider_delete_before` event IS dispatched, and the FPC observer invalidates all pages tagged with the Slider's tag, which covers all Banner content rendered in that Slider's context.

---

## 12. Testing Strategy

All test classes use `PHPUnit\Framework\TestCase` and Magento's `TestFramework\Unit\Helper\ObjectManager` or raw PHPUnit mocks. No Magento integration test framework needed for unit tests.

### 12.1 SliderRepositoryTest

**File**: `app/code/MyCompany/BannerSlider/Test/Unit/Model/SliderRepositoryTest.php`
**Class**: `MyCompany\BannerSlider\Test\Unit\Model\SliderRepositoryTest`

Mocked dependencies:
- `ResourceModel\Slider` — mocked `save()`, `load()`, `delete()`
- `SliderFactory` — mocked `create()` returning mock Slider
- `SliderSearchResultsInterfaceFactory` — mocked `create()` returning mock SearchResults
- `ResourceModel\Slider\CollectionFactory` — mocked `create()` returning mock Collection
- `CollectionProcessorInterface` — mocked `process()`
- `EventManagerInterface` — mocked `dispatch()`

Test scenarios:

| Test Method | Scenario | Expected |
|---|---|---|
| `testSave` | Valid Slider entity, `resourceModel->save()` succeeds | Returns same Slider, event `slider_save_after` dispatched |
| `testSave_throwsCouldNotSaveExceptionOnDbError` | `resourceModel->save()` throws `\Exception` | `CouldNotSaveException` thrown with translated message |
| `testGetById` | Slider exists in DB (`getId()` returns non-null) | Returns loaded Slider model |
| `testGetById_throwsNoSuchEntityException` | `resourceModel->load()` leaves `getId()` as null | `NoSuchEntityException` thrown |
| `testGetList` | Valid SearchCriteria, collection returns 2 items | SearchResults with items and totalCount set correctly |
| `testDelete` | Valid Slider, `resourceModel->delete()` succeeds | Returns `true`, event `slider_delete_before` dispatched before delete |
| `testDelete_throwsCouldNotDeleteExceptionOnDbError` | `resourceModel->delete()` throws `\Exception` | `CouldNotDeleteException` thrown |
| `testDeleteById` | Slider exists | Delegates to `getById` + `delete`, returns `true` |
| `testDeleteById_throwsNoSuchEntityException` | Slider does not exist | `NoSuchEntityException` propagates from `getById` |

### 12.2 BannerRepositoryTest

**File**: `app/code/MyCompany/BannerSlider/Test/Unit/Model/BannerRepositoryTest.php`
**Class**: `MyCompany\BannerSlider\Test\Unit\Model\BannerRepositoryTest`

Mocked dependencies (same pattern as SliderRepository plus):
- `SliderRepositoryInterface` — mocked `getById()`

Test scenarios:

| Test Method | Scenario | Expected |
|---|---|---|
| `testSave` | Valid Banner, save succeeds | Returns same Banner, event dispatched |
| `testSave_throwsCouldNotSaveExceptionOnDbError` | Save throws `\Exception` | `CouldNotSaveException` |
| `testGetById` | Banner exists | Returns Banner |
| `testGetById_throwsNoSuchEntityException` | Banner not found | `NoSuchEntityException` |
| `testGetList` | Valid SearchCriteria | Returns SearchResults with correct items + count |
| `testDelete` | Valid Banner, delete succeeds | Returns `true`, event dispatched before delete |
| `testDelete_throwsCouldNotDeleteExceptionOnDbError` | Delete throws `\Exception` | `CouldNotDeleteException` |
| `testDeleteById` | Banner exists | Delegates to getById + delete |
| `testDeleteById_throwsNoSuchEntityException` | Banner not found | `NoSuchEntityException` propagates |
| `testGetActiveBySlider` | Slider exists, 3 banners (2 active, 1 inactive), ordered by sort_order then banner_id | Returns only the 2 active banners in correct order |
| `testGetActiveBySlider_throwsNoSuchEntityExceptionWhenSliderMissing` | `sliderRepository->getById()` throws `NoSuchEntityException` | `NoSuchEntityException` propagates without additional wrapping |
| `testGetActiveBySlider_returnsOnlyEnabledBannersInOrder` | Mix of enabled/disabled banners with same sort_order | Only `STATUS_ENABLED` banners returned; secondary sort by `banner_id` ASC is applied |
| `testGetActiveBySlider_returnsEmptyArrayWhenNoBannersExist` | Slider exists, collection returns empty | Returns `[]` |

### 12.3 SliderCacheTagProviderTest

**File**: `app/code/MyCompany/BannerSlider/Test/Unit/Model/Service/SliderCacheTagProviderTest.php`
**Class**: `MyCompany\BannerSlider\Test\Unit\Model\Service\SliderCacheTagProviderTest`

No mocked dependencies — `SliderCacheTagProvider` is a pure service.

| Test Method | Scenario | Expected |
|---|---|---|
| `testGetTagForSlider` | `sliderId = 42` | Returns `'mycompany_bannerslider_42'` |
| `testGetTagForSlider_withIdOne` | `sliderId = 1` | Returns `'mycompany_bannerslider_1'` |
| `testGetTagForSlider_withLargeId` | `sliderId = PHP_INT_MAX` | Returns `'mycompany_bannerslider_' . PHP_INT_MAX` (no truncation) |

### 12.4 Observer Unit Tests

**Files**:
- `Test/Unit/Observer/InvalidateCacheOnSliderSaveTest.php`
- `Test/Unit/Observer/InvalidateCacheOnSliderDeleteTest.php`
- `Test/Unit/Observer/InvalidateCacheOnBannerSaveTest.php`
- `Test/Unit/Observer/InvalidateCacheOnBannerDeleteTest.php`

Mocked dependencies per observer test:
- `\Magento\PageCache\Model\Cache\Type` — assert `clean()` called with correct tag
- `SliderCacheTagProvider` — assert `getTagForSlider()` called with correct ID
- `Magento\Framework\Event\Observer` — mock `getData()` to return entity

Test scenarios per observer:

| Test Method | Scenario | Expected |
|---|---|---|
| `testExecute` | Valid entity with correct ID | `fullPageCache->clean()` called with `CLEANING_MODE_MATCHING_TAG` and `['mycompany_bannerslider_{id}']` |
| `testExecute_doesNothingWhenEntityIdIsNull` | Entity exists but `getId()` / `getSliderId()` returns null | `fullPageCache->clean()` NOT called |
| `testExecute_doesNothingWhenEntityNotInEvent` | `$observer->getData('slider')` returns null | `fullPageCache->clean()` NOT called |

---

## Appendix A: Interface Method Signatures Reference

### SliderInterface

```
const SLIDER_ID   = 'slider_id';
const NAME        = 'name';
const STATUS      = 'status';
const CREATED_AT  = 'created_at';
const UPDATED_AT  = 'updated_at';

const STATUS_ENABLED  = 1;
const STATUS_DISABLED = 0;

public function getSliderId(): ?int;
public function setSliderId(int $sliderId): static;
public function getName(): string;
public function setName(string $name): static;
public function getStatus(): int;
public function setStatus(int $status): static;
public function getCreatedAt(): ?string;
public function setCreatedAt(string $createdAt): static;
public function getUpdatedAt(): ?string;
public function setUpdatedAt(string $updatedAt): static;
```

### BannerInterface

```
const BANNER_ID    = 'banner_id';
const SLIDER_ID    = 'slider_id';
const TITLE        = 'title';
const SUBTITLE     = 'subtitle';
const IMAGE        = 'image';
const LINK_URL     = 'link_url';
const LINK_TARGET  = 'link_target';
const ALT_TEXT     = 'alt_text';
const SORT_ORDER   = 'sort_order';
const STATUS       = 'status';
const CREATED_AT   = 'created_at';
const UPDATED_AT   = 'updated_at';

const STATUS_ENABLED  = 1;
const STATUS_DISABLED = 0;
const LINK_TARGET_SELF  = '_self';
const LINK_TARGET_BLANK = '_blank';

public function getBannerId(): ?int;
public function setBannerId(int $bannerId): static;
public function getSliderId(): int;
public function setSliderId(int $sliderId): static;
public function getTitle(): string;
public function setTitle(string $title): static;
public function getSubtitle(): ?string;
public function setSubtitle(?string $subtitle): static;
public function getImage(): string;
public function setImage(string $image): static;
public function getLinkUrl(): ?string;
public function setLinkUrl(?string $linkUrl): static;
public function getLinkTarget(): string;
public function setLinkTarget(string $linkTarget): static;
public function getAltText(): string;
public function setAltText(string $altText): static;
public function getSortOrder(): int;
public function setSortOrder(int $sortOrder): static;
public function getStatus(): int;
public function setStatus(int $status): static;
public function getCreatedAt(): ?string;
public function setCreatedAt(string $createdAt): static;
public function getUpdatedAt(): ?string;
public function setUpdatedAt(string $updatedAt): static;
```

### SliderRepositoryInterface

```
/**
 * @throws CouldNotSaveException
 */
public function save(SliderInterface $slider): SliderInterface;

/**
 * @throws NoSuchEntityException
 */
public function getById(int $sliderId): SliderInterface;

public function getList(SearchCriteriaInterface $searchCriteria): SliderSearchResultsInterface;

/**
 * @throws CouldNotDeleteException
 * @throws NoSuchEntityException
 */
public function delete(SliderInterface $slider): bool;

/**
 * @throws CouldNotDeleteException
 * @throws NoSuchEntityException
 */
public function deleteById(int $sliderId): bool;
```

### BannerRepositoryInterface

```
/**
 * @throws CouldNotSaveException
 */
public function save(BannerInterface $banner): BannerInterface;

/**
 * @throws NoSuchEntityException
 */
public function getById(int $bannerId): BannerInterface;

public function getList(SearchCriteriaInterface $searchCriteria): BannerSearchResultsInterface;

/**
 * @return BannerInterface[]
 * @throws NoSuchEntityException
 */
public function getActiveBySlider(int $sliderId): array;

/**
 * @throws CouldNotDeleteException
 * @throws NoSuchEntityException
 */
public function delete(BannerInterface $banner): bool;

/**
 * @throws CouldNotDeleteException
 * @throws NoSuchEntityException
 */
public function deleteById(int $bannerId): bool;
```

---

## Appendix B: Dependency Graph

```
registration.php
    └── (no deps)

etc/module.xml
    └── sequence: Magento_Store, Magento_PageCache

Api/Data/SliderInterface                    (no deps)
Api/Data/BannerInterface                    (no deps)
Api/Data/SliderSearchResultsInterface       → Magento\Framework\Api\SearchResultsInterface
Api/Data/BannerSearchResultsInterface       → Magento\Framework\Api\SearchResultsInterface
Api/SliderRepositoryInterface               → SliderInterface, SliderSearchResultsInterface
Api/BannerRepositoryInterface               → BannerInterface, BannerSearchResultsInterface

Model/Service/SliderCacheTagProvider        (no deps)

Model/ResourceModel/Slider                  → Magento\Framework\Model\ResourceModel\Db\AbstractDb
Model/ResourceModel/Banner                  → Magento\Framework\Model\ResourceModel\Db\AbstractDb
Model/ResourceModel/Slider/Collection       → AbstractCollection, Model/Slider, ResourceModel/Slider
Model/ResourceModel/Banner/Collection       → AbstractCollection, Model/Banner, ResourceModel/Banner

Model/Slider                                → AbstractModel, SliderInterface, SliderCacheTagProvider
Model/Banner                                → AbstractModel, BannerInterface, SliderCacheTagProvider

Model/SliderRepository                      → SliderRepositoryInterface, ResourceModel/Slider,
                                              SliderFactory, SearchResultsFactory,
                                              CollectionFactory, CollectionProcessor, EventManager
Model/BannerRepository                      → BannerRepositoryInterface, ResourceModel/Banner,
                                              BannerFactory, SearchResultsFactory,
                                              CollectionFactory, CollectionProcessor,
                                              SliderRepositoryInterface, EventManager

Setup/Patch/Schema/CreateSliderTable        → SchemaPatchInterface, SchemaSetupInterface
Setup/Patch/Schema/CreateBannerTable        → SchemaPatchInterface, SchemaSetupInterface,
                                              depends on CreateSliderTable

Observer/InvalidateCacheOnSliderSave        → ObserverInterface, PageCache/Type,
                                              SliderCacheTagProvider
Observer/InvalidateCacheOnSliderDelete      → ObserverInterface, PageCache/Type,
                                              SliderCacheTagProvider
Observer/InvalidateCacheOnBannerSave        → ObserverInterface, PageCache/Type,
                                              SliderCacheTagProvider
Observer/InvalidateCacheOnBannerDelete      → ObserverInterface, PageCache/Type,
                                              SliderCacheTagProvider
```

---

*End of DDD-02 Technical Design for bolt `001-slider-data-layer`.*
