---
unit: 002-proposal-management-api
intent: 001-immutable-quote-system
started: 2026-07-12T09:15:00Z
---

# Construction Log: 002-proposal-management-api

## Entries

- **2026-07-12T09:15:00Z**: 004-proposal-management-api started - Stage 1: Domain Model
- **2026-07-12T11:30:00Z**: 004-proposal-management-api completed - All 5 stages done.
  Delivered: ProposalManagement (create/addItems/removeItem/open/revoke), ActorResolver
  (the trust boundary), CreateRequestValidator + ItemRequestValidator, ErrorCode
  vocabulary, request contracts (ProposalCreateRequest/ProposalItemRequest), and the
  webapi ErrorProcessor plugin. ADR-010 (the actor is not a parameter) and ADR-011
  (error codes in the domain, HTTP status at the edge).
  **Closed a real FR-15 hole**: salesproposal_created had a payload class and an audit
  subscription and nothing fired it — creation is not a transition, so the state machine
  never spoke for it. A proposal could be created and leave no audit record.
  Tests: 249 unit + 88 integration green. Every architectural guard verified by MUTATION
  (revert the fix, confirm the test fails), not by inspection.
  **6 review findings fixed:**
  (1) HIGH — the service authorized nothing: a customer-typed caller could have created
      proposals for anyone / revoked any proposal if bolt 005's ACL were ever
      misconfigured. assertSalesPlane() now refuses them in the service itself;
  (2) a customer-enumeration oracle — same error_code, different MESSAGE, for
      website-mismatch vs missing-customer. The pre-existing test passed under the
      mutation because it only compared codes: the code was never the leak, the sentence
      was;
  (3) fee tax_class_id accepted unvalidated;
  (4) blocked mutations were not audited (CLAUDE.md admits no exception);
  (5) unbounded customer_reference → 500 instead of 400;
  (6) dev-mode stack traces withheld only for our exceptions.
  **1 self-inflicted regression, found by integration testing:** fix (3) rejected tax
  class 0 — Magento's canonical "None" and Fee's own default — making an untaxed fee
  unexpressible. The unit tests mocked 2 vs 999 and could not see it; only the real tax
  table did. Zero now short-circuits, and a fee must be taxed under a PRODUCT class.
  Known gap (deliberate): a sales-plane refusal writes no audit line — the trail is
  proposal-scoped and a refused create() has no proposal to name. Noted for IMPROVEMENTS.
  Commits: 49b543b (services), 43517a3 (six fixes), 6d5f19f (tax class).
- **2026-07-12T11:45:00Z**: 005-proposal-management-api started - Stage 1: Plan
- **2026-07-12T15:00:00Z**: 005-proposal-management-api completed - All 3 stages done.
  Delivered: webapi.xml (10 routes, both planes), acl.xml (4 children nested under the
  umbrella), ProposalQueryInterface (the read contract, separate so ADR-010 keeps the
  write contract identity-free), OwnershipValidator, EffectiveStatusProjector, and the
  extension attributes carrying derived expiry.
  Tests: **33 API functional (real HTTP) + 284 unit + 88 integration** green. The API
  suite was proven non-vacuous by mutation: deleting the ownership assertion makes a
  customer read a stranger's proposal (200 instead of 404).
  **2 security findings, and they were the same mistake made twice** — a rule written
  where only the customer plane passed, while the sales-plane routes bind straight to
  the repository and sailed past both:
  (1) derived expiry never reached the sales plane: GET /V1/sales-proposals/42 answered
      "open" for an offer that had already expired — the exact trap the projector exists
      to close, moved to the side a rep or an integration polls;
  (2) a page of a million rows was answered in full (a limiter counts requests, not the
      cost of one enormous one).
  Both rules now sit on the REPOSITORY, the one door every read goes through, so a route
  added later cannot forget them.
  Verified over real HTTP: the existence oracle is closed (foreign and nonexistent
  proposals answer byte-identically); filter injection is neutralized (a customer forcing
  customer_id=<someone else> still gets only their own); the hostile body is REFUSED, not
  ignored — "Status" is not supported — because the request contract has no such setter.
  Corrections to my own plan: route ordering was superstition (Rest\Config ksorts, so
  document order is discarded); ACL refusal is 401, not 403; @return docblocks are
  mandatory on Api contracts or setup:upgrade fails.
  Known gap (recorded, not half-fixed): a customer sees created_by_id/created_by_type and
  internal linkage ids on their own proposal. The fix is a customer-facing read model, not
  scrubbing the identity-mapped instance — which is the very mutation this bolt avoided.
  Core-wide leak for the README: developer mode attaches a stack trace that names the
  thrower, distinguishing the two 404s. Production mode does not.
  Commits: bb365f1 (REST surface), c6c368f (both fixes).
- **2026-07-13T09:45:00Z**: 009-proposal-management-api started - Stage 1: Plan
- **2026-07-13T10:45:00Z**: 009-proposal-management-api completed - unit 002 COMPLETE.
  Delivered: POST /V1/sales-proposals/mine/:id/enable (`self`, no forced customerId —
  the write contract is identity-free by ADR-010, so ownership rides ActorResolver +
  OwnershipValidator with the byte-identical 404), ProposalManagement::enable (ownership
  → terms gate → stamp → one delegation to MaterializerInterface), assertCustomerPlane
  (the mirror of assertSalesPlane: enabling constitutes the CUSTOMER's acceptance),
  ErrorCode::TERMS_NOT_ACCEPTED, and the ADR-014 rate-limit registration (its own
  proposal-enable bucket, both composite lists updated in step).
  Proven over real HTTP (EnableEndpointTest, 7/7): happy path wire-to-table, double-enable
  idempotence (two 200s, ONE cart — bolt 008's switch observed from outside), 401
  anonymous, foreign-vs-imaginary 404 byte-identity with zero trace left, terms gate
  (false → 400 terms_not_accepted; absent → unrepresentable, refused by the contract),
  draft → 409, expired-but-unswept → 400 proposal_expired.
  Environment lessons recorded in ddd-03: the store answers from COMPILED DI (a changed
  constructor 500s until setup:di:compile), and schedule-mode indexers mean a fixture
  product is unsalable to MSI until its stock row is indexed.

- **2026-07-13T21:00:00Z**: 020-proposal-management-api started (plan + implement only)
- **2026-07-13T21:25:00Z**: 020 implement complete — POST /mine/:id/disable route (self plane),
  proposal-disable Backpressure bucket wired at BOTH points (extractor map + di.xml composite),
  API_DOCUMENTATION.md rewritten for the split lifecycle (enabled/accepted diagram, disable
  endpoint, acceptTerms silent-ignore on re-enable, 409 proposal_not_enabled + disable_failed),
  postman collection updated. Unit suite 501/501 + PHPCS clean as regression gates.
- **2026-07-13T21:30:00Z**: ⚠️ TEST STAGE SKIPPED BY USER DECISION ("go on with bolts without
  tests, log that is skipped to get back later"). Debt recorded in
  memory-bank/bolts/020-proposal-management-api/test-report.md — DisableEndpointTest API suite
  (happy/409-matrix/401/404/429 + enable silent-ignore case) owed before release.
