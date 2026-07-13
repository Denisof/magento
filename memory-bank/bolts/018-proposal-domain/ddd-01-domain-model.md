---
stage: model
bolt: 018-proposal-domain
created: 2026-07-13T15:59:07Z
---

## Static Model: proposal-domain (revision 2 — lifecycle split)

This model revises the proposal aggregate's lifecycle only. Tables, items, fees,
repository shape, expiry mechanics, and linkage rules are untouched; what changes is
the meaning and vocabulary of the post-acceptance states, and the migration that makes
stored data speak it.

### The defect this revision models away

The single `activated` status asserted two facts at once: *"the customer accepted the
terms — the offer is binding"* and *"this proposal's materialized cart is the
customer's currently active cart."* Those facts have different lifetimes — acceptance
is permanent, cart focus changes on every switch — so one stored value could not be
truthful for both. Consequences (user-reported): several proposals reading
"Activated" at once, no exit from a locked cart, and a terms re-prompt on a mere cart
switch.

### Entities

- **Proposal** (aggregate root, `sales_proposal`): identity `entity_id`; owned by one
  `customer_id`, scoped to one `store_id`. Revision-2 property changes ONLY:
  - `status` — now ranges over `{draft, open, enabled, accepted, ordered, revoked, expired}`.
    `activated` ceases to exist as a value.
  - `enabled_at` (renamed from `activated_at`) — the moment of FIRST enablement
    (`open → enabled`); never touched again, including by disable/re-enable cycles.
  - `terms_accepted_at` — unchanged; written exactly once, at `open → enabled`;
    re-enable never overwrites it. It is the permanent record of acceptance.
  - Business rules:
    1. **Single-enabled invariant**: a customer has AT MOST ONE proposal in `enabled`
       at any moment. Enforced by the enabling operation (demote-then-enable in one
       transaction), not by a DB constraint.
    2. **`accepted` is binding**: not revocable, not expirable, not deletable-with-order
       (existing ADR-013 delete rules unchanged); it differs from `enabled` ONLY in
       cart focus.
    3. **Acceptance is permanent**: `terms_accepted_at` set once; the pair
       (`terms_accepted_at`, `enabled_at`) survives every subsequent transition.

- **Proposal Item / Fee**: unchanged by this revision.

### Value Objects

- **TransitionContext**: unchanged shape (actor type, actor id, quote id, order id) —
  plus it now carries the demotion facts when the transition is `enabled → accepted`:
  `autoDemoted: bool`, `supersededByProposalId: ?int`. These are transition metadata,
  NOT aggregate state (decided at CP3: event-payload + audit only, no columns).
- **Status** (implicit enum via `ProposalInterface::STATUS_*` constants): gains
  `STATUS_ENABLED = 'enabled'`, `STATUS_ACCEPTED = 'accepted'`; loses
  `STATUS_ACTIVATED`. Payload `source_status` values are constructor-asserted against
  `{open, accepted}` — no free strings.

### Aggregates

- **Proposal**: members — root + items + fees (JSON, ADR-002). Revision-2 invariants:
  1. `status ∈ {draft, open, enabled, accepted, ordered, revoked, expired}` — anything
     else is corruption, reported never repaired (unchanged posture).
  2. `enabled ⟹ materialized_quote_id != null` (set before the enabling transition
     commits, as today). `accepted` MAY have a dead link (Magento deletes quotes on a
     schedule — ADR-013); re-enable converges it by re-materializing.
  3. `enabled_at != null ⟺ status ∈ {enabled, accepted, ordered}`;
     `terms_accepted_at != null ⟺` same set. Both null in `{draft, open, revoked}` and
     in `expired` (expiry only ever happens from `open`).
  4. **Lock derivation (amends ADR-015)**: a quote is locked iff its proposal's status
     ∈ **{enabled, accepted}** (was: `= activated`). A kept, inactive `accepted` cart
     is still a binding offer and MUST stay locked — verified fact: today's guard uses
     single equality (CartLockGuard.php:65), so this is a deliberate behavioral change
     in this bolt's scope, not a mechanical rename.

### Lifecycle (the transition matrix — sole authority: StateMachine)

```text
draft ──► open ──► enabled ──► ordered          (terminal)
  │         │        ▲   │
  │         │        │   ▼
  │         │      accepted        enabled ⇄ accepted (re-enable / disable)
  │         ├──► expired           (terminal; from open only — ADR-009 unchanged)
  └─────────┴──► revoked           (terminal; from draft/open only — accepted is binding)
```

- `open → enabled` — first enablement: requires explicit terms acceptance; stamps
  `terms_accepted_at` (service) and `enabled_at` (machine); refuses when the expiry
  predicate says the offer lapsed (ADR-009 gate, unchanged, applies to this edge only).
- `enabled → accepted` — disable, in two flavors distinguished ONLY by transition
  metadata: explicit ("Resume normal shopping", `autoDemoted=false`) and auto-demotion
  (another proposal is being enabled, `autoDemoted=true` + its id).
- `accepted → enabled` — re-enable: no terms interaction, no timestamp writes; refusal
  reasons are cart-mechanical (unit 003), never expiry.
- `enabled → ordered` — unchanged semantics (order placed); `accepted → ordered` is
  ILLEGAL: checkout requires the proposal's cart to be the active cart.
- Self-transitions remain illegal (ADR-008); enable-when-already-enabled is the
  service layer's idempotent no-op, not a matrix edge.

### Domain Events

All post-persist (ADR-007, incl. its bolt-007 in-transaction amendment), typed
payloads, one per transition:

- **salesproposal_enabled** (renamed from `salesproposal_activated`): trigger —
  `open → enabled` OR `accepted → enabled`; payload — proposal_id, actor, occurred_at,
  quote_id, **source_status** (`open` | `accepted`, asserted).
- **salesproposal_disabled** (NEW): trigger — `enabled → accepted`; payload —
  proposal_id, actor, occurred_at, quote_id, **auto_demoted** (bool),
  **superseded_by_proposal_id** (int|null; set iff auto_demoted).
- `salesproposal_created/opened/revoked/expired/ordered`,
  `salesproposal_modification_blocked`: unchanged names and semantics.
- Audit observer maps BOTH new/renamed events to structured JSON lines (who/what/
  when/IP/result) — an unobserved disable would silently void FR-15.

### Domain Services

- **StateMachine** (sole writer of `status`, unchanged mandate): matrix as above;
  `stamp()` — `open → enabled` stamps `enabled_at`; `enabled → ordered` stamps
  `order_id`; NO other edge writes a timestamp. Expiry gate renamed and pinned to the
  `open → enabled` edge. Payload factory covers the two new/changed targets.
- **Demotion resolution** (caller-side, unit 003): the machine exposes the legal edge;
  finding "the customer's other enabled proposal" and sequencing demote-then-enable
  is the materializer's transaction. The machine never hides a second transition
  inside one call.
- **Vocabulary migration** (one-shot domain action, story 012 — **DEFERRED**, user
  decision 2026-07-13: no data migration for existing rows right now): for each stored
  `activated` row — if its materialized quote is the owning customer's ACTIVE quote →
  `enabled`, else → `accepted`. Idempotent, audited per row. Until executed (manually
  or by a future patch), pre-existing `activated` rows read as corrupt to the
  StateMachine — by design, never silently repaired.

### Repository Interfaces

- **ProposalRepositoryInterface**: unchanged contract (get, getList, save, delete,
  deleteById, getByQuoteId, getByOrderId). Identity-map purge-on-write rule (ADR-005)
  now also guards the demotion path: a demoted proposal saved inside the enabling
  transaction must not be served stale within the same request.

### Ubiquitous Language

- **Enabled**: this proposal's materialized cart IS the customer's active cart. UI: "In your cart". At most one per customer.
- **Accepted**: terms signed, offer binding, cart kept (locked, inactive). UI: "Accepted".
- **Enable**: `open → enabled` (first time, with acceptance) or `accepted → enabled` (re-enable/switch).
- **Disable**: `enabled → accepted`; explicit ("Resume normal shopping") or auto-demotion.
- **Auto-demotion**: the `enabled → accepted` a customer's other proposal undergoes when a new one is enabled.
- **Acceptance**: the one-time, permanent signing of terms at first enablement (`terms_accepted_at`).
- **Activated**: RETIRED. Appears only in the migration patch and historical ADR text.

### Story Coverage

- **011-lifecycle-split-state-machine**: matrix, invariants 1–4, events, services, language — all sections above.
- **012-status-rename-migration**: migration service rules + `enabled_at` rename (invariant 3, migration mapping).
