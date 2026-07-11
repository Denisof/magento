---
unit: 001-proposal-domain
intent: 001-immutable-quote-system
started: 2026-07-11T21:05:00Z
---

# Construction Log: 001-proposal-domain

## Entries

- **2026-07-11T21:05:00Z**: 001-proposal-domain started - Stage 1: Domain Model
- **2026-07-11T21:05:00Z**: standards bootstrap — `memory-bank/standards/tech-stack.md`
  and `coding-standards.md` derived from `.claude/CLAUDE.md` (was empty; construction
  context requirement)
- **2026-07-11T21:05:00Z**: note — `.claude/agents/` specialist definitions
  (magento-model-developer etc.) are deleted in the working tree; stage work routed
  to the session's available Magento agents or executed directly by the construction
  agent with skills context
- **2026-07-11T21:18:00Z**: T&C gap caught by user at Stage 1 checkpoint — restored
  per APPROACH §3 (`terms_accepted_at`, `activated_at`, `custom_fees` JSON,
  `ProposalException` hierarchy) across requirements, domain model, stories
- **2026-07-11T21:20:00Z**: 001-proposal-domain stage-complete - domain-model →
  technical-design (checkpoint approved)
- **2026-07-11T21:30:00Z**: 001-proposal-domain stage-complete - technical-design →
  adr-analysis (checkpoint approved)
- **2026-07-11T21:35:00Z**: 001-proposal-domain stage-complete - adr-analysis →
  implement (3 ADRs created, decision index initialized)
- **2026-07-11T21:55:00Z**: 001-proposal-domain stage-complete - implement → test.
  Branch `feature/immutable-quote-system` created; `.gitignore` added (repo had
  none); 14 PHP files + 4 XML + 2 composer.json across both modules.
  Verified: module:status (Api sequenced first), setup:upgrade green,
  setup:di:compile green (extension interfaces generated), phpcs PSR-12 clean.
  Fix during verification: Magento TypeProcessor requires explicit `@return`
  docblocks on `getExtensionAttributes()` (native return types are not read) —
  added to both data interfaces.
  Decision: PK column is `entity_id` (sales_order precedent), item FK stays
  `proposal_id`; domain model updated.
  Commits: 7f4de02 (Api), e71c6ad (implementation skeleton), 1fdbf5f (docs)
- **2026-07-11T22:15:00Z**: 001-proposal-domain completed - All 5 stages done.
  Tests: 8/8 unit tests green (exception hierarchy), PSR-12 clean, di:compile green.
  Reviews: standards → no blocking findings; security → 2 HIGH (mass assignment via
  data-interface setters bound as webapi DTOs; IDOR on `self`-resource customer
  reads). Neither is fixable at the contract layer — both converted into ADR-004 plus
  binding acceptance criteria on unit 002 stories 001/002/005 (incl. a required
  hostile-body API test). Also fixed: stale `magento/module-quote` line in ddd-02.
  bolt-complete.cjs run (needed `npm i fs-extra js-yaml` first — not installed).
  Stories 001-module-skeletons + 002-di-preferences-and-acl-root → complete.
