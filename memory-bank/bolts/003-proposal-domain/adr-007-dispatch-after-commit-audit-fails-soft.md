---
bolt: 003-proposal-domain
created: 2026-07-12T01:35:00Z
status: accepted
superseded_by: null
---

# ADR-007: Events dispatch after commit; the audit trail fails soft

## Context

Two failure-semantics questions the state machine cannot avoid answering, and which
every later unit inherits.

**When is the event dispatched?** A transition both persists a status change and tells
the world about it. Those are two writes to two systems (the database, the event bus),
and they cannot be made atomic without machinery we do not have.

**What happens when the audit write fails?** FR-15 makes the audit trail a compliance
artifact — who/what/when/IP/result for every state change and every blocked attempt. If
the log file is unwritable (disk full, permissions), does the customer's proposal
activation fail?

## Decision

**1. Dispatch after commit.** `StateMachine::transition()` validates, stamps, persists
through the repository, and dispatches the event **only once the save has returned**. If
persistence throws, nothing is dispatched.

**2. The audit observer fails soft.** It wraps its write in a try/catch; a failure is
reported to the *operational* logger and swallowed. A state transition is never rolled
back because a log line could not be written.

## Rationale

**On ordering.** A listener that hears `salesproposal_activated` must be able to load
the proposal and find it activated — dispatching before the commit would hand observers
a proposal whose new status does not exist yet, and would announce transitions that then
failed to persist. Announcing a lie is worse than announcing late.

The accepted cost is the classic dual-write gap: if the process dies between commit and
dispatch, the status changed and no one heard. The fix for that is a transactional
outbox (write the event to a table in the same transaction, relay it asynchronously),
which is real engineering — a table, a relay, a delivery guarantee, at-least-once
semantics and therefore idempotent observers. For a B2B sales-proposal flow at this
volume, the window is small, the blast radius is one missing audit line and one
unfired observer, and the operational log still records the transition. We are declining
the outbox **knowingly**, and this ADR is the record of that — not an oversight to be
discovered later.

**On fail-soft audit.** The question is which failure is worse: a customer who cannot
activate a proposal they legitimately own because the log partition is full, or a
transition that happened without a log line. For a sales proposal, refusing the business
operation is worse — the log failure is an infrastructure problem that operations can
see (it is reported to the operational logger) and fix, while the customer-facing failure
is immediate and inexplicable to them.

**This would be the wrong answer for a regulated financial ledger**, where "no record"
must mean "did not happen". That inversion is a one-line change (rethrow instead of
swallow) and is deliberately noted here so the next person reading it knows the choice
was made, not defaulted into.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Dispatch *before* commit | Observer can veto a transition | Observers see a status that doesn't exist yet; events fire for transitions that then fail to persist; audit records a state change that never happened | Announcing a lie is the worst possible failure for an audit trail |
| Dispatch inside the transaction | Atomic-ish | Observers run inside an open transaction: a slow observer holds locks, and any observer exception rolls back the business operation. An audit log line could abort a sale | Couples unrelated concerns through the transaction boundary |
| Transactional outbox | No lost events, ever | A table, a relay process, at-least-once delivery, idempotent observers — real infrastructure for a small window | Disproportionate at this scale; recorded here as the upgrade path, not built |
| Audit failure aborts the transition | "No record" ⇒ "did not happen" | A full log partition blocks customers from activating proposals they own | Correct for a financial ledger, wrong for this domain — and the inversion is one line if the domain changes |

## Consequences

### Positive

- Observers always see committed state; no phantom transitions are ever announced
- A logging outage degrades observability, not the business
- Complexity stays inside the state machine: four ordered steps, no distributed protocol

### Negative

- An event can be lost if the process dies between commit and dispatch (bounded: one
  transition, and the operational log still shows the save)
- The audit trail is therefore *best-effort*, not *guaranteed* — it must not be sold to a
  compliance stakeholder as the latter

### Risks

- Someone adds an observer that performs a business-critical side effect (e.g. "reserve
  stock on activation") and assumes guaranteed delivery → mitigated by this ADR:
  observers here are for *reacting*, not for completing the transaction. Anything that
  must not be lost belongs inside `transition()`, in the transaction, or behind the
  outbox upgrade.

## Related

- **Stories**: 006-lifecycle-state-machine, 007-domain-events, 008-audit-trail-observer
- **Requirements**: FR-3, FR-14, FR-15
- **Previous ADRs**: ADR-005 (the repository's write paths are what "commit" means here)
