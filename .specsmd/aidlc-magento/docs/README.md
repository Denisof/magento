# aidlc-magento

Magento 2 specialization of the AI-DLC framework. This flow extends the generic `aidlc` with Magento-specific agent delegation throughout all three phases: Inception, Construction, and Operations.

## What this is

`aidlc` is the generic AI-Driven Development Life Cycle framework. `aidlc-magento` is a drop-in replacement that wires the rubenzantingh Claude Code agent library into every phase, so that real specialized subagents handle Magento-specific work instead of a single generalist context.

## How to activate

Use the `specsmd-magento-*` commands instead of `specsmd-*`:

| Generic | Magento |
|---|---|
| `/specsmd-master-agent` | `/specsmd-magento-master-agent` |
| `/specsmd-inception-agent` | `/specsmd-magento-inception-agent` |
| `/specsmd-construction-agent` | `/specsmd-magento-construction-agent` |
| `/specsmd-operations-agent` | `/specsmd-magento-operations-agent` |

## Key differences from generic aidlc

See `docs/aidlc-diff.md` for a file-by-file breakdown.

The core principle: **specsmd agents own the process, rubenzantingh agents own the Magento execution.**

- specsmd agents manage checkpoints, state, artifacts, and workflow sequencing
- rubenzantingh agents do the domain-specific work (reading code, designing, implementing, reviewing)

## Agent hierarchy

See `docs/agent-hierarchy.md` for the full tree of agents and how they relate.

## unit_type

The key new concept in aidlc-magento is `unit_type` — a field added to every `unit-brief.md` frontmatter that drives all agent routing in the Construction phase.

| unit_type | Bolt type | Primary agent |
|---|---|---|
| `module` | ddd | magento-module-developer |
| `feature` | ddd | magento-feature-developer |
| `model` | ddd | magento-model-developer |
| `api` | simple | magento-api-developer |
| `admin-ui` | simple | magento-ui-component-developer |
| `cron` | simple | magento-cronjob-developer |
| `frontend-hyva` | simple | magento-theme-developer |
| `frontend-luma` | simple | magento-theme-developer |
| `catalog` | ddd | magento-module-developer + catalog-analyst (context) |
| `orders` | ddd | magento-module-developer + order-analyst (context) |
| `configuration` | simple | magento-module-developer + configuration-analyst (context) |

One intent can have multiple units of different types. Each unit is independently routed during construction.
