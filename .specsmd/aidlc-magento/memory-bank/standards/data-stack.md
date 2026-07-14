# Data Stack

## Overview

Magento 2.4.7 uses MySQL 8.0 as the primary relational database, Redis for multi-layered caching, and OpenSearch 2.x for catalog search and indexing. All data access goes through Magento's native ORM layer.

## Database

**MySQL 8.0** (via Warden Docker service)

Magento's primary persistent store. Hosts all EAV entities (products, categories, customers, orders), configuration, CMS content, and module tables. MySQL 8.0 is required for Magento 2.4.7 (InnoDB engine, strict mode compatible).

## ORM / Database Client

**Magento Native ORM** — ResourceModel / Collection / Repository pattern

Magento provides its own data access layer:
- `\Magento\Framework\Model\ResourceModel\*` — table-level CRUD
- `\Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection` — query builder
- Repository pattern (`*RepositoryInterface`) — preferred for service layer access
- `\Magento\Framework\DB\Adapter\AdapterInterface` — raw queries when needed

**Rule**: Always use Repository interfaces in service/business logic. Use ResourceModel/Collections only in data layer. Avoid raw SQL unless absolutely necessary.

## Cache & Session Storage

**Redis** (3 separate databases via Warden):

| Redis DB | Purpose | Config Key |
|----------|---------|-----------|
| `db 0` | PHP Sessions | `session.save_handler = redis` |
| `db 1` | Magento Object Cache (default) | `cache.backend = Cm_Cache_Backend_Redis` |
| `db 2` | Full Page Cache (FPC) | `cache.frontend.full_page` |

Each database is isolated to prevent cache type interference and allow independent flushing.

## Search

**OpenSearch 2.x** — see tech-stack.md

Handles: catalog search, layered navigation filters, product indexing, category merchandising.

## Decision Relationships

- MySQL 8.0 is non-negotiable for Magento 2.4.7 — do not substitute with PostgreSQL or MariaDB
- Redis multi-db strategy allows `bin/magento cache:flush` to target specific cache types without nuking sessions
- OpenSearch index management is handled via Magento indexers (`bin/magento indexer:reindex`)
