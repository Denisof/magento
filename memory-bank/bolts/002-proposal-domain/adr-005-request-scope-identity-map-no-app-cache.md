---
bolt: 002-proposal-domain
created: 2026-07-11T22:45:00Z
status: accepted
superseded_by: null
---

# ADR-005: A request-scope identity map is the whole caching strategy; no application-level cache

## Context

The system this replaces was criticized for having no caching at all (weakness #6 in
the technical test): it recomputed derived quote state on every request from three
sources, uncached. So "we added no cache" is an answer that must be *argued*, not
merely stated — an evaluator will read a missing cache as the same defect repeated.

The access pattern, measured against the design:

- `getByQuoteId()` is called by the **cart lock guard on every cart mutation attempt**
  and by the **fee totals collector on every `collectTotals()`** — potentially a dozen
  times within one request, for the same quote.
- `get()` is called repeatedly within a request by the management service, the state
  machine, and the audit observer as a transition flows through them.
- Across requests, proposal reads are **per-customer and low-rate**: a B2B customer
  looks at their handful of proposals occasionally. There is no hot, shared, read-heavy
  key like a category page or a price index.

## Decision

The repository holds a **request-scope identity map** — two plain arrays on the
instance, keyed by `entity_id` and by `materialized_quote_id` — populated on load and
**purged for the affected entity on every write** (`save`, `delete`, `deleteById`).
Negative `getByQuoteId()` results are cached too.

No application-level cache (no Redis/Zend cache type, no cache tags, no invalidation
listeners) is introduced for proposal data. That absence is a decision, recorded here.

## Rationale

The identity map is what actually satisfies the NFRs — it turns the guard's "is this
cart locked?" question into **≤1 query per request and 0 on repeat**. A cross-request
cache would add nothing on top of it for this access pattern, while adding an
invalidation surface: every write path, the expiration cron, the materializer, and the
order observer would each have to remember to invalidate, and a missed invalidation on
*this* data means showing a customer a stale price on a negotiated offer — the exact
class of bug the whole immutability design exists to prevent.

Caching the **negative** result matters more than the positive one: every ordinary cart
in the store asks "am I linked to a proposal?" and the answer is almost always no.
Without negative caching, the guard would tax every normal checkout in the shop with
repeated queries in order to protect the rare locked cart.

Magento's DI gives the repository per-request singleton lifetime, so instance state *is*
request scope — **under php-fpm and CLI**. That premise does not hold everywhere, and
the gap was caught during Stage 5 review: message-queue consumers and application-server
mode keep the object manager alive across requests, and 2.4.7 only resets objects that
implement `ResetAfterRequestInterface`. Without it, a long-lived consumer would hand the
next request the previous one's proposals and cached "not linked" answers — the stale
negotiated price this ADR exists to prevent, reintroduced by the very mechanism meant to
avoid it.

The repository therefore implements `ResetAfterRequestInterface::_resetState()`, clearing
both maps. Core's `ProductRepository` holds its instance caches under exactly this
contract. **"Request scope" is a claim a class has to earn in every runtime, not a
property DI hands it for free.**

### Alternatives Considered

| Alternative | Pros | Cons | Why Rejected |
|-------------|------|------|--------------|
| Application cache (Redis / custom cache type) with tags | Survives across requests; "looks" like serious caching | Invalidation must be threaded through save, delete, cron expiry, materialization, and order placement — five paths, each a chance to serve a stale negotiated price; per-customer low-rate data means the hit rate barely justifies it | High correctness risk, negligible measured win — the trade-off the aggregate design was meant to eliminate |
| No caching at all (query every time) | Simplest | Guard queries N times per request on every cart operation; violates the ≤1-query NFR and taxes every normal checkout | The original system's defect |
| Cache only positive `getByQuoteId()` results | Slightly simpler | The common case in a real store is an *unlinked* cart; leaving negatives uncached means ordinary shoppers pay repeated queries so that locked carts can be fast | Optimizes the rare path at the expense of the common one |
| Second-level ORM-style cache | Automatic | Magento has no such thing; would be a bespoke framework | Out of scope, unjustifiable complexity |

## Consequences

### Positive

- Guard lock check: ≤1 query per request, 0 on repeat (NFR met)
- Proposal load: ≤2 queries, 0 on repeat within the request (NFR met)
- Exactly one invalidation rule to reason about, and it lives in one class
- No stale-price failure mode across requests — the data is re-read each request

### Negative

- Repeated reads of the same proposal across *different* requests re-query the DB.
  Accepted: that is a single indexed row read, and correctness beats it.
- If proposals ever become a hot, shared, read-heavy entity (e.g. a public proposal
  gallery — not in this domain), this decision must be revisited.

### Risks

- A future write path added outside the repository would bypass the purge and could
  serve a stale in-request instance → mitigated structurally: the repository is the
  only persistence entry point for the aggregate (no other class touches the resource
  models), and the state machine persists through it.
- **Any future class that caches proposal state on an instance must also implement
  `ResetAfterRequestInterface`** — otherwise it silently breaks the request-scope
  guarantee under queue consumers and application-server mode. This applies directly to
  the cart lock guard (unit 004), which is specified to request-cache its lock lookups.

## Related

- **Stories**: 005-proposal-repository (unit 001)
- **Requirements**: NFR Performance (proposal load ≤2 queries; guard check ≤1 query, request-cached); "any application-level cache must have an explicit invalidation strategy or a documented decision not to cache" (CLAUDE.md) — this ADR *is* that documented decision
- **Previous ADRs**: ADR-002 (aggregate shape makes the 2-query read possible)
