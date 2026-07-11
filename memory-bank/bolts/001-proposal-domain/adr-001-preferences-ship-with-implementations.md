---
bolt: 001-proposal-domain
created: 2026-07-11T21:35:00Z
status: accepted
superseded_by: null
---

# ADR-001: DI preferences ship with their implementations, not as upfront stubs

## Context

`Vendor_SalesProposalApi` declares the full contract surface in bolt 001 (data
interfaces, `ProposalRepositoryInterface`, `ProposalManagementInterface`,
`MaterializerInterface`, `CartLockGuardInterface`), but the implementations arrive
across four units and ~10 bolts. Magento's `setup:di:compile` fails if an interface
is injected anywhere without a resolvable preference. The technical test requires
the branch to be submittable at any cut line, so compilation must stay green after
every bolt.

## Decision

Each di.xml `<preference>` is declared in the same bolt that ships the concrete
implementation (repository in bolt 002, management in bolt 004, materializer in
bolt 007, guard in bolt 010). Bolt 001 ships interfaces with no preferences and no
stub classes.

## Rationale

An interface without a preference is harmless until something injects it; an
injection without a preference breaks compilation. Sequencing bolts so injection
and preference arrive together keeps every cut line green without fake code.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Stub all implementations in bolt 001 (`throw new RuntimeException('not implemented')`) | Everything wires immediately; unit 002 can inject concrete types early | Dead code committed and later deleted; stubs pass di:compile but explode at runtime, faking "done"; noise in review | Violates "no dead code" hygiene and misrepresents progress at cut lines |
| Declare all preferences in bolt 001 pointing at not-yet-existing classes | Single wiring file | `setup:di:compile` fails immediately — non-viable | Broken at every cut line until the last unit lands |
| Virtual types / null-object implementations | Compiles; no exceptions | Null objects silently swallow behavior (e.g. a guard that never blocks) — actively dangerous for a security-relevant service | A no-op CartLockGuard is worse than a missing one |

## Consequences

### Positive

- `setup:upgrade` + `setup:di:compile` green after every single bolt
- No throwaway code; review diff per bolt shows only real work
- Dependency honesty: composer/module deps enter when code actually uses them

### Negative

- Unit 002's enable service unit-tests against a mocked `MaterializerInterface`
  until unit 003 lands (bolt 009 is the integration gate)
- A developer reading the Api module in isolation sees interfaces without wiring;
  this ADR is the pointer

### Risks

- Someone adds an injection before its preference exists → di:compile breaks at
  that bolt, not later; mitigated by the bolt plan's `requires_bolts` ordering and
  the Stage-4 exit check (`setup:di:compile` green).

## Related

- **Stories**: 002-di-preferences-and-acl-root (unit 001), 006-enable-endpoint-delegation (unit 002)
- **Standards**: consistent with coding-standards.md "public surface = Api interfaces wired via di.xml preferences"
- **Previous ADRs**: none (first)
