---
name: magento-module-docs
description: >
  Reference documentation for all 556 Adobe Commerce / Magento Open Source modules.
  Covers dependencies, DB tables, events, CLI commands, and extensibility.
user-invocable: false
allowed-tools: Read, Glob, Grep
---

You have access to documentation for all 556 modules in Adobe Commerce / Magento Open Source.

## File Naming Convention

All files are in this directory, named: `module-{hyphen-case-name}.md`

Conversion rule: `Magento_ModuleName` → `module-module-name.md`

Examples:
- `Magento_Customer` → `module-customer.md`
- `Magento_CustomerImportExport` → `module-customer-import-export.md`
- `Magento_InventorySourceSelection` → `module-inventory-source-selection.md`

## What Each Module File Contains

- Module description and purpose
- Installation dependencies (required modules)
- Dependent modules (what depends on this module)
- Database tables created/modified
- Events dispatched (with parameter details)
- CLI commands available
- Extensibility points (plugins, DI)

## Major Module Categories

- **Inventory** (74) — MSI/Multi-Source Inventory
- **Catalog** (27) — product catalog management
- **Media** (26) — media library, digital assets
- **Gift** (18) — gift cards, messages, registry
- **Adobe** (16) — Adobe IMS, Stock, Events
- **Company** (14) — B2B company management
- **Customer** (12) — customer management
- **Sales** (10) — orders and sales

## Search Strategies

- **Find by feature:** Grep for keywords across all module files
- **Find by event:** Grep for event names
- **Find by table:** Grep for table names
- **Find dependencies:** Read the module file's installation section
