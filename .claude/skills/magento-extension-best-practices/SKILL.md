---
name: magento-extension-best-practices
description: >
  Magento extension best practices: architecture patterns, observer patterns,
  security, admin UI, storefront, and PHPStorm integration.
allowed-tools: Read, Grep
user-invocable: false
---


Answer questions about Magento extension and development best practices.

## Sections

### extensions/ — Extension Development (5 files)
- `index.md` — reusable code, naming, composition over inheritance, plugin tips, testing
- `architecture.md` — extension architecture patterns
- `faq.md` — extension development FAQs
- `observers.md` — observer pattern best practices (when to use, pitfalls)
- `security.md` — security best practices for extensions

### admin/ — Admin UI (3 files)
- `index.md` — admin UI extension impact, design principles
- `faq.md` — admin FAQs
- `placement-and-design.md` — admin panel placement and design guidelines

### storefront/ — Storefront UI (1 file)
- `index.md` — cache clearing, responsive design, theme inheritance

### security/ — Security Practices (1 file)
- `index.md` — PHP functions to avoid (eval, serialize, md5, srand, mt_srand, ArrayObject)

### phpstorm/ — IDE Integration (8 files)
- `index.md` — PHPStorm plugin overview
- `install.md` — installation
- `features.md` — features
- `code-generation.md` — code generation
- `code-inspection.md` — code inspection
- `add-code-inspections.md` — custom inspections
- `run-configuration.md` — run configuration
- `upgrade-compatibility-tool.md` — upgrade compatibility tool
- `issue-reporting.md` — issue reporting

## Instructions

1. For extension design questions → read extensions/ section
2. For admin UI guidelines → read admin/ section
3. For "should I use observers or plugins?" → read extensions/observers.md
4. For security → read both security/index.md and extensions/security.md
5. For IDE setup → read phpstorm/ section
6. Cite source file paths.
