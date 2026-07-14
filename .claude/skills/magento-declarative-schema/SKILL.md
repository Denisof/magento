---
name: magento-declarative-schema
description: >
  Magento declarative schema: database schema management, migrations,
  and data/schema patches without upgrade scripts.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento's declarative schema approach for database management.

## Files

- `index.md` — overview of declarative schema (replaces install/upgrade scripts)
- `configuration.md` — db_schema.xml configuration (tables, columns, constraints, indexes)
- `migration-scripts.md` — migrating from legacy install/upgrade scripts
- `patches.md` — data patches and schema patches (DataPatchInterface, SchemaPatchInterface)

## Instructions

1. For "how to create a table" → read configuration.md
2. For "how to migrate from setup scripts" → read migration-scripts.md
3. For "how to add data" → read patches.md (DataPatchInterface)
4. Always show db_schema.xml examples and patch class examples.
5. Cite source file paths.
