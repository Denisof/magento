---
bolt: 003-proposal-domain
created: 2026-07-12T01:35:00Z
status: accepted
superseded_by: null
---

# ADR-009: Expiry is decided by a predicate and persisted by a cron — two mechanisms, one fact

## Context

A proposal carries `expires_at`. Past that instant it must not be enabled, and it should
show as expired. FR-10 asks for both a stored `expired` status (via cron) and read-time
derivation, which invites an obvious objection: **why two mechanisms for one fact?** Pick
one — either trust the stored status, or always derive it.

The system this replaces had the opposite disease (weakness #6): it derived quote state on
every request from three sources with no caching and no stored value. Reintroducing pure
derivation would repeat that mistake; relying on the stored flag alone introduces a
different, worse one.

## Decision

Both, with a strict division of authority:

- **`ExpiryChecker::isExpired()` decides.** A pure predicate —
  `status === open && expires_at !== null && expires_at <= now(UTC)` — with **no writes and
  no state**. It is the single predicate consumed by the enable pre-check (unit 002), the
  guard/display path (unit 004), and the cron itself.
- **The cron persists.** It selects candidates with the same rule expressed in SQL and
  transitions each one `open → expired` **through the StateMachine**, so the change gets its
  event and its audit line like any other transition. It never writes the status column
  directly, and never mass-UPDATEs.

Neither side may invent its own boundary: both use `<=` against UTC, and `expires_at` is
stored UTC (bolt 002) so the SQL predicate and the PHP predicate compare the same values.

## Rationale

**Why the stored status is not enough.** Between the instant a proposal expires and the
next cron tick, the stored status still says `open`. With a 5-minute schedule that is a
window of up to five minutes in which a customer can enable a proposal whose negotiated
price the business has already withdrawn — and, because activation materializes a locked
cart, that price then survives into a real order. The stored flag is *eventually* right;
"eventually" is not a property you want guarding money.

**Why derivation alone is not enough.** The status is what makes the data *queryable*: the
account listing filters on it, the cron sweeps on it, and both are index-backed
(`(status, expires_at)`, per bolt 002). A derived-only design cannot express "show me this
customer's expired proposals" without scanning and computing in PHP — precisely the
uncached-recomputation pattern the technical test criticizes.

So: **the stored flag is for querying; the predicate is for deciding.** That sentence is
the whole decision, and it is why the two mechanisms are not redundant.

The risk of two mechanisms is that they *disagree*. That is contained by construction: one
predicate object, one boundary rule (`<=`, UTC), and the cron persisting through the same
state machine as everything else — so an expiry is a first-class transition with an event
and an audit line, not a quiet UPDATE that observers never hear about.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Stored status only (cron flips it) | One mechanism; simple | Up to one cron interval in which an expired, withdrawn price is still purchasable — and it materializes into a locked cart and a real order | The whole point of the module is that a withdrawn price cannot be bought |
| Derived only (no stored `expired`) | Always correct; nothing to sync | Cannot index or query "expired"; listing and sweeps degrade to scan-and-compute — the exact weakness (#6) this project was written to fix | Reintroduces the defect being graded |
| Cron mass-UPDATEs the status column | Fast | Bypasses the state machine: no event, no audit line, and a second writer of `status` — the invariant this whole unit rests on | Breaks FR-3, FR-14, FR-15 in one query |
| Shorter cron interval (every minute) to shrink the window | Simpler than a predicate | Shrinks the hole; does not close it. A 60-second window on a negotiated price is still a hole, and it costs 5× the sweeps | Mitigation, not a fix |

## Consequences

### Positive

- An expired proposal can never be enabled, regardless of when the cron last ran
- Listings and sweeps stay index-backed and cheap
- Every expiry is an auditable, observable transition — not a silent data change

### Negative

- Two expressions of one rule (PHP predicate + SQL predicate) that must stay in step.
  Contained by: identical `<=`/UTC semantics, both derived from the same stored column,
  and a boundary test suite (exactly-now, one-second-before, NULL, store-timezone offset).
- A proposal can be "expired in fact, `open` in the row" for up to one cron interval. That
  is *by design* and safe — every decision path consults the predicate — but anyone reading
  the table directly must know it.

### Enforcement (added after the Stage 5 security review)

The first implementation left this decision **enforced by convention**: the predicate
existed, but `StateMachine` never consulted it, so `open → activated` was unconditionally
legal and the guarantee rested on every future caller remembering a pre-check. A single
forgetful call site in unit 002 or 004 would have activated a withdrawn price into a locked
cart and from there into a real order — the exact outcome this ADR claims to prevent.

`StateMachine::transition()` now asserts `!ExpiryChecker::isExpired($proposal)` on the
activation path and throws `InvalidTransitionException` otherwise. **The rule lives in the
one class that writes status, not in the callers.** Only activation is refused:
`open → expired` is how the sweep records the fact, and `open → revoked` must remain open to
a sales rep withdrawing an offer the cron has not yet caught.

### Risks

- Someone adds a new consumer that checks `status === 'expired'` instead of calling
  `ExpiryChecker` → it would wrongly treat a not-yet-swept proposal as live for *display*.
  The dangerous case (activation) is now structurally impossible, but display and listing
  code should still consume the predicate.
- Cron race (two runs, same proposal): the loser gets `InvalidTransitionException` (the row
  is already `expired`, and `expired` is terminal). That is logged and skipped, never a
  crash and never a reason to relax the matrix (ADR-008).

## Related

- **Stories**: 009-expiration-cron, 006-lifecycle-state-machine (this bolt); 006-enable-endpoint-delegation (unit 002 — consumes the predicate); 001-cart-lock-guard-service (unit 004)
- **Requirements**: FR-10 (expiration), FR-3 (state machine is the sole status writer), NFR Performance (index-backed sweep)
- **Previous ADRs**: ADR-008 (why the cron's race-loser must not be "fixed" by allowing self-transitions), bolt 002's `(status, expires_at)` index — reordered for exactly this predicate
