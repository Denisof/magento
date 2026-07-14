---
last_updated: 2026-03-06T00:00:00Z
total_decisions: 1
---

# Decision Index

This index tracks all Architecture Decision Records (ADRs) created during Construction bolts.
Use this to find relevant prior decisions when working on related features.

## How to Use

**For Agents**: Scan the "Read when" fields below to identify decisions relevant to your current task. Before implementing new features, check if existing ADRs constrain or guide your approach. Load the full ADR for matching entries.

**For Humans**: Browse decisions chronologically or search for keywords. Each entry links to the full ADR with complete context, alternatives considered, and consequences.

---

## Decisions

### ADR-001: Tag-Scoped FPC Invalidation via `Cache\Type::clean()` over `TypeListInterface::invalidate()`
- **Status**: accepted
- **Date**: 2026-03-06
- **Bolt**: 001-slider-data-layer (Slider Data Layer)
- **Path**: `bolts/001-slider-data-layer/adr-001-tag-scoped-fpc-invalidation.md`
- **Summary**: Magento provides two FPC invalidation APIs with very different blast radii. Use `PageCache\Model\Cache\Type::clean(CLEANING_MODE_MATCHING_TAG, [$tag])` to invalidate only the FPC entries tagged with a specific Slider ID, rather than flushing the entire FPC type.
- **Read when**: Implementing FPC cache invalidation in any module; working on observers that clean cached pages after entity save/delete; designing cache tag strategies; integrating with Varnish or Redis FPC backends.
