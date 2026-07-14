---
name: magento-components
description: >
  Magento core component development: dependency injection, plugins, factories,
  proxies, routing, code generation, adapters, attributes, view models.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento core component development patterns.

## Files

- `index.md` — overview: compatibility, service contracts, design patterns, APIs, DI, routing
- `adapters.md` — adapter pattern implementation
- `add-admin-grid.md` — adding admin grids
- `add-attributes.md` — adding custom attributes
- `api-concepts.md` — API design concepts
- `app-server.md` — application server
- `async-operations.md` — async operation handling
- `attributes.md` — attribute system
- `catalog-rules.md` — catalog price rules
- `clear-directories.md` — directory clearing
- `code-generation.md` — automatic code generation (interceptors, factories, proxies)
- `dependency-injection.md` — DI configuration (di.xml, types, virtual types)
- `factories.md` — factory pattern for object creation
- `plugins.md` — interceptor/plugin system (before, after, around)
- `price-adjustments.md` — price adjustment system
- `proxies.md` — lazy-loading proxy pattern
- `routing.md` — request routing (routers, controllers, action classes)
- `searching-with-repositories.md` — repository search with SearchCriteria
- `variable-pool.md` — variable pool system
- `view-models.md` — view model pattern for templates

## Instructions

1. Read the relevant file(s) for the question.
2. For DI questions, start with `dependency-injection.md`.
3. For plugin questions, read `plugins.md`.
4. Provide code examples (XML config + PHP class) when applicable.
5. Cite source file paths.
