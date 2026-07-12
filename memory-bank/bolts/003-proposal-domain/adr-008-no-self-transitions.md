---
bolt: 003-proposal-domain
created: 2026-07-12T01:35:00Z
status: accepted
superseded_by: null
---

# ADR-008: Self-transitions are illegal; idempotency belongs to the service layer

## Context

FR-6 requires **re-enable to be idempotent**: a customer who clicks "enable" twice, or
whose browser retries the POST, must not end up with two materialized quotes. The
proposal is already `activated`, and the natural-looking implementation is to let
`StateMachine::transition($proposal, STATUS_ACTIVATED)` quietly succeed as a no-op when
the proposal is already in that state.

The transition matrix has no `activated → activated` entry, so as designed that call
throws `InvalidTransitionException`. The first person to hit that exception while wiring
the enable endpoint will be tempted to "fix" it by adding self-transitions to the matrix.

## Decision

Self-transitions stay out of the matrix. `transition($p, $p->getStatus())` throws
`InvalidTransitionException`, always.

Idempotency is implemented **one layer up**, in the service that owns the use case: the
materializer checks "is this proposal already activated?" and, if so, switches the
existing materialized cart back to active and returns — **without calling the state
machine at all**, because no state change is occurring.

## Rationale

A state machine's contract is that a successful `transition()` means *a transition
happened*. If it can silently succeed while changing nothing, that contract is void, and
three things break at once:

1. **The event lies.** Step 4 of `transition()` dispatches `salesproposal_activated`. A
   no-op self-transition would fire an activation event for an activation that did not
   occur — and every observer, including the audit trail, would believe it.
2. **The audit trail lies.** FR-15 says every state change is recorded. A double-click
   would produce two `activated` audit lines with two different timestamps, and a
   compliance reader could not tell which one was real.
3. **The bug becomes invisible.** `draft → draft`, `ordered → ordered`, or a garbage
   status compared against itself would all become silently legal. The matrix stops being
   a specification and becomes decoration.

Making the machine strict forces the *ambiguity* to be resolved where the domain
knowledge actually lives. "The customer pressed enable twice" is a use-case fact, not a
state-machine fact, and the materializer is the only thing that knows what the right
response is (reuse the cart — don't build a second one).

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Allow self-transitions as no-ops | Callers can be naive; re-enable "just works" | Fires a spurious event and writes a false audit line for a non-event; makes the matrix unenforceable; hides genuine bugs (`ordered → ordered` becomes legal) | Destroys the one guarantee the machine exists to provide |
| Allow self-transitions but suppress the event | No false event | Now `transition()` sometimes dispatches and sometimes doesn't, based on hidden state — a worse contract than either alternative; audit still can't distinguish | Special cases in the core invariant |
| A separate `transitionIfNeeded()` method | Explicit at the call site | Two doors into the status field, and the "if needed" one will become the default because it never throws | Undermines "one writer, one rule" |
| Throw a *distinct* exception for self-transitions | Callers could catch it specifically | Encourages catch-and-ignore at call sites — the no-op, just spelled with more code | Same failure, more ceremony |

## Consequences

### Positive

- A successful `transition()` provably means the status changed — events and audit
  records can be trusted 1:1 with reality
- Illegal moves stay illegal: `ordered → ordered` is caught, not silently accepted
- Idempotency is implemented once, visibly, in the layer that understands the use case

### Negative

- Callers must check current state before transitioning when a repeat is plausible
  (enable, and the cron's race-loser case). That is exactly two places, both known.
- A double-clicking customer's second request hits a branch rather than a no-op — slightly
  more code in the materializer, in exchange for an honest state machine

### Risks

- Someone hits `InvalidTransitionException: activated → activated` in the enable flow and
  "fixes" it in the matrix instead of the materializer → this ADR exists precisely to stop
  that, and unit 003's story (004-idempotent-re-enable) states the correct location.
- The expiration cron can lose a race (two runs, same proposal). It must treat
  `InvalidTransitionException` as a *logged, non-fatal* outcome for that row and continue —
  not as a reason to relax the matrix.

## Related

- **Stories**: 006-lifecycle-state-machine (this bolt); 004-idempotent-re-enable (unit 003 — where idempotency actually lives); 009-expiration-cron (the race-loser case)
- **Requirements**: FR-3 (state machine), FR-6 (idempotent re-enable)
- **Previous ADRs**: ADR-007 (why a false event is so costly — observers and audit trust it)
