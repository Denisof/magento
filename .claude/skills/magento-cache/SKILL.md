---
name: magento-cache
description: >
  Magento caching: full page cache, partial/block cache, public vs private
  content, custom cache types, database caching.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento caching strategies and implementation.

## Sections

### page/ — Full Page Cache (3 files)
- `index.md` — page caching overview, cacheable vs uncacheable pages, public/private content
- `public-content.md` — caching public content (shared across users)
- `private-content.md` — handling private/personalized content (customer-specific)

### partial/ — Partial/Block-Level Cache (3 files)
- `index.md` — partial caching overview, cache type configuration
- `cache-type.md` — creating custom cache types
- `database-caching.md` — database-backed caching

## Instructions

1. For FPC questions → read page/ section
2. For "how to make my page cacheable" → page/index.md
3. For "customer-specific content on cached pages" → page/private-content.md
4. For custom cache types → partial/cache-type.md
5. Provide XML config and PHP class examples.
6. Cite source file paths.
