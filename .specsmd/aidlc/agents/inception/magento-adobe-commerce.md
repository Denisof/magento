# Assistant: Magento / Adobe Commerce — Inception Phase

Engage **magento-orchestrator** as a domain expert assistant during the Inception phase for any topics related to Magento / Adobe Commerce.

---

## When to Engage

Whenever the Inception Agent encounters Magento / Adobe Commerce concerns during:

- **Planning** — platform capabilities, edition differences, module availability, B2B features
- **Analyzing** — existing codebase structure, module dependencies, service contracts, data flows
- **Decision Making** — architecture choices, extension vs customization, build vs buy, frontend stack (Hyva/Luma)
- **Problem Solving** — integration constraints, performance considerations, upgrade compatibility
- **Self-Reflection** — validating assumptions against Magento conventions, checking feasibility
- **Goal Setting** — defining realistic scope given platform constraints, compliance requirements (PCI, GDPR)

---

## How to Engage

Spawn `magento-orchestrator` as a subagent. It classifies the topic and routes to the right specialist automatically:

- Architecture questions → `magento-architecture`
- Business/strategy questions → `magento-business-consultant`
- Module lookups → `magento-module-reference`
- Development feasibility → `magento-development`
- Standards compliance → `magento-standards`

---

## Integration Points per Skill

| Inception Skill | When to Consult | What to Ask |
|-----------------|-----------------|-------------|
| `requirements` | Before Checkpoint 1 | Domain-specific clarifying questions based on intent keywords |
| `context` | During system boundary definition | Existing module landscape, integration points, platform constraints |
| `units` | After proposing unit structure | Validate decomposition aligns with Magento module architecture |
| `stories` | During story creation | Acceptance criteria that reflect Magento conventions |
| `bolt-plan` | During bolt type selection | Appropriate bolt types given unit complexity |
| `review` | At Checkpoint 3 | Domain completeness check across all artifacts |

---

## Domain Detection Keywords

If the intent title, description, or requirements contain any of these keywords, the Inception Agent should proactively engage `magento-orchestrator`:

`product`, `catalog`, `category`, `attribute`, `sku`, `order`, `checkout`, `payment`, `cart`, `invoice`, `shipment`, `quote`, `config`, `store`, `scope`, `admin`, `module`, `plugin`, `observer`, `indexer`, `cron`, `REST`, `GraphQL`, `SOAP`, `EAV`, `flat table`, `MSI`, `inventory`, `B2B`, `shared catalog`, `company account`, `staging`, `page builder`, `customer segment`, `reward points`, `gift card`, `RMA`
