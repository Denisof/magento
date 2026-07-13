---
id: 006-re-enable-as-transition
unit: 003-checkout-materialization
intent: 001-immutable-quote-system
story_type: orders
status: complete
priority: must
created: '2026-07-13T15:03:02Z'
assigned_bolt: 019-checkout-materialization
implemented: true
depends_on:
  - 004-idempotent-re-enable
---

# Story: 006-re-enable-as-transition

> **Revision 2 (supersedes the transition semantics of story 004).** Story 004 made
> re-enable a status-silent cart switch because `activated` could not express "accepted
> but not in cart". With the `enabled ⇄ accepted` split (unit 001 story 011), re-enable
> becomes a real `accepted → enabled` transition with its own event and audit line, and
> any enable demotes the customer's other `enabled` proposal first. Story 004's cart
> mechanics (switch-back, vanished-cart re-materialization, byte-identical totals)
> remain the implementation core and are NOT rewritten — only the lifecycle wrapping
> changes.

## User Story

**As a** customer switching between negotiated offers
**I want** enabling any proposal to put exactly that one "in my cart" and truthfully mark the previous one as accepted-but-parked
**So that** my proposal list always tells me which offer I am checking out, with a full audit trail of every switch

## Acceptance Criteria

- [ ] **Given** an `accepted` proposal whose materialized cart still exists, **When** the customer enables it, **Then** the cart is switched back to active AND the proposal transitions `accepted → enabled` through the StateMachine (dispatching `salesproposal_enabled` with source `accepted`, audited) — inside one transaction with the cart switch
- [ ] **Given** an `accepted` proposal whose materialized cart was deleted (`CleanExpiredQuotes`), **When** the customer enables it, **Then** the quote is re-materialized, relinked, re-verified (story 004's ADR-013 path) and the same `accepted → enabled` transition fires — one transaction
- [ ] **Given** the customer has another proposal currently `enabled`, **When** any enable (first-time or re-enable) runs, **Then** that other proposal transitions `enabled → accepted` first (its `salesproposal_disabled` event marked auto-demoted, carrying the new proposal's id), within the same transaction — a rollback restores it to `enabled`
- [ ] **Given** a re-enable request, **When** the service validates input, **Then** `accept_terms` is NOT required and, if sent, is ignored — `terms_accepted_at` is never overwritten; first-time enable (`open → enabled`) still hard-requires `accept_terms: true` (400 `terms_not_accepted`)
- [ ] **Given** an already-`enabled` proposal, **When** enable is called again, **Then** the service no-ops idempotently: no transition (matrix has no self-edge), no event, no cart churn, result identical to the first call
- [ ] **Given** either re-enable path, **When** it completes, **Then** negotiated items, custom prices, and fees are byte-identical to first materialization (existing integration assertion carried forward)

## Technical Notes

- `ProposalMaterializer::materialize()` branches update: `STATUS_ENABLED` → idempotent no-op paths (switchBack becomes pure no-op when the cart is already active — nothing else); `STATUS_ACCEPTED` → switch-back or re-materialize, now ENDING in `stateMachine->transition($proposal, STATUS_ENABLED, …)`; `STATUS_OPEN` → unchanged first-enable path plus demotion pre-step
- Demotion: resolve the customer's currently `enabled` proposal (repository lookup by customer + status, index-backed) and `transition(…, STATUS_ACCEPTED, context marked auto-demoted)` before the enabling transition; both inside the existing ResourceConnection transaction
- Single-enabled invariant under concurrency (expert finding 3): two concurrent enables for one customer must not both commit `enabled` — take a row-level lock (`SELECT … FOR UPDATE` on the customer's proposals inside the transaction, justified-comment SQL in the resource model) or equivalently a status-guarded demotion UPDATE, and cover with a test proving one winner + one loser converging correctly
- Order-placed observer interplay (expert finding 7, verified: the observer already catches `\Throwable` for at-least-once replay): after this story the anomaly `accepted → ordered` attempt (disable raced checkout) must be logged AND audited as an anomaly, not silently swallowed with replay noise — assert distinct handling in the test report
- The bounded ADR-007 deviation (dispatch inside the outer transaction, one-statement window) now covers up to three events per operation (demotion + enablement) — re-affirm at the design gate
- `ProposalManagement::enable()` terms gate becomes status-conditional: require/record terms only when the proposal is `open` (`recordTermsAcceptance` unchanged for that path)
- Expiry: still refused only for `open → enabled` (ADR-009); re-enable of an expired-dated but accepted offer proceeds
- Cross-referenced FRs: FR-3 (invariant), FR-6 (re-enable), FR-14 (events)

## Dependencies

### Requires
- unit 001 story 011 (matrix + payloads); story 004 (cart mechanics being wrapped)

### Enables
- 007-disable-resume-shopping (shares demotion/switch machinery); unit 002 story 007; unit 007 story 007

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Rapid double re-enable | First call transitions; second is the `enabled` idempotent no-op |
| Re-enable while another customer's proposal uses the same SKUs | Irrelevant — salability gates apply only on (re)materialization paths as today |
| Demotion target and enabling proposal are the same row | Impossible by construction (enabled → no-op branch runs first) |
| Transaction fails after demotion event dispatched | DB rolled back (A still `enabled`); accepted one-statement event-window deviation, logged |
