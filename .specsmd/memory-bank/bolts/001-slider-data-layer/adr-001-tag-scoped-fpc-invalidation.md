---
bolt: 001-slider-data-layer
created: 2026-03-06T00:00:00Z
status: accepted
superseded_by: null
---

# ADR-001: Tag-Scoped FPC Invalidation via `Cache\Type::clean()` over `TypeListInterface::invalidate()`

## Context

The `MyCompany_BannerSlider` module must invalidate Magento Full Page Cache (FPC) entries when a Slider or Banner is saved or deleted in the admin. Magento 2 provides two distinct APIs for FPC invalidation:

1. `\Magento\Framework\App\Cache\TypeListInterface::invalidate(string $cacheType)` — marks an entire cache type (e.g., all FPC entries) as invalid, causing every cached page to be regenerated on the next request.
2. `\Magento\PageCache\Model\Cache\Type::clean(int $mode, array $tags)` called with `Zend_Cache::CLEANING_MODE_MATCHING_TAG` — removes only the FPC entries whose tags include the specified tag string, leaving all other cached pages intact.

The module assigns a per-Slider cache tag `mycompany_bannerslider_{slider_id}` to every page that renders a given Slider. A store may have dozens of independent Sliders rendered across hundreds of pages, each tagged individually.

## Decision

Use `\Magento\PageCache\Model\Cache\Type::clean(Zend_Cache::CLEANING_MODE_MATCHING_TAG, [$tag])` in all four FPC invalidation observers (`InvalidateCacheOnSliderSave`, `InvalidateCacheOnSliderDelete`, `InvalidateCacheOnBannerSave`, `InvalidateCacheOnBannerDelete`).

The tag passed is always `SliderCacheTagProvider::getTagForSlider(int $sliderId)` → `'mycompany_bannerslider_' . $sliderId`.

## Rationale

When a single banner in Slider #3 is updated, only pages that render Slider #3 need to be regenerated. Pages rendering Slider #1 or Slider #2 — which may have taken significant time to generate — remain valid and should not be discarded. `TypeListInterface::invalidate()` cannot make this distinction; it marks the entire FPC type dirty, forcing a full rebuild of every cached page on the next request cycle.

`Cache\Type::clean(MATCHING_TAG)` directly targets the Varnish/Redis FPC backend's tag index, removing only the entries associated with the affected Slider's tag. This maps exactly to the per-Slider tag emitted by `Block::getIdentities()` / `ViewModel::getIdentities()` during the original page render.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|---|---|---|---|
| `TypeListInterface::invalidate('full_page')` | Simple one-liner; always works | Invalidates the entire FPC on every admin save — including pages unrelated to banners | Unacceptable performance impact on stores with large FPC pools |
| `CacheInterface::clean($tags)` (object cache) | Framework-standard API | Cleans Magento's object cache (block HTML cache), not the FPC HTTP cache | Wrong cache layer — FPC runs at HTTP level, not block cache level |
| No cache invalidation; rely on TTL expiry | Zero overhead | Stale banners remain visible until TTL expires | Violates FR-9 and the requirement that "relevant pages are invalidated when changed" |
| Custom Varnish PURGE request | Maximum precision | Requires Varnish configuration access; not available in all environments (Redis FPC) | Env-specific; not portable across Warden/Redis and Varnish setups |

## Consequences

### Positive

- Only pages rendering the modified Slider are invalidated; all other cached pages remain warm.
- Fully portable: works identically with Redis FPC (Warden setup) and Varnish.
- Tag matching is handled by the FPC backend — no application-level page enumeration required.
- Consistent with how Magento core modules (e.g., `Magento_Catalog`) perform product-level FPC invalidation.

### Negative

- `\Magento\PageCache\Model\Cache\Type` is a non-API class — it is not covered by Magento's backward-compatibility promise. A Magento upgrade could alter its interface.
- Requires the FPC cache type to be enabled and the Redis FPC backend to support tag-based cleaning (it does in all standard Magento setups, but must be verified if a custom backend is substituted).

### Risks

- **Backend incompatibility**: If a non-standard FPC backend is used that does not implement `AbstractZendServer`-based tag cleaning, `CLEANING_MODE_MATCHING_TAG` may fall back to a full flush or throw. Mitigation: document in module README that tag-scoped FPC requires a tag-capable backend (Redis or Varnish with Magento PURGE).
- **Magento upgrade breakage**: If `PageCache\Model\Cache\Type` is changed in a future Magento release, all four observers need updating. Mitigation: the observers are thin (one method, ~10 lines each) and isolated behind `ObserverInterface` — easy to swap.

## Related

- **Stories**: `006-fpc-cache-invalidation`
- **Standards**: Candidate for addition to `memory-bank/standards/system-architecture.md` under "Caching Architecture"
- **Previous ADRs**: None
