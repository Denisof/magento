---
name: magento-build-package
description: >
  Magento module lifecycle: preparing, building, registering, validating,
  packaging, and distributing components via Composer/Marketplace.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about the full Magento component build-to-distribute lifecycle.

## Sections

### prepare/ — Pre-Development (6 files)
- `index.md` — pre-development checklist
- `component-file-structure.md` — directory layout
- `component-types.md` — module, theme, language package types
- `development-roadmap.md` — development process roadmap
- `extension-lifecycle.md` — extension lifecycle stages
- `extension-repository-structure.md` — repository structure

### build/ — Building Components (11 files)
- `index.md` — build overview
- `composer-integration.md` — creating composer.json
- `required-configuration-files.md` — required config files
- `component-file-structure.md` — directory/file layout
- `component-registration.md` — registration.php
- `schema-validation.md` — URN schema validation
- `component-name.md` — naming conventions
- `component-load-order.md` — module load order (sequence)
- `component-management.md` — enable/disable modules
- `dependency-injection-file.md` — di.xml configuration
- `development-environment.md` — dev environment setup

### validate/ — Testing (2 files)
- `index.md` — testing overview
- `test-component.md` — component testing procedures

### package/ — Distribution (3 files)
- `index.md` — Composer packaging overview
- `component.md` — packaging a module with Composer
- `distribute-component.md` — Marketplace distribution

## Instructions

1. For "how to start a new module" → read prepare/ then build/ in order
2. For registration → build/component-registration.md
3. For composer.json → build/composer-integration.md
4. For testing → validate/
5. For distribution → package/
6. Present the full lifecycle when asked broadly.
7. Cite source file paths.
