---
stage: test
bolt: 003-proposal-domain
created: 2026-07-12T09:00:00Z
---

## Test Report: proposal-domain — lifecycle, events, audit, expiry (bolt 003)

### Summary

| Check | Result |
|---|---|
| Unit tests | **114/114 passed**, 352 assertions |
| Integration tests | **41/41 passed**, 223 assertions (19 new + 22 from bolt 002) |
| PSR-12 | clean, exit 0, no suppressions |
| `setup:upgrade` / `setup:di:compile` | green |
| Standards review | 1 moderate (clock drift) — **fixed** |
| Security review | **1 CRITICAL (expiry not enforced) — fixed**, 2 medium — fixed, 2 for later units — propagated |

### The guarantees, actually proven

**The 6×6 matrix is exhaustive** — 36 pairs, 6 legal, 30 illegal, every one asserted.
Legal moves persist *and* dispatch; illegal moves expect `save()` and `dispatch()`
`never()`. Self-transitions throw for all six statuses (ADR-008).

**Dispatch-after-commit (ADR-007) is proven, not asserted.** An integration test registers
a *real* observer (merged into Magento's event config, invoked through the framework's own
Manager → Invoker chain) that **reloads the proposal from the database during the event**
and asserts it already carries the new status. That is the difference between an audit
trail and a rumour. The negative case is equally pinned: when the save fails, the event
manager is expected `never()` to be called.

**The audit trail was exercised through the real logger wiring**, producing real lines:

```json
{"who":"admin:7","what":{"event":"salesproposal_opened","proposal_id":5269},"when":"2026-07-12T08:48:52+00:00","ip":"cli","result":"success"}
{"who":"customer:42","what":{"event":"salesproposal_ordered","proposal_id":5277,"quote_id":6300,"order_id":8811},"when":"2026-07-12T08:48:53+00:00","ip":"cli","result":"success"}
{"who":"system:cron","what":{"event":"salesproposal_expired","proposal_id":3248,"expires_at":"2026-07-12 07:48:50"},"when":"2026-07-12T08:48:50+00:00","ip":"cli","result":"success"}
```

Log separation is asserted (operational entries never reach the audit file), and fail-soft
is proven by `chmod 0444`-ing the file: the transition still commits, no line is written,
and the failure surfaces on the operational channel.

**Log injection, attacked at the right place.** The test agent noticed that the *proposal
name never reaches the audit record* — `AuditRecordBuilder` composes `what` from the event
name, the proposal id and the payload's own context. So a hostile name has nowhere to
appear, and testing it would have proved nothing. The real vector is the one
caller-supplied string that does reach the line: the **integration actor id**, which lands
inside `who`. A forged JSON record injected there survives as escaped text inside the
string, on one physical line, with `what.event` still the true event — the forgery does not
parse as a record.

### Issues found and fixed

**1. [CRITICAL] The expiry guarantee was enforced by convention, not by code.**
ADR-009 says the predicate decides expiry and the cron merely records it — but
`StateMachine`, *the sole writer of status*, never consulted `ExpiryChecker`.
`open → activated` was unconditionally legal. Between a proposal expiring and the 5-minute
sweep, its row still says `open`: any caller in unit 002 or 004 that forgot a pre-check
would have activated a **price the business had already withdrawn**, materialized it into a
locked cart, and from there into a real order — precisely the outcome the ADR claims to
prevent, and the outcome the whole module exists to prevent.

Fixed structurally: `transition()` now refuses activation of an expired proposal. Only
activation — `open → expired` is how the sweep records the fact, and `open → revoked` must
stay open to a rep withdrawing an un-swept offer. ADR-009 updated with an Enforcement
section. **The rule lives in the one class that writes status, not in the callers.**

**2. [MEDIUM] Two clock reads, one transition.** `activated_at` was stamped before the save
and the event's `occurred_at` read again *after* it — separated by a DB transaction. A save
straddling a second boundary would put one time on the row and a different one in the audit
line describing it. (The class docblock claimed they were the same read.) Now read once and
threaded through; the regression test advances the clock between reads.

**3. [MEDIUM] The audit trail had an evasion primitive.** `JSON_THROW_ON_ERROR` plus the
fail-soft observer meant an unencodable value would make the **whole record vanish** — send
bytes that will not encode, and your action goes unrecorded. Now
`JSON_INVALID_UTF8_SUBSTITUTE` with a last-resort marker line: a bad field degrades, the
record survives. *A record with one mangled field still says who did what and when; no
record says nothing at all.*

**4. [MEDIUM] Cron log-flood.** A stuck row was re-fetched and re-logged on every iteration:
a hundred corrupt rows would have written ~100,000 error lines in one tick and drowned the
operational log for everything else. Each row now gets one attempt per sweep, and the sweep
stops with a single summary warning when a whole page is rows it has already failed on.

**5. [defensive] Audit key collision.** A future payload carrying an `event` or
`proposal_id` key in its context could have renamed the action it was reporting. The fixed
identifiers now win (array union, not `array_merge`).

### Propagated to the units that must enforce them

- **Actor spoofing** (security review): `TransitionContext::admin()` is a plain factory —
  nothing in the domain layer stops a caller claiming to be `admin:1`. The audit trail's
  `who` is only as trustworthy as the layer that builds the context. Binding acceptance
  criteria added to **unit 002 story 001** (actor from `UserContextInterface`/session only,
  never from a request body; API test proving a customer-plane request cannot forge an
  admin-typed record).
- **The `operation` string** in blocked-attempt events reaches the audit log. Binding
  criterion added to **unit 004 story 003**: it must come from a fixed guard-defined enum,
  never raw request input.
- **Audit log rotation** is an ops concern (no rotation is configured). Noted for
  IMPROVEMENTS.md; the FR-13 rate limiter is what bounds the blocked-attempt event volume
  that could otherwise grow the file.

### A near-miss worth recording: the EXPLAIN that looked like a bug

The cron's candidate query initially planned as `key=PRIMARY`, not
`SALES_PROPOSAL_STATUS_EXPIRES_AT` — which looks exactly like the classic
`ORDER BY id … LIMIT n` index loss. It was checked against volume before anything was
changed:

| rows in `sales_proposal` | plan |
|---|---|
| 421 | `key=PRIMARY`, `type=index` |
| 1,000 – 10,000 | `key=SALES_PROPOSAL_STATUS_EXPIRES_AT`, `type=range` |
| 50,000 (`EXPLAIN ANALYZE`) | index range scan, **2 rows actually read** |

A small-table artifact, not a defect: at a few hundred rows a PK walk in sort order costs
about what a range scan plus filesort costs, so the optimizer avoids the sort. The test now
seeds 2,000 rows and asserts **both** `key` and `type` — testing the index rather than the
optimizer's indifference. The bolt-002 index reordering is vindicated at the volume where
it matters.

### Acceptance Criteria Validation

**006-lifecycle-state-machine** — ✅ full 36-pair matrix; illegal moves leave the DB row
unchanged (reloaded and asserted); corrupt stored status refused, never repaired; no event
on failed save; sole-writer invariant verified by grep (`StateMachine.php:87` is the only
production caller of `setStatus()`).

**007-domain-events** — ✅ seven typed payloads; each transition dispatches exactly once
with the right name and payload type; no raw arrays cross the event boundary.

**008-audit-trail-observer** — ✅ one parseable JSON line per action with all five fields;
`ip: cli` under cron; `who: system:cron` for the sweep; separate channel proven; fail-soft
proven with an unwritable file; log injection closed.

**009-expiration-cron** — ✅ exactly the overdue `open` proposals expire (draft/activated/
future/NULL untouched); paging beyond page size expires all of them (re-query, no skipped
rows); one failing row does not abort the sweep and is logged once with its cause; the
candidate query uses `SALES_PROPOSAL_STATUS_EXPIRES_AT` (`type=range`); boundary tests
cover exactly-now, one-second-either-side, NULL, and store-timezone-vs-UTC.

### Environment notes for the next bolt

- **The integration sandbox caches `events.xml`/`di.xml`.** Its config cache was built in
  bolt 002, before `events.xml` existed, so `getObservers()` returned `[]` and every audit
  test failed with *zero lines and no error* — the worst kind of failure. **Any bolt that
  adds or changes `events.xml` or `di.xml` must `rm -rf dev/tests/integration/tmp/sandbox-*/var/cache/*`
  or its integration tests will lie.**
- The audit log is written to the **real** `var/log/`, not the sandbox (core's `Base`
  handler resolves against `BP`). The harness snapshots and restores it (content and
  permission bits), so runs are repeatable.

### Verdict

Bolt 003 complete — and with it, **unit 001**. The lifecycle is enforced where it can't be
forgotten: one class writes status, one predicate decides expiry, one observer records
history, and the event that announces a change cannot fire for a change that didn't happen.
The reviews paid for themselves again: the critical finding was a guarantee the
documentation claimed and the code did not keep.
