---
bolt: 004-proposal-management-api
created: 2026-07-12T09:35:00Z
status: accepted
superseded_by: null
---

# ADR-011: Domain exceptions carry an error code; HTTP status is decided at the edge

## Context

Clients must be able to branch on *why* a call failed without parsing a translated human
message (FR-1, FR-2, FR-12). The obvious implementation is to throw exceptions that already
know their HTTP status — Magento's own `Webapi\Exception` takes an `$httpCode`, and it is
right there.

But the same services are called from three worlds:

1. **REST** (bolt 005) — wants 400 / 409 / 404 and a machine-readable code in the body.
2. **The Hyvä controller** (unit 007) — has no HTTP status to set; it wants the translated
   message for `messageManager` and the code for an AJAX response.
3. **CLI / cron** (today the expiry sweep) — has no HTTP at all; it wants the message and the
   cause for the log.

A domain exception that carries an HTTP status is a domain that knows about HTTP. Unit 007
would then be unwrapping webapi types to get at a message, which is the tell that a layer
boundary has been crossed in the wrong direction.

## Decision

**The domain says what went wrong. The edge says what that means over HTTP.**

- Domain exceptions (`ProposalValidationException`, `ProposalStateConflictException`,
  `InvalidTransitionException`, `ProposalLockedException`) extend `ProposalException` and carry
  a stable `error_code` string — `customer_not_found`, `proposal_not_draft`, `expiry_in_past`,
  and so on. `Model\ErrorCode` holds the vocabulary in one place.
- A single **around-plugin on `Magento\Framework\Webapi\ErrorProcessor::maskException()`**,
  registered in the `webapi_rest`/`webapi_soap` areas only, translates each domain type into a
  `WebapiException` with the right status and `['error_code' => …]` in its details — which
  core already surfaces as `parameters` in the REST error body, so no custom renderer exists.
- The **frontend area gets no plugin**: unit 007 catches the raw domain exception, exactly as
  it wants to.

The mapping:

| Domain exception | HTTP | Meaning to a client |
|---|---|---|
| `ProposalValidationException` | **400** | you sent nonsense — fix the payload |
| `ProposalStateConflictException` | **409** | the payload was fine; the world was in the wrong state |
| `InvalidTransitionException` | **409** | as above, from the state machine |
| `ProposalLockedException` | **409** | the cart is fixed (unit 004's guard) |
| `NoSuchEntityException` | 404 | core already maps this |

## Rationale

**On the layering:** an exception is a domain fact — "this proposal is not a draft". Its HTTP
representation is a *presentation* of that fact, and there are three presentations. Encoding
one of them into the fact itself forces the other two to undo it. One plugin at the edge costs
~30 lines and keeps the services callable from anywhere.

**On 400 vs 409 — this is a real API commitment, not a formality.** A client that receives 400
should not retry: the request was wrong, and sending it again changes nothing. A client that
receives 409 *should* consider retrying or re-reading: the request was fine and the world had
moved. Collapsing both into 400 (the lazy default, and the one this rots into without a
record) tells an integrator to give up on a proposal that was merely opened a second too early.

`proposal_not_draft` is the clearest case: the payload is perfect, the SKUs exist, the prices
are sane — the proposal was simply opened before the item arrived. That is a conflict, and it
is the difference between "your integration is broken" and "you lost a race".

**On stable codes:** the message is translated and may be reworded by a merchant; the code is
part of the contract and must not change. Clients build retry and error-handling logic on the
code, so it is documented in API_DOCUMENTATION.md and treated as public API.

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Throw `Webapi\Exception` from the services | Direct; status is right there | The domain now depends on webapi; unit 007 and the CLI must unwrap HTTP types to reach a message; a service becomes un-callable outside a request | Layering violation that the other two consumers pay for |
| Put `getHttpStatus()` on the domain exception | No webapi dependency | The domain still *models* HTTP; and a status is meaningless to the CLI caller | Same violation wearing a hat |
| Custom REST error renderer | Full control of the body shape | Core already surfaces `getDetails()` as `parameters`; a bespoke renderer is more surface to maintain and diverges from what integrators expect from a Magento API | Cost without benefit |
| Map everything to 400 | Trivial | Tells a client that lost a race that its request was malformed; kills sensible retry logic | The distinction is the whole point |

## Consequences

### Positive

- Services are callable from REST, the storefront and the CLI, each getting what it needs
- `error_code` reaches REST clients through core's own mechanism — no custom renderer
- The 400/409 split gives integrators a basis for retry logic

### Negative

- The mapping lives in a plugin, away from the exceptions it maps: someone adding a new domain
  exception must remember to add a line there, or it falls through to core's default (400 for
  `LocalizedException`). Mitigated by a unit test that asserts **every** `ProposalException`
  subclass has a mapping — so a new one fails the suite rather than silently becoming a 400.

### Risks

- The error-code vocabulary is public API. Renaming a code is a breaking change for clients,
  and it will not be caught by any test in this repository. Codes are additive-only.

## Related

- **Stories**: 003-service-validation-errors (this bolt), 004-sales-plane-rest-routes (bolt 005 — the API tests that assert the statuses), 003-enable-controller (unit 007 — the consumer that needs the raw exception)
- **Requirements**: FR-1, FR-2, FR-12 (machine-readable `error_code`, HTTP-correct statuses)
- **Previous ADRs**: ADR-004 (the request contracts these validators guard)
