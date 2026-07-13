---
stage: design
bolt: 018-proposal-domain
created: 2026-07-13T16:05:00Z
---

## Technical Design: proposal-domain (revision 2 — lifecycle split)

### Architecture Pattern

No new pattern. This bolt revises the existing state-machine-owned lifecycle inside
the established 3-module split (`SalesProposalApi` contracts / `SalesProposal` domain /
`SalesProposalHyva` presentation). The one architectural decision of consequence:

**The rename is a codebase-wide MECHANICAL sweep in this bolt; behavior changes ship
separately.** Renaming `ProposalInterface::STATUS_ACTIVATED` breaks every consumer at
compile time, so every reference in every module updates in this bolt's commits — but
under a strict substitution rule that preserves pre-revision behavior everywhere
except the one deliberate change (guard set-membership):

| Old site | Mechanical substitution | Why |
|---|---|---|
| `=== STATUS_ACTIVATED` meaning "post-acceptance" (materializer branch, guard, delete rules) | `in [STATUS_ENABLED, STATUS_ACCEPTED]` | Old `activated` covered BOTH new states; set membership preserves exact behavior for migrated `accepted` rows until bolts 019–021 add the new semantics |
| `=== STATUS_ACTIVATED` meaning "may transition to ordered" (order-placed observer) | `=== STATUS_ENABLED` | Only an enabled proposal's cart can reach checkout; matrix enforces it anyway |
| Status → label/badge maps (Hyvä StatusPresenter) | `enabled` → "In your cart", `accepted` → "Accepted" (provisional; final UX = bolt 021) | Match expressions must be exhaustive to compile; labels are ≤3-line map entries |
| Event name `salesproposal_activated` | `salesproposal_enabled` | FR-14 rename |

Interim window note (deploy semantics): after bolt 018 alone, re-enable of an
`accepted` proposal still converges via the materializer's (renamed, set-membership)
idempotent path — old behavior, no transition event. Bolt 019 replaces that wrapping.
Nothing is broken between bolts; the revision chain 018 → 019 → 020 → 021 remains
individually deployable.

### Layer Structure

```text
┌────────────────────────────────────────────────────────────┐
│ Presentation   SalesProposalHyva (labels only — mechanical)│
├────────────────────────────────────────────────────────────┤
│ Application    ProposalManagement / Materializer (renamed  │
│                references only — semantics change in 019)  │
├────────────────────────────────────────────────────────────┤
│ Domain         StateMachine (matrix rewrite) · payloads    │
│                (renamed + new Disabled) · TransitionContext│
│                (+demotion metadata) · ExpiryChecker (edge  │
│                pinning unchanged) · audit observer         │
├────────────────────────────────────────────────────────────┤
│ Infrastructure db_schema.xml (column rename) · data patch  │
│                (vocabulary migration) · events.xml         │
└────────────────────────────────────────────────────────────┘
```

### Change Inventory (story 011 — the sweep, by file class)

**Contracts (`SalesProposalApi`)**
1. `Api/Data/ProposalInterface`: `STATUS_ACTIVATED` → `STATUS_ENABLED`; add
   `STATUS_ACCEPTED`; `ACTIVATED_AT` → `ENABLED_AT`; `getActivatedAt()/setActivatedAt()`
   → `getEnabledAt()/setEnabledAt()`; class-level lifecycle docblock rewritten to the
   new matrix.
2. Exception vocabulary: no new exception types (ADR-011 — `proposal_not_enabled`
   error code ships with the service in bolt 019/020, not here).

**Domain (`SalesProposal`)**
3. `Model/Proposal/StateMachine`:
   - `TRANSITIONS` rewritten per domain model (bidirectional pair; `accepted` sources
     only `enabled`; `ordered/revoked/expired` stay terminal).
   - `stamp()`: `open → enabled` stamps `enabled_at`; `enabled → ordered` stamps
     `order_id`; `enabled ⇄ accepted` stamps NOTHING.
   - `assertNotActivatingAnExpiredProposal` → `assertNotEnablingAnExpiredProposal`,
     pinned to target `STATUS_ENABLED` **AND source `STATUS_OPEN`** (new guard clause:
     re-enable is exempt by design, ADR-009 — the old code keyed on target alone,
     which would wrongly block `accepted → enabled` for a past-dated offer).
   - `createPayload()` match: `STATUS_ENABLED` → `ProposalEnabledPayload` (carries
     `source_status` = the `$source` local); `STATUS_ACCEPTED` →
     `ProposalDisabledPayload` (carries demotion metadata from context).
4. `Model/Proposal/TransitionContext`: add `autoDemoted: bool = false`,
   `supersededByProposalId: ?int = null` (constructor-defaulted — every existing call
   site compiles unchanged); named constructor or `withDemotion()` wither for the
   demotion case.
5. `Model/Event/ProposalActivatedPayload` → `ProposalEnabledPayload`: event name
   `salesproposal_enabled`; new `sourceStatus` property asserted in constructor
   against `{open, accepted}` (throw `\InvalidArgumentException` — programmer error,
   not domain error).
6. `Model/Event/ProposalDisabledPayload` (NEW): event name `salesproposal_disabled`;
   properties proposal_id, actor pair, occurred_at, quote_id, `autoDemoted`,
   `supersededByProposalId` (nullable, non-null iff autoDemoted).
7. `Observer/AuditTrailObserver` + `etc/events.xml`: rebind
   `salesproposal_activated` observer to `salesproposal_enabled`; ADD binding for
   `salesproposal_disabled` (an unbound event dispatches to nobody, silently —
   verified risk, CP3 finding 8). Audit line `action` values follow the event names.
8. `Model/CartLockGuard` (line 65): equality → set membership
   `[STATUS_ENABLED, STATUS_ACCEPTED]` — the ADR-015 amendment; the ONE deliberate
   behavior change in this bolt. Integration test proves a kept `accepted` cart still
   throws `ProposalLockedException` on item/coupon/address mutation.
9. `Model/Materializer/ProposalMaterializer`, `Model/ProposalManagement`,
   `Plugin/Repository/ProjectEffectiveStatus`, `Model/Expiry/EffectiveStatusProjector`,
   delete-rule sites, and every other `STATUS_ACTIVATED` reference: mechanical
   substitution per the table above. NO semantic edits (those are bolts 019–021).
10. Test sweep: every unit/integration/api test naming `activated` updates to the
    new vocabulary; matrix tests rewritten to the new legal/illegal sets.

**Presentation (`SalesProposalHyva`)** — mechanical only
11. `ViewModel/StatusPresenter`: label/badge map entries for `enabled`
    ("In your cart") and `accepted` ("Accepted") — provisional copy, distinct badge
    class for `enabled` deferred to bolt 021 if not trivial.
12. `ViewModel/ProposalView::canEnable()/isReEnable()`: mechanical — `ACTIVATED` →
    membership/`ACCEPTED` per the substitution table (final gating semantics in 021).

### Data Model

> **Scope change (user, 2026-07-13, Stage 2 checkpoint)**: the data patch below is
> **DEFERRED** (story 012 unassigned) — no migration of existing rows right now. Only
> the **schema rename** ships, as part of story 011. Deploy note (README/dev docs):
> any pre-existing `status='activated'` row is reported by the StateMachine as
> corrupt until manually updated — one-liner for dev data:
> `UPDATE sales_proposal SET status='accepted' WHERE status='activated';`
> (use `'enabled'` instead for the one row whose cart is the customer's active cart,
> or simply reset dev data).

**Schema rename** (`SalesProposal/etc/db_schema.xml`):
```xml
<column xsi:type="timestamp" name="enabled_at" on_update="false" nullable="true"
        comment="First enablement (UTC)" onCreate="migrateDataFrom(activated_at)"/>
```
- `onCreate="migrateDataFrom(activated_at)"` performs the lossless declarative rename;
  regenerate `etc/db_schema_whitelist.json` (both old and new column entries present,
  per Magento rename convention).
- No index touches `activated_at` (indexes are `customer_id+status`,
  `materialized_quote_id`, `status+expires_at`, `order_id`) — verified at inception;
  the `status` value change does not alter index structure.

**Data patch — DEFERRED, retained as the specification for story 012 whenever it is
picked up** (`Setup/Patch/Data/MigrateActivatedStatusVocabulary`):
- `getDependencies()`: none on other patches; schema rename applies first within the
  same `setup:upgrade` (declarative schema runs before data patches — guaranteed by
  Magento's install sequence, no explicit dependency mechanism needed or available).
- Mapping (single UPDATE per case, direct SQL in the patch with justifying comment —
  project standard allows it in resource/patch layer):
  1. `enabled`: `UPDATE sales_proposal sp JOIN quote q ON q.entity_id =
     sp.materialized_quote_id AND q.customer_id = sp.customer_id AND q.is_active = 1
     SET sp.status = 'enabled' WHERE sp.status = 'activated'`
  2. `accepted`: `UPDATE sales_proposal SET status = 'accepted' WHERE status =
     'activated'` (runs second; catches dead links, inactive quotes, other customers'
     carts — everything case 1 did not claim).
- Read-only JOIN against `quote` — reference, not FK (ADR-013 posture).
- **Audit**: before the UPDATEs, SELECT the affected ids + target mapping and write
  one audit JSON line per row (actor_type `system`, action
  `status_vocabulary_migrated`, old → new, patch class as source). Uses the existing
  audit logger directly (no events — these are not lifecycle transitions and MUST NOT
  fire `salesproposal_enabled/disabled`).
- **Idempotency**: patch-registry (class runs once) + structural (re-run finds zero
  `activated` rows; both UPDATEs are no-ops). No watermark column needed — CP3
  finding 15 answered: registry-level is sufficient because the source value
  vocabulary ceases to exist.
- Rollback posture: none (pre-production; breaking change accepted at CP1 rev2-D).

### API Design

No route changes in this bolt. The REST **representation** changes implicitly: the
`status` field now emits `enabled`/`accepted`, and any serialized `activated_at`
becomes `enabled_at` (field name follows the getter). Breaking, accepted, and
documented in bolt 020's API_DOCUMENTATION.md update. Webapi input DTOs (ADR-004)
carry no status field — unaffected.

### Security Design

- No new endpoints, no ACL changes.
- Migration audit lines carry actor_type `system` — the trail explains every row's
  status change (FR-15) without impersonating a customer action.
- Guard widening is security-POSITIVE: it closes the would-be hole where an
  `accepted` proposal's kept cart became mutable (custom_price wipe via qty update).

### NFR Implementation

- **Query cost unchanged**: demotion lookup (`customer_id + status = 'enabled'`) —
  bolt 019's concern — is already covered by the `customer_id+status` index; cron
  filter (`status='open' AND expires_at <= now`) untouched.
- **Migration scale**: two set-based UPDATEs, no row loops; audit SELECT is one pass
  over the (small) `activated` set. Safe on any realistic table size.
- **Identity map** (ADR-005): no new cache; purge-on-write already covers the save
  inside `transition()`.

### Integration / Seam Impact Table

| Consumer | Impact | This bolt | Later bolt |
|---|---|---|---|
| CartLockGuard | set membership (behavior change) | ✅ | — |
| Materializer branches | mechanical set-membership; semantics | ✅ rename | 019 |
| ProposalManagement terms gate | none yet | rename only | 019 |
| Order-placed observer | `enabled → ordered` | ✅ rename | — |
| Expiry cron / ExpiryChecker / Projector | keyed on `open` | ✅ rename-touch only | — |
| REST responses / API docs | value change | ships silently | 020 documents |
| Hyvä presenter/view-model | provisional labels | ✅ | 021 final UX |
| Rate-limit extractor | none (method-keyed) | — | 020 adds disable |

### Test Design (Stage 5 preview)

1. **Matrix sweep** (unit): every (source, target) pair — 7×7 minus legal set throws;
   legal set persists + dispatches exactly once; `accepted → enabled` past expiry
   date SUCCEEDS (the new source-pinned expiry gate); `open → enabled` past expiry
   throws.
2. **Payload assertions** (unit): `source_status` outside `{open, accepted}` throws;
   `supersededByProposalId` non-null iff `autoDemoted`.
3. **Guard membership** (integration): kept `accepted` cart — item save, coupon set,
   address assign each throw `ProposalLockedException`; `ordered` proposal's quote
   unaffected.
4. ~~**Migration** (integration)~~ — deferred with story 012.
5. **Rename completeness** (static): `grep -rn "activated" app/code/Vendor --include="*.php" --include="*.xml"`
   returns only historical comments that cite ADR text (no patch exists in this scope).
6. **Schema rename** (integration): after `setup:upgrade`, `enabled_at` exists,
   `activated_at` does not, and a value written pre-rename survives (covered
   implicitly by the declarative-schema test run; asserted via a fixture read).
