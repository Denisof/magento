---
name: magento-versioning
description: >
  Magento versioning: semantic versioning, backward compatibility,
  version dependencies, and backward-incompatible changes tracking.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento module versioning and backward compatibility.

## Files

### versioning/ (5 files)
- `index.md` — MAJOR.MINOR.PATCH versioning schema
- `code-changes.md` — how code changes affect version numbers
- `dependencies.md` — module version dependency declarations
- `check-version.md` — version checking tools
- `tests.md` — testing across versions

### backward-incompatible-changes/ (3 files)
- `index.md` — major breaking changes overview
- `reference.md` — complete reference of all backward-incompatible changes
- `magento-reference.md` — Magento-specific breaking changes reference

## Instructions

1. For "how to version my module" → read versioning/index.md
2. For "what changed between versions" → read backward-incompatible-changes/
3. For dependency declarations → read versioning/dependencies.md
4. Cite source file paths.
