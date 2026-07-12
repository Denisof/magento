---
bolt: 004-proposal-management-api
created: 2026-07-12T09:35:00Z
status: accepted
superseded_by: null
---

# ADR-010: The actor is not a parameter — services resolve identity, they do not accept it

## Context

Every state change records *who* did it: `created_by_id`/`created_by_type` on the aggregate,
and the actor inside the `TransitionContext` that becomes the `who` field of the audit line
(FR-15). The audit trail is the module's compliance artifact, and the whole of it rests on
that one string being true.

`TransitionContext::admin(7)` is a public static factory. It performs no authentication and
cannot: it lives in the domain layer, which has no session, no token, and no business knowing
what either is. **The domain cannot defend itself here.** Whatever the layer above hands it,
it believes.

The obvious service signature is therefore the dangerous one:

```php
public function open(int $proposalId, TransitionContext $actor): ProposalInterface;
```

It is honest about the dependency and trivially testable. It is also a loaded gun: the actor
is now an argument, and an argument is something a controller can fill from anywhere —
including `$request->getParam('actor_id')`. The security review of bolt 003 flagged exactly
this shape as the spoofing vector.

## Decision

The service methods take **no actor argument**:

```php
public function open(int $proposalId): ProposalInterface;
public function create(ProposalCreateRequestInterface $request): ProposalInterface;
```

Identity is resolved *inside*, by `Model\Actor\ActorResolver`, from
`Magento\Authorization\Model\UserContextInterface` — the identity the webapi framework
derived from the authenticated token, or the session on the frontend. Admin, integration and
customer user types map to the corresponding `TransitionContext`.

An identity that cannot be resolved (no user id, an unexpected user type, a guest) is
**refused** with an `AuthorizationException`. It is not recorded as `unknown`.

`ProposalCreateRequestInterface` deliberately has no `created_by_*` fields, so the same rule
holds at the contract level: there is nowhere for a client to put an actor.

## Rationale

Rules enforced by *convention across call sites* are rules that hold until the first tired
afternoon. This module has already been bitten by exactly that shape twice — the expiry
guarantee that the state machine never checked (ADR-009), and the mass-assignable aggregate
(ADR-004). The lesson each time was the same: **make the wrong thing impossible to express,
rather than documenting that it must not be done.**

An actor that cannot be passed cannot be forged. There is no parameter for a controller to
fill from a request body, no default to get wrong, and nothing for a code reviewer to have to
notice. The trust boundary sits in one class, and the audit trail's `who` is exactly as
trustworthy as that class — which is a property you can actually verify, unlike "every caller
does the right thing".

On refusing the unattributable: FR-15 requires `who` on every record. A transition by nobody
is not a transition with a missing field — it is a transition that should not happen. Writing
`"who":"unknown"` would be the audit trail quietly admitting it does not know, in the one
place where not knowing is the whole failure.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| `open(int $id, TransitionContext $actor)` | Explicit dependency; trivially testable; a CLI caller can pass a system actor | The actor becomes request-fillable. One controller writing `TransitionContext::admin((int)$request->getParam('actor_id'))` silently makes every audit record forgeable, and nothing in the type system objects | The exact vector the bolt-003 security review flagged; convention is not a defense |
| Actor on the request contract (`created_by_id` field) | Uniform "everything is in the request" | Client-supplied identity, which is the definition of the vulnerability; also violates ADR-004 | Hands the attacker the pen |
| Resolve in the *webapi* layer and pass down | Keeps the domain pure of auth concerns | The Hyvä controller (unit 007) and any future CLI would each need their own resolution — three chances to get it wrong, and the domain still accepts whatever it is told | Multiplies the trust boundary instead of collapsing it |
| Log `"who":"unknown"` when unresolvable | Nothing is ever refused; more forgiving | An unattributable state change is precisely what an audit trail exists to prevent; "unknown" is where an attacker wants to be | Fails open on the one field that matters |

## Consequences

### Positive

- The audit trail's `who` has exactly one source, and it is the authenticated token
- There is no argument to forge, so no call site *can* get it wrong
- Reviewers do not have to notice anything: the vulnerable code cannot be written

### Negative

- **Unit tests must mock `UserContextInterface`** rather than passing an actor. Slightly more
  ceremony per test — and worth it: the tests now exercise the same path production does.
- **A CLI or cron caller has no token.** Today the only such caller is the expiry sweep, which
  calls the *state machine* directly with `TransitionContext::system('cron')` and never goes
  through this service — so the problem does not arise. If a future CLI needs these services,
  it gets an explicit, separately-named entry point (`createAsSystem(...)`) rather than an
  `$actor` parameter reopened on the customer-facing methods. **That distinction must survive:
  the moment a `?TransitionContext $actor = null` appears on `open()`, this ADR is void.**

### Risks

- Someone adds `$actor` "just for testability" → this ADR is the answer, and the test suite
  demonstrates that mocking `UserContextInterface` is sufficient.
- `UserContextInterface` resolves to a guest/empty context in some future non-webapi caller,
  and someone "fixes" the resulting exception by defaulting to an admin actor → the refusal is
  deliberate; the fix is a named system entry point, never a default.

## Related

- **Stories**: 001-create-proposal-service, 002-draft-item-management (unit 002); 003-blocked-attempt-events-audit (unit 004 — same trust boundary for the guard's actor)
- **Requirements**: FR-15 (who/what/when/IP/result), NFR Security (validate at the service layer)
- **Previous ADRs**: ADR-004 (client-settable surface — the contract-level half of this rule), ADR-007 (why a false audit record is so costly), ADR-009 (the last time "enforced by convention" failed)
