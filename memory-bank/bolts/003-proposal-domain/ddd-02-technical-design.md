---
stage: design
bolt: 003-proposal-domain
created: 2026-07-12T01:25:00Z
---

## Technical Design: proposal-domain — lifecycle, events, audit, expiry (bolt 003)

### Architecture

```text
       callers (unit 002 services, unit 003 materializer, this bolt's cron)
                                  │
                                  ▼
                    Model\Proposal\StateMachine          ← the ONLY status writer
                    ├── validate against TRANSITIONS matrix  → InvalidTransitionException
                    ├── stamp (activated_at)
                    ├── persist via ProposalRepositoryInterface   (bolt 002)
                    └── dispatch typed event  ── ManagerInterface ──┐
                                                                    │
   Model\Expiry\ExpiryChecker  (pure predicate, no writes)          │
        ▲            ▲                                              ▼
        │            │                              Observer\AuditTrailObserver
   Cron\ExpireProposals   unit 002 / unit 004        (subscribes to all 7 events)
   (batched sweep, uses StateMachine)                        │
                                                             ▼
                                       Logger\AuditLogger (virtualType)
                                       → Logger\AuditHandler → Logger\AuditFormatter
                                       → var/log/sales_proposal_audit.log (one JSON line)
```

### Class plan (`Vendor\SalesProposal`)

**`Model\Proposal\StateMachine`**

```php
private const TRANSITIONS = [
    STATUS_DRAFT     => [STATUS_OPEN, STATUS_REVOKED],
    STATUS_OPEN      => [STATUS_ACTIVATED, STATUS_REVOKED, STATUS_EXPIRED],
    STATUS_ACTIVATED => [STATUS_ORDERED],
    STATUS_ORDERED   => [],
    STATUS_REVOKED   => [],
    STATUS_EXPIRED   => [],
];

public function transition(
    ProposalInterface $proposal,
    string $target,
    TransitionContext $context
): ProposalInterface
```

Order of operations — the model's rule, made executable:

1. **validate** — unknown source status (corrupt row) or target not in
   `TRANSITIONS[source]` ⇒ `InvalidTransitionException` naming both states. Self-
   transitions fall out of this naturally (a status is never in its own allow-list).
2. **stamp** — `activated_at` on `open → activated`; `order_id` from the context on
   `→ ordered`; `materialized_quote_id` is set by the materializer *before* it calls the
   machine (the machine never invents linkage).
3. **persist** — `repository->save()`. If this throws, it is already a
   `CouldNotSaveException` with the cause chained; the machine lets it propagate and
   **dispatches nothing**.
4. **dispatch** — `eventManager->dispatch($eventName, ['payload' => $payload])`, exactly
   once, only now.

Cyclomatic complexity stays trivial: one matrix lookup, one guard clause. No if/else
ladder per transition.

**`Model\Proposal\TransitionContext`** — immutable value object:
`actorType` (`admin|integration|customer|system`), `actorId` (int|string),
`metadata` (array — `order_id`, `quote_id`, `operation`). Static named constructors
(`::admin(int $id)`, `::customer(int $id)`, `::system(string $process)`) so callers can't
assemble a half-filled actor.

**`Model\Event\*Payload`** — one small readonly-style class per event (7), each exposing
typed getters and `getOccurredAt(): string` (ISO 8601 UTC, set once at construction).
A shared `AbstractProposalEventPayload` holds proposal id + actor + occurred_at; the
specific ones add `quote_id` / `order_id` / `expires_at` / `operation`.
Dispatched under a single `payload` key so observers receive an object, not a bag.

**`Model\Expiry\ExpiryChecker`**

```php
public function isExpired(ProposalInterface $proposal): bool
{
    return $proposal->getStatus() === ProposalInterface::STATUS_OPEN
        && $proposal->getExpiresAt() !== null
        && $proposal->getExpiresAt() <= $this->nowUtc();
}
```

`nowUtc()` from injected `Magento\Framework\Stdlib\DateTime\DateTime::gmtDate()` — never
`date()`/`time()`, never a store-timezone value. `expires_at` is stored UTC (bolt 002), so
this is a string comparison of two `Y-m-d H:i:s` UTC values: correct, and index-compatible
with the SQL predicate the cron uses, so the two can never disagree about the boundary.
**Pure predicate — no writes, no memoization** (so no `ResetAfterRequestInterface` needed;
ADR-005's rule is satisfied by having no state at all).

**`Cron\ExpireProposals`** — thin orchestrator:

- Candidate query via `getList(SearchCriteria)`: `status = open AND expires_at <= now(UTC)`,
  page size N (injected, default 100), sorted by `entity_id`.
  Backed by `SALES_PROPOSAL_STATUS_EXPIRES_AT` — the index bolt 002 reordered for exactly
  this predicate.
- Loop: fetch a page → transition each via `StateMachine` with
  `TransitionContext::system('cron')` → **re-query** (not offset-paging: each transition
  removes the row from the candidate set, so offsets would skip rows).
- **One bad row never aborts the sweep**: each transition is individually try/caught, the
  failure logged to the *operational* logger with the chained cause, and the loop
  continues. A safety bound on iterations prevents an infinite loop if a row somehow
  refuses to leave the candidate set.
- Declared in `etc/crontab.xml`, group `default`, every 5 minutes.

**Audit — and the one place the story's plan does not survive contact with the framework**

The story assumed a pure virtualType wiring with Monolog's `JsonFormatter`. That does not
work as written, for two reasons found by reading the framework:

1. `Magento\Framework\Logger\Handler\Base::__construct()` **hardcodes**
   `$this->setFormatter(new LineFormatter(...))` (framework/Logger/Handler/Base.php:60).
   di.xml can only pass constructor arguments — it cannot call `setFormatter()`. So a
   virtualType of `Base` will always emit `[timestamp] channel.INFO: message [] []`, not
   a JSON line.
2. Monolog's own `JsonFormatter` would serialize the *whole record*
   (`{"message":…,"context":{…},"level":…}`), burying our five fields inside `context`.
   The acceptance criterion says the five fields are *in the line*.

So this bolt ships two tiny classes instead:

- **`Logger\AuditFormatter implements Monolog\Formatter\FormatterInterface`** —
  `format(array $record): string` returns `json_encode($record['context']) . "\n"`.
  One record, one line, exactly the five fields at top level. `formatBatch()` maps over it.
- **`Logger\AuditHandler extends Magento\Framework\Logger\Handler\Base`** —
  `$fileName = '/var/log/sales_proposal_audit.log'`, `$loggerType = Logger::INFO`,
  constructor calls `parent::__construct(...)` then `$this->setFormatter(new AuditFormatter())`.

Then the wiring is declarative as intended:

```xml
<virtualType name="Vendor\SalesProposal\Logger\AuditLogger" type="Magento\Framework\Logger\Monolog">
    <arguments>
        <argument name="name" xsi:type="string">salesProposalAudit</argument>
        <argument name="handlers" xsi:type="array">
            <item name="audit" xsi:type="object">Vendor\SalesProposal\Logger\AuditHandler</item>
        </argument>
    </arguments>
</virtualType>
<type name="Vendor\SalesProposal\Observer\AuditTrailObserver">
    <arguments>
        <argument name="auditLogger" xsi:type="object">Vendor\SalesProposal\Logger\AuditLogger</argument>
    </arguments>
</type>
```

The audit channel is therefore **separate by construction**, not by convention: it has its
own handler and its own file, and nothing else writes to it.

**`Observer\AuditTrailObserver implements ObserverInterface`** — subscribed in
`etc/events.xml` to all seven `salesproposal_*` events. Reads the typed payload, delegates
line-building to **`Model\Audit\AuditRecordBuilder`** (single responsibility, keeps the
observer at complexity 1), and calls
`$this->auditLogger->info('audit', $record)` — **context array, never an interpolated
string** (project standard).

`AuditRecordBuilder::build(payload, result): array` produces exactly:

```json
{"who":"customer:42","what":{"event":"salesproposal_activated","proposal_id":7,"quote_id":31},
 "when":"2026-07-12T01:25:00+00:00","ip":"203.0.113.9","result":"success"}
```

- `who` — `type:id` from the payload actor; `"unknown"` rather than dropping a record.
- `ip` — `Magento\Framework\HTTP\PhpEnvironment\RemoteAddress::getRemoteAddress()`;
  `false`/empty (cron, CLI) ⇒ the literal `"cli"`. Deliberate marker, not a blank.
- `when` — the payload's `occurred_at`, **not** a fresh clock read: the event and its
  audit line must never disagree about when something happened.
- `result` — `blocked` for `salesproposal_modification_blocked`, else `success`.

**Fail-soft**: the observer wraps its write in try/catch. A logging failure is reported to
the *operational* logger and swallowed — a state transition is not rolled back because a
log line could not be written. (An audit-critical deployment would invert this; recorded as
a trade-off in the domain model, not an oversight.)

### di.xml additions (ADR-001 — preferences ship with implementations)

No new *preferences* (the contracts this bolt implements — StateMachine, ExpiryChecker —
are concrete domain services, not Api interfaces; they are injected by class). What ships:
the `AuditLogger` virtualType and the observer's logger argument, above.

### events.xml

Seven `<event name="salesproposal_*">` entries, each with the same observer
(`salesProposalAuditTrail`). One observer, seven subscriptions — adding an eighth event
later means one line, not a new class.

### Security / Compliance

- The audit trail is the compliance artifact: who/what/when/IP/result for every state
  change **and every blocked attempt** (FR-15). Blocked-attempt records are what answer
  "why can't this customer edit their cart?" in support.
- No user input reaches the log unescaped: `json_encode` escapes newlines, so a proposal
  name containing `\n` cannot forge a second audit line (log-injection). Explicitly tested.
- `TransitionContext` forces an actor to be named; there is no "anonymous" transition.

### NFR Implementation

| NFR | Design |
|---|---|
| Expiration cron index-backed, batched | `(status, expires_at)` index; bounded page size; re-query per page |
| Every transition dispatches exactly once | Dispatch is the last step of `transition()`, after commit; unit-tested |
| Audit separate from operational log | Separate handler + separate file, wired by virtualType |
| Read-time expiry never lags the cron | `ExpiryChecker` shared by cron, enable pre-check, and guard |

### Verification (Stage 4/5 exit checks)

1. **Full 6×6 transition matrix** unit-tested — every source × target pair either succeeds
   or throws `InvalidTransitionException`. No pair untested (a named success criterion).
2. Persistence failure ⇒ exception propagates, **no event dispatched** (asserted with a
   mock event manager expecting `never()`).
3. Each of the 7 events dispatched exactly once per transition, with a typed payload.
4. Audit: one `json_decode`-able line per action, all five fields, `result: blocked` for
   guard blocks, `ip: cli` under cron, log-injection attempt (newline in a proposal name)
   stays on one line.
5. Audit write failure does not break the transition (asserted).
6. Expiry boundaries: exactly-now (expired, `<=`), one second before (not expired),
   `NULL` (never), and a store-timezone offset proving UTC comparison.
7. Cron: one failing row does not abort the sweep; `EXPLAIN` shows the candidate query
   using `SALES_PROPOSAL_STATUS_EXPIRES_AT`.
8. `setup:upgrade`, `setup:di:compile`, PHPCS PSR-12 all green.
