# Magento Agent Hierarchy

Full tree of rubenzantingh Claude Code agents and their subagent chains.

## Hierarchy

```
LEAF AGENTS (no subagents — pure specialists, read/write only)
  magento-php-specialist
  magento-xml-specialist
  magento-css-specialist
  magento-alpine-specialist
  magento-knockout-specialist
  magento-requirejs-specialist
  magento-magewire-specialist
  magento-code-reviewer          (model: opus, tools: Read/Grep/Glob only)

MID-TIER AGENTS (focused domain, spawn leaf agents)
  magento-model-developer        → [php, index-analyst, performance-analyst, xml]
  magento-api-developer          → [php, security-analyst, performance-analyst, xml]
  magento-cronjob-developer      → [php, performance-analyst, xml]
  magento-ui-component-developer → [knockout, xml, php]
  magento-hyva-specialist        → [alpine, css]
  magento-luma-specialist        → [knockout, requirejs, css]
  magento-cache-analyst          → [performance-analyst, environment-engineer, php]
  magento-index-analyst          → [performance-analyst, environment-engineer, catalog-analyst]
  magento-performance-analyst    → [cache-analyst, index-analyst, php, environment-engineer]
  magento-security-analyst       → [code-reviewer, environment-engineer, php]   (model: opus)
  magento-environment-engineer   → [performance-analyst, security-analyst, cache-analyst, php]
  magento-local-environment-specialist → [php, performance-analyst, security-analyst]
  magento-catalog-analyst        → [php, performance-analyst]
  magento-order-analyst          → [php, performance-analyst]
  magento-configuration-analyst  → [php, security-analyst, performance-analyst]

TOP-TIER AGENTS (orchestrators — entry points for specsmd phases)
  magento-module-developer       → [php, api-developer, xml, code-reviewer]
  magento-feature-developer      → [php, code-reviewer, performance-analyst, security-analyst]
  magento-theme-developer        → [hyva-specialist, luma-specialist, css, frontend-developer]
  magento-frontend-developer     → [hyva, luma, alpine, knockout, css, ui-component-developer]
  magento-issue-debugger         → [performance-analyst, security-analyst, php, cache-analyst]
  magento-upgrade-specialist     → [code-reviewer, performance-analyst, security-analyst, deployment-engineer]
  magento-deployment-engineer    → [environment-engineer, security-analyst, performance-analyst, code-reviewer]
```

## Phase mapping

### Inception

| Skill | Agent(s) invoked | Purpose |
|---|---|---|
| requirements.md | catalog-analyst (if catalog domain detected) | Read existing code, enrich questions |
| requirements.md | order-analyst (if orders domain detected) | Read existing code, enrich questions |
| requirements.md | configuration-analyst (if config domain detected) | Read existing code, enrich questions |
| units.md | module-developer or feature-developer | Validate unit boundaries, assign unit_type |

Domain detection is based on keywords in the intent title and description. Multiple domains can trigger multiple analysts in parallel.

### Construction (DDD bolt)

| Stage | Agent(s) invoked | Purpose |
|---|---|---|
| Stage 1: Domain Model | magento-model-developer | Entity design, aggregates, repositories |
| Stage 2: Technical Design | routed by unit_type (see table below) | Architecture, API contracts, data model |
| Stage 4: Implement | routed by unit_type (see table below) | Full implementation |
| Stage 5: Test | code-reviewer + security-analyst + performance-analyst | Review, security audit, perf check |

### Construction (Simple bolt)

| Stage | Agent(s) invoked | Purpose |
|---|---|---|
| Stage 1: Plan | none (planning only) | Define scope, no delegation needed |
| Stage 2: Implement | routed by unit_type (see table below) | Full implementation |
| Stage 3: Test | code-reviewer (always) + security/performance by type | Review and validate |

### unit_type routing table

| unit_type | Stage 2/4 (DDD) or Stage 2 (Simple) | Extra context agent |
|---|---|---|
| `module` | magento-module-developer | — |
| `feature` | magento-feature-developer | — |
| `model` | magento-model-developer | — |
| `api` | magento-api-developer | — |
| `admin-ui` | magento-ui-component-developer | — |
| `cron` | magento-cronjob-developer | — |
| `frontend-hyva` | magento-theme-developer | — |
| `frontend-luma` | magento-theme-developer | — |
| `catalog` | magento-module-developer | magento-catalog-analyst (read-only context) |
| `orders` | magento-module-developer | magento-order-analyst (read-only context) |
| `configuration` | magento-module-developer | magento-configuration-analyst (read-only context) |

### Operations

| Skill | Agent(s) invoked | Purpose |
|---|---|---|
| build.md | magento-deployment-engineer | Build artifact, pre-deploy validation |
| verify.md | magento-performance-analyst + magento-security-analyst | Post-deploy health, perf, security checks |
| monitor.md | magento-performance-analyst | SLOs, dashboards, alerting setup |
| monitor.md | magento-cache-analyst + magento-index-analyst | Cache and index health monitoring |
