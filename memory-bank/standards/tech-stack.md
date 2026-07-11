# Tech Stack

## Overview

Core technology decisions for this project. Source of truth for project-wide rules:
`.claude/CLAUDE.md` (checked in). This file summarizes the stack for construction
agents.

## Languages

- **PHP 8.1+** — every file starts with `declare(strict_types=1);`
- XML (Magento configuration), SQL via declarative schema only

## Framework

- **Magento Open Source 2.4.7** (installed at repo root; Backpressure framework,
  CSP, declarative schema, MSI available)
- Module code in `app/code/Vendor/*` — three modules for this intent:
  `SalesProposalApi` (contracts), `SalesProposal` (domain), `SalesProposalHyva`
  (frontend)

## Frontend

- **Hyvä theme** (Tailwind CSS + Alpine.js) for storefront work; CSP-compliant
  templates, output escaped via `$escaper`

## Data / Infrastructure

- **MySQL** (Magento DB) — module tables only; no FKs into core tables
- **Redis** — backpressure rate-limit counters (`backpressure/logger/type=redis`),
  documented deployment requirement (fail-open without it)
- Local environment: DDEV (`.ddev/` present); run Magento CLI via ddev

## Authentication

- Magento webapi auth planes: admin token / OAuth integration (sales plane),
  customer token + `self` resource (customer plane); granular ACL

## Testing

- **PHPUnit**: unit (`Test/Unit`), integration (`Test/Integration`), API
  (`Test/Api`); ≥80% coverage of Model/ and Service/; tests committed with the code
  they cover

## Tooling

- Composer (module composer.json per module)
- `vendor/bin/phpcs --standard=PSR12` must pass before commit
- Git: all work on branch `feature/immutable-quote-system`, Conventional Commits,
  no AI mentions, no Co-Authored-By trailers
