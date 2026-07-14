---
name: bp-system-architecture
description: >
  Adobe Commerce system architecture from a business perspective: multi-site
  setup (websites/stores/store views), localization, attribute scopes,
  performance considerations, integrations (REST/SOAP/GraphQL), auth methods.
allowed-tools: Read, Grep
user-invocable: false
---

Answer questions about Adobe Commerce system architecture decisions
from a business and solution design perspective.

## Files

### Requirements & Multi-Site (`01-evaluate-requirements/`)
- `01-evaluate-requirements.md` — evaluating business requirements
- `01-overview.md` — requirements gathering overview
- `02-attribute-scopes.md` — global/website/store view attribute scoping
- `03-multi-site.md` — multi-site architecture planning
- `04-websites.md` — website entity and use cases
- `05-stores.md` — store entity and use cases
- `06-store-views.md` — store view entity (language, currency)
- `07-localization.md` — localization strategy

### Performance
- `02-performance.md` — performance considerations and optimization

### Integrations (`03-integrations/`)
- `03-integrations.md` — integration strategy overview
- `01-soap.md` — SOAP API use cases
- `02-rest.md` — REST API use cases
- `03-graphql.md` — GraphQL use cases
- `04-auth-methods.md` — authentication methods (token, OAuth, session)

### Architecture Approaches
- `04-approaches.md` — headless, PWA, hybrid approaches

Read the relevant file(s) to advise on architecture and integration decisions.
