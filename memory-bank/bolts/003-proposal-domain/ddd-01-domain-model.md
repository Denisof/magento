---
stage: model
bolt: 003-proposal-domain
created: 2026-07-12T01:15:00Z
---

## Static Model: proposal-domain — lifecycle, events, audit, expiry (bolt 003)

Completes unit 001. The bounded context is modeled in bolt 001, the persistence view in
bolt 002; this artifact models **behavior**: who may change a proposal's state, what the
world hears when it happens, and what is written down about it.

### Prior decisions in force (decision index)

- **ADR-005** — anything that caches state on an instance must implement
  `ResetAfterRequestInterface`. Applies to the expiry checker if it memoizes.
- **ADR-001** — the preferences for whatever this bolt implements ship in this bolt.
- Bolt 002's design records an explicit cut line: the repository does **not** dispatch
  events, because it cannot tell a domain action from an incidental save. This bolt is
  where that debt is paid — and the reason the seam belongs to the StateMachine.

### The lifecycle (FR-3)

```text
        ┌──────── revoked ◄────────┐
        │                          │
      draft ──────► open ──────► activated ──────► ordered
                      │
                      └───────► expired
```

Legal transitions — the complete matrix, and nothing else:

| From | May become |
|---|---|
| `draft` | `open`, `revoked` |
| `open` | `activated`, `revoked`, `expired` |
| `activated` | `ordered` |
| `ordered` | — (terminal) |
| `revoked` | — (terminal) |
| `expired` | — (terminal) |

Self-transitions are **not** legal. `open → open` throws. Idempotency of *re-enable*
(FR-6) is a service-layer concern — a customer clicking "enable" twice must not be
served by silently no-op'ing a state change, because that would make the state machine
lie about what happened. The materializer decides "already activated ⇒ just switch the
cart back"; the machine never pretends.

### Domain Services

**StateMachine** — the sole writer of `status`.

- `transition(ProposalInterface $proposal, string $target, TransitionContext $context): ProposalInterface`
- Rejects anything outside the matrix with `InvalidTransitionException`, naming both
  states, and **the stored status is unchanged**.
- Rejects a target the matrix doesn't know (garbage string) and a *source* it doesn't
  know (a corrupt stored status) — a proposal is never silently "repaired".
- Order of operations matters and is part of the model: **validate → stamp → persist →
  dispatch**. The event is dispatched only after the repository has committed. A
  listener that hears `salesproposal_activated` must be able to load the proposal and
  find it activated; and if persistence fails, the world must not have been told a lie.
- Stamps the transition's timestamp where the aggregate carries one: `activated_at` on
  `open → activated` (bolt 001 invariant 6: `activated_at` set ⇔ activated/ordered).

**TransitionContext** — value object carrying *who* and *why*: actor id, actor type
(`admin` / `integration` / `customer` / `system`), and optional metadata (e.g. `order_id`
on `→ ordered`, `quote_id` on `→ activated`). It exists so the state machine, the events,
and the audit trail all agree on the actor without any of them reaching for a session or
a superglobal. The cron passes a `system` actor; that is why an unattended sweep still
produces a meaningful audit line.

**ExpiryChecker** — the shared read-time predicate:

`isExpired(p) = p.status === open && p.expires_at !== null && p.expires_at <= now(UTC)`

One place, three consumers: this bolt's cron (which persists the consequence), unit 002's
enable pre-check, and unit 004's guard/display. It is a *pure predicate* — **it never
writes status**. Only the cron, through the StateMachine, persists `expired`.

Why derive at read time at all, when a cron already flips the flag: because between the
moment a proposal expires and the moment the cron next runs, the stored status still says
`open`. Without derivation, a customer could enable a proposal that had already expired —
a window of up to one cron interval in which the negotiated price the business withdrew
is still purchasable. The stored flag is for querying; the predicate is for deciding.

### Domain Events (FR-14) — typed payloads, never raw arrays

| Event | Trigger | Payload |
|---|---|---|
| `salesproposal_created` | aggregate first persisted (`draft`) | proposal_id, customer_id, actor, occurred_at |
| `salesproposal_opened` | `draft → open` | proposal_id, actor, occurred_at |
| `salesproposal_activated` | `open → activated` | proposal_id, quote_id, actor, occurred_at |
| `salesproposal_ordered` | `activated → ordered` | proposal_id, quote_id, order_id, actor, occurred_at |
| `salesproposal_revoked` | `draft`/`open` → `revoked` | proposal_id, actor, occurred_at |
| `salesproposal_expired` | `open → expired` | proposal_id, expires_at, actor (system), occurred_at |
| `salesproposal_modification_blocked` | the guard refuses a mutation (unit 004 dispatches; payload owned here) | quote_id, proposal_id, operation, actor, occurred_at |

Each transition dispatches **exactly once**, after commit. `occurred_at` is set once, on
the payload, and is what the audit record uses — so the event and its audit line can never
disagree about when something happened.

Magento's event manager takes an array; the payload object is passed under a single key,
so observers receive a typed object rather than a bag of strings.

### Audit Trail (FR-15) — the domain emits, the audit listens

One observer, subscribed to all seven events, writing **one JSON line per action** to
`var/log/sales_proposal_audit.log` — separate from the operational log, because they are
read by different people for different reasons: operations reads errors, compliance reads
history.

Five fields, always present:

| Field | Source | Notes |
|---|---|---|
| `who` | payload actor | `admin:7`, `customer:42`, `integration:erp`, `system:cron`; `unknown` rather than dropping a record |
| `what` | event name + proposal id + context | includes `operation` and `quote_id` for blocked attempts |
| `when` | payload `occurred_at` | ISO 8601, UTC |
| `ip` | `RemoteAddress`, or `cli` | cron/CLI has no client IP; the marker is deliberate, not a blank |
| `result` | `success` \| `blocked` | blocked-modification attempts are audit records too |

**The audit must never break the business flow.** If the log file cannot be written, the
observer reports to the operational logger and returns; a transition is not rolled back
because a log line failed. (An audit-critical deployment would invert this — that is a
deliberate, documented trade-off, not an oversight.)

The blocked-attempt line is the one that earns its keep in support: "why can't I edit my
cart?" is answered by a record naming the quote, the proposal, the operation, and the
time.

### Invariants added by this bolt

1. `status` is written by `StateMachine::transition()` and by nothing else.
2. An event is dispatched **iff** a transition committed. No event on failure; no
   silent transition without an event.
3. Every event produces exactly one audit line; a blocked attempt produces one too.
4. A proposal's expiry is *decided* by `ExpiryChecker` and *persisted* by the cron —
   never the other way round, and never by two different rules.

### Ubiquitous Language (additions)

- **Transition**: a legal move between statuses; the only way status changes.
- **TransitionContext**: who is doing this, and any facts the event needs.
- **Derived expiry**: expired-in-fact though the stored status still says `open`,
  because the cron has not run yet.
- **Sweep**: the cron pass that persists derived expiry.
- **Audit line**: one JSON record of one action — who, what, when, IP, result.

### Story Coverage

- ✅ 006-lifecycle-state-machine: matrix, sole writer, ordering, InvalidTransitionException
- ✅ 007-domain-events: the seven typed payloads, dispatch-after-commit
- ✅ 008-audit-trail-observer: the five fields, the separate channel, fail-soft
- ✅ 009-expiration-cron: ExpiryChecker predicate + batched sweep through the StateMachine
