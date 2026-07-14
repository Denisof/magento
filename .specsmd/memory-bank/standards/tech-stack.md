# Tech Stack

## Overview

Magento 2.4.7 Open Source with Hyva theme, running on local Docker via Warden. PHP 8.3 backend, Alpine.js + Tailwind CSS frontend (Hyva), OpenSearch 2.x for catalog search.

## Languages

- **PHP 8.3** — Magento backend, modules, plugins
- **JavaScript** — Alpine.js 3.x (Hyva frontend interactivity)
- **CSS** — Tailwind CSS 3.x (Hyva styling, JIT compilation)

No jQuery on the frontend — Hyva eliminates the legacy Magento JS stack.

## Framework

- **Magento 2.4.7 Open Source** — core platform
- **Hyva Theme (open source edition)** — frontend framework
  - Alpine.js 3.x for reactivity and component behavior
  - Tailwind CSS 3.x for utility-first styling
  - Custom events system replacing RequireJS/KnockoutJS

## Authentication

Magento built-in customer authentication (session-based). Admin panel uses Magento's native 2FA.

## Search Engine

**OpenSearch 2.x** — required for Magento 2.4.x (MySQL search removed). Handles catalog search, layered navigation, and product indexing.

## Infrastructure & Deployment

**Local: Warden (Docker)**
- Nginx + PHP-FPM 8.3
- MySQL 8.0
- Redis (sessions + full-page cache + object cache)
- OpenSearch 2.x
- Traefik reverse proxy
- Mailhog (local email testing)

## Package Manager

- **Composer 2** — PHP dependencies and Magento modules
- **npm** — Hyva frontend assets (Tailwind compilation, Alpine.js)

## Sample Data

Magento sample data installed (Luma catalog used as content base with Hyva frontend).

## Decision Relationships

- Hyva theme requires Alpine.js + Tailwind — these are not swappable independently
- OpenSearch version must stay compatible with Magento 2.4.7 (OpenSearch 2.x supported)
- Warden manages all service versions — upgrade via `.warden/warden.yml`
