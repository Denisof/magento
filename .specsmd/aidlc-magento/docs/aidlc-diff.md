# aidlc-magento vs aidlc: Changes

Summary of every file modified from the base `aidlc` flow.

---

## New files

| File | Purpose |
|---|---|
| `docs/README.md` | Overview of aidlc-magento |
| `docs/agent-hierarchy.md` | Full agent tree and phase mapping |
| `docs/aidlc-diff.md` | This file |

---

## Modified files

### `agents/inception-agent.md`

- Added **Magento Agent Delegation** section listing which subagents to invoke per skill
- Added domain detection logic for requirements gathering
- Added unit_type assignment guidance for units decomposition

### `agents/construction-agent.md`

- Added **Magento Agent Delegation** section with unit_type routing table
- Added instruction to read unit_type from unit-brief.md and route accordingly
- Added Stage 5 always-delegates to code-reviewer, security-analyst, performance-analyst

### `agents/operations-agent.md`

- Added **Magento Agent Delegation** section
- Build delegates to magento-deployment-engineer
- Verify delegates to magento-performance-analyst + magento-security-analyst
- Monitor delegates to magento-performance-analyst + cache-analyst + index-analyst

### `context-config.yaml`

- Added Magento-specific optional context files for construction agent:
  - `standards/magento-module-structure.md`
  - `standards/magento-coding-standards.md`

### `templates/inception/unit-brief-template.md`

- Added `unit_type` field to frontmatter (required)
- Added `unit_type` value reference with all valid values

### `templates/construction/bolt-types/ddd-construction-bolt.md`

- Added **Agent Routing (Magento)** section at the end
- Defines which agent handles Stage 1, Stage 2, Stage 4, Stage 5
- Stage 5 always runs code-reviewer + security-analyst + performance-analyst in parallel
- Stages 2 and 4 route by unit_type

### `templates/construction/bolt-types/simple-construction-bolt.md`

- Added **Agent Routing (Magento)** section at the end
- Stage 1 (Plan) has no delegation — planning only
- Stage 2 (Implement) routes by unit_type
- Stage 3 (Test) always runs code-reviewer, with security/performance added by type

### `skills/inception/requirements.md`

- Added **Step 0: Domain Detection** before Checkpoint 1
- Detects domains from intent title/description
- Spawns matching ecommerce analysts in parallel
- Analysts read existing codebase and return domain-specific questions
- Questions merged into Checkpoint 1

### `skills/inception/units.md`

- Added **Step 5b: Unit Type Assignment** after unit structure is proposed
- Each unit gets an explicit unit_type in its unit-brief.md frontmatter
- Spawns magento-module-developer or magento-feature-developer to validate boundaries
- unit_type drives bolt type selection and construction agent routing

### `skills/inception/bolt-plan.md`

- Expanded unit_type → bolt_type routing table with all Magento unit types

### `skills/construction/bolt-start.md`

- Added **Step 4b: Magento Agent Delegation** between Load Context and Execute Stage
- Reads unit_type from unit-brief.md
- Looks up routing table, invokes appropriate top-tier agent as subagent
- Passes bolt artifacts + unit context + coding standards to agent
- Agent returns implementation; output written to bolt folder

### `skills/operations/build.md`

- Added **Magento Build Delegation** section
- Delegates pre-build validation and build execution to magento-deployment-engineer
- deployment-engineer cascades to environment-engineer + security-analyst

### `skills/operations/verify.md`

- Added **Magento Verification Delegation** section
- Delegates performance checks to magento-performance-analyst
- Delegates security checks to magento-security-analyst
- Results merged into verification report

### `skills/operations/monitor.md`

- Added **Magento Monitoring Delegation** section
- Delegates monitoring setup to magento-performance-analyst
- performance-analyst cascades to cache-analyst + index-analyst for Magento-specific monitoring
