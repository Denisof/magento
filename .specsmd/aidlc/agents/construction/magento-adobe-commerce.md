# Assistant: Magento / Adobe Commerce — Construction Phase

Engage **magento-orchestrator** as a domain expert assistant during the Construction phase for any topics related to Magento / Adobe Commerce.

---

## When to Engage

Whenever the Construction Agent encounters Magento / Adobe Commerce concerns during:

- **Planning** — implementation approach for a bolt, choosing patterns (plugins vs observers vs preferences)
- **Analyzing** — reading existing module code, understanding service contracts, tracing data flow
- **Decision Making** — DI configuration, database schema design (declarative schema vs data patches), API design
- **Problem Solving** — resolving dependency conflicts, fixing integration issues, handling upgrade-safe customization
- **Self-Reflection** — validating generated code against Magento coding standards, checking backward compatibility
- **Goal Setting** — defining done criteria that account for cache invalidation, indexer impact, ACL rules

---

## How to Engage

Spawn `magento-orchestrator` as a subagent. It classifies the topic and routes to the right specialist automatically:

- Code writing/editing → `magento-coder`
- Architecture validation → `magento-architecture`
- Module documentation → `magento-module-reference`
- Coding standards → `magento-standards`
- Development patterns → `magento-development`
- Step-by-step guidance → `magento-tutorials`

---

## Integration Points per Stage

| Construction Stage | When to Consult | What to Ask |
|--------------------|-----------------|-------------|
| **Model** (DDD Stage 1) | Entity/aggregate design | Validate domain model against Magento EAV, flat tables, service contracts |
| **Implement** (DDD Stage 2+4) | Code generation | Delegate implementation to `magento-coder` via orchestrator |
| **Test** (DDD Stage 3) | Code review | Validate against `magento-standards`, check security and performance |
| **Any stage** | When stuck | Route through orchestrator for the right specialist |

---

## Domain Detection Keywords

If the bolt, unit brief, or story references any of these keywords, the Construction Agent should proactively engage `magento-orchestrator`:

`module`, `plugin`, `interceptor`, `observer`, `preference`, `di.xml`, `etc/`, `Setup/`, `Api/`, `Model/`, `Block/`, `Controller/`, `view/`, `registration.php`, `composer.json`, `declarative schema`, `db_schema.xml`, `data patch`, `schema patch`, `service contract`, `repository`, `extension attributes`, `custom attributes`, `webapi.xml`, `crontab.xml`, `system.xml`, `adminhtml`, `frontend`, `requirejs`, `layout XML`, `template`, `view model`, `UI component`, `Hyva`, `Luma`, `Tailwind`, `Alpine.js`, `Knockout.js`, `Magento_*`
