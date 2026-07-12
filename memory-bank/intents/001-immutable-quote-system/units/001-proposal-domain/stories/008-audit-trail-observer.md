---
id: 008-audit-trail-observer
unit: 001-proposal-domain
intent: 001-immutable-quote-system
story_type: module
status: complete
priority: must
created: '2026-07-11T20:40:00Z'
assigned_bolt: 003-proposal-domain
implemented: true
depends_on:
  - 007-domain-events
---

# Story: 008-audit-trail-observer

## User Story

**As a** system (compliance/audit stakeholder)
**I want** an observer on the domain events that writes one structured JSON line per action to a dedicated audit log
**So that** every state change and blocked attempt is traceable — who, what, when, IP, result — independent of operational logging (FR-15)

## Acceptance Criteria

- [ ] **Given** any legal state transition (and proposal creation), **When** its domain event is dispatched, **Then** exactly one line is appended to `var/log/sales_proposal_audit.log`, and the line is standalone-parseable JSON (`json_decode` succeeds on the line in a test)
- [ ] **Given** an audit line, **When** parsed, **Then** it contains all five required fields: `who` (actor: `created_by_type` + id, or customer id), `what` (event name/operation + proposal id and relevant context), `when` (ISO 8601 UTC), `ip` (request client IP, or a documented placeholder such as `cli` for cron/CLI contexts), `result` (e.g. `success` / `blocked`)
- [ ] **Given** a `salesproposal_modification_blocked` event (payload type from story 007; dispatched by unit 004), **When** received by this observer, **Then** it is audited with `result: blocked` and the operation + quote_id in `what` — the observer's `events.xml` subscription already covers all seven `salesproposal_*` events
- [ ] **Given** the logger wiring, **When** operational log entries are written elsewhere in the module, **Then** they go to a separate operational log file — the audit file contains audit JSON lines only (verified in an integration test exercising both)
- [ ] **Given** an audit write failure (e.g. unwritable file), **When** a transition occurs, **Then** the observer does not throw into the business flow — the failure is reported to the operational logger and the transition outcome is unaffected

## Technical Notes

- Domain emits, audit listens (FR-15): one observer class subscribed via `etc/events.xml` to all seven event names; observer delegates line-building to a small formatter class (single responsibility, keeps complexity < 10)
- Dedicated PSR-3 channel via di.xml **virtualTypes**: virtual `Monolog\Handler\StreamHandler`-style handler pointing at `var/log/sales_proposal_audit.log` + virtual `Magento\Framework\Logger\Monolog` logger wired into the observer's constructor `LoggerInterface` argument via `<argument>` — no custom logger class needed (unit brief: "PSR-3 dedicated audit logger via virtualType handler")
- Log context arrays, not interpolated strings: `$this->auditLogger->info('audit', $contextArray)` with a formatter/handler emitting pure JSON lines (Monolog `JsonFormatter` on the virtual handler)
- IP from `Magento\Framework\HTTP\PhpEnvironment\RemoteAddress`; when absent (cron/CLI, e.g. expiration sweep) write a deterministic `"ip": "cli"` marker — boundary documented
- `when` comes from the event payload timestamp (story 007) for consistency between event and audit record; ISO 8601 UTC
- Rate-limit rejection auditing (FR-15 mentions it) is wired by unit 002/FR-13 when that seam exists — this observer's format and channel are the reusable mechanism
- Tests same commit: unit tests for the formatter (all five fields, ISO 8601 shape, JSON validity); integration test asserting one line per transition and file separation from the operational log

## Dependencies

### Requires
- 007-domain-events

### Enables
- None within this unit (units 002/004 reuse the audit channel for rate-limit and guard-block records)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Event fired from cron (no HTTP request, no IP) | Line still written with all five fields; `ip` = documented CLI marker, `who` = system/cron actor from the payload |
| Actor context missing on a payload (defensive) | Line written with explicit `"who": "unknown"` rather than dropping the record or throwing |
| Multi-line/newline characters inside `what` (e.g. proposal name) | JSON-encoded escaping keeps the record on a single physical line — one line per record invariant holds |
| Burst of transitions in one request | One line each, in dispatch order — no batching, no dedup |

## Out of Scope

- Log rotation/retention (ops concern per unit brief)
- Dispatching guard-block or rate-limit events (units 004 / 002) — only their audit consumption format is fixed here
- Admin UI for browsing the audit trail
