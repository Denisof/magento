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
