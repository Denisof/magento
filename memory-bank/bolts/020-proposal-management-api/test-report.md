---
stage: test
bolt: 020-proposal-management-api
created: 2026-07-13T21:30:00Z
status: SKIPPED-BY-USER
---

## Test Report: 020-proposal-management-api — ⚠️ TESTS SKIPPED (user decision)

**The user directed 2026-07-13: "go on with bolts without tests, log that is skipped to
get back later."** This bolt shipped WITHOUT its test stage. This file is the debt
record.

### What ran anyway (pre-existing gates, cheap)

- Unit suite: 501/501 green after the extractor/config additions (proves nothing broke,
  not that the new route works).
- PHPCS PSR-12: clean.

### DEBT — API tests to write when picked back up

Per the story's acceptance criteria and the project standard (per endpoint: happy path,
401/403 per auth plane, 400/409 validation, 429, cross-customer denied), the disable
route needs, in `Test/Api/` (suggested: `DisableEndpointTest`):

1. Happy path: enabled proposal → POST disable → 200, body `status: "accepted"`,
   `materialized_quote_id` retained; customer's active cart is not the parked one.
2. 409 `proposal_not_enabled` on: double disable, an `open` proposal, an `ordered` one.
3. 401 without a token; 404 (oracle-closing) for a foreign customer's proposal.
4. 429 + Retry-After under the `proposal-disable` bucket (both wiring points: extractor
   map AND di.xml composite — a regression in either leaves the route silently
   unlimited; the test is the proof, CP3 finding 9).
5. Enable-route contract change: POST enable on an `accepted` proposal WITHOUT
   `acceptTerms` → 200 (silent-ignore, documented) — client-visible behavior that has
   integration coverage (bolt 019) but no API-plane test.

Note: RateLimitTest in this environment is blocked by a pre-existing token-service
lockout (bolt 018 test report, finding 2) — fix that environment issue first or the
429 test will false-fail.

### What IS covered without API tests

The service behavior beneath the route (ownership, status gate, park/restore
atomicity, terms gating) has full unit + integration coverage from bolt 019; this
bolt added only route XML, the rate-limit wiring, and documentation.
