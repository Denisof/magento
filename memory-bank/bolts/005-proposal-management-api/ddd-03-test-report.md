---
stage: test
bolt: 005-proposal-management-api
created: 2026-07-12T15:00:00Z
---

## Test Report: the REST surface (bolt 005)

### Summary

| Check | Result |
|---|---|
| **API functional tests (real HTTP)** | **33/33 passed**, 168 assertions |
| Unit tests | **284/284 passed** (276 SalesProposal + 8 Api) |
| Integration tests | **88/88 passed** |
| PSR-12 | clean |
| `setup:upgrade` / `setup:di:compile` | green |
| Security review | 3 findings — 2 fixed, 1 recorded with reasoning |
| Standards review | strip-and-force, non-mutation and oracle closure all verified airtight |

**405 tests in total.** Every call in the API suite leaves the PHP process, crosses nginx, and is
authenticated by Magento's own token stack. Nothing about the HTTP layer is simulated.

### The suite is not vacuous — proven by mutation

Deleting the single line `$this->ownershipValidator->assertOwnedBy($proposal, $customerId);` from
`ProposalQuery::getMine()` makes the customer-plane test fail with
*"Failed asserting that 200 is identical to 404"* — **a customer reading a stranger's proposal**.
The test that claims to close the ownership hole actually closes it.

### What the reviews found — and the one mistake I made twice

Both security findings were **the same error**: I put a rule where the customer plane happened to
pass, and the sales-plane routes bind *straight to the repository* — so both sailed past it.

**1. [MEDIUM] Derived expiry never reached the sales plane.** `GET /V1/sales-proposals/42` answered
`status: "open"` for an offer whose expiry had gone by, with **no derived answer at all** — precisely
the trap the projector exists to close ("a caller believes an expired offer is live"), relocated to
the side where a sales rep or an integration polls it.

**2. [LOW→real] A page of a million rows was answered in full.** `searchCriteria[pageSize]=1000000`.
And the rate limiter that arrives in bolt 012 counts *requests* — it says nothing about the cost of
one enormous one.

**The fix for both is the same, and it is better than the original design**: put the rule on the
**repository**, the one door every read goes through. Projection and the page cap are now plugins
there. *A route added next year cannot forget them, because there is nothing left to remember.*
Verified live:

```
sales-plane GET /sales-proposals/6  → extension_attributes {"is_expired":true,"effective_status":"expired"}
                                       stored status: open      ← still untouched
sales-plane list, pageSize=1000000  → page_size: 200            ← clamped
```

### Verified over real HTTP

- **The existence oracle is closed.** A foreign proposal and a nonexistent one return byte-identical
  bodies; only the id the caller themselves supplied differs.
- **Filter injection is neutralized.** A customer sending
  `searchCriteria[...][field]=customer_id&value=<someone else>` gets **only their own** proposals.
  Strip-and-force, verified by the standards review to strip **every** group and **every** condition
  type (`eq`, `neq`, `in`, …), forcing the owner filter into its own AND'd group.
- **The hostile body is *refused*, not ignored — stronger than designed.** `status`, `grand_total`,
  `created_by_type`, `entity_id`, `row_total` have no setter on the request contract, so
  `ServiceInputProcessor` answers **400 `"Status" is not supported`**. And so does
  `extension_attributes: {is_expired: false}` — the derived attributes are declared on
  `ProposalInterface`, deliberately not on the request contract. **The field is unrepresentable, not
  merely dropped.** That is ADR-004's real payoff: the defense is the *shape of the type*, not a
  validation rule someone could forget to update.
- **ACL granularity is real.** A role granted only `::view_all` reads fine and is refused create,
  items, open and revoke — each naming the exact missing resource.
- **Derived expiry without corruption.** The row still says `open` in the database after the read.

### Corrections to the plan (the plan was wrong, the code is right)

- **My route-ordering rule was superstition.** `Rest\Config` `ksort()`s routes — document order is
  *discarded* — which is why core safely declares `/carts/:cartId` *before* `/carts/mine`. Replaced
  with the real mechanism, and proved from outside.
- **ACL refusal is 401, not 403.** Core's `RequestValidator::checkPermissions()` throws
  `HTTP_UNAUTHORIZED`. The tests assert 401.
- **`@return` docblocks are mandatory** on every Api contract: `TypeProcessor` reads the docblock, not
  the signature, and `setup:upgrade` fails outright without them. This overrides the project's
  "no redundant `@return`" rule; each interface records why.

### Known gap, recorded rather than half-fixed

**A customer sees `created_by_id`, `created_by_type`, `materialized_quote_id` and `order_id` on their
own proposal.** It is not an ownership bypass — the proposal is theirs — but it is unnecessary
internal-identifier disclosure (a staff user id) in a module otherwise fastidious about exactly this.

The correct fix is a **customer-facing read model**: a response DTO that omits them. What it is *not*
is scrubbing fields on the returned instance — that is the identity-mapped object (ADR-005), and
mutating it is the very bug this bolt was written to avoid. A design change deserves a design, not a
patch. Recorded for IMPROVEMENTS.md.

### A core-wide leak worth knowing about

In **developer mode**, Magento attaches a `trace` to every error, and the trace names the thrower —
`OwnershipValidator::assertOwnedBy()` for a foreign proposal versus `ProposalRepository::get()` for a
missing one. The `message` and `parameters` are identical, but the trace distinguishes them. Production
mode emits no trace, and Magento's own test helper strips it before comparing bodies for exactly this
reason. **A store running developer mode publicly leaks this** — a core-wide issue, not one this module
can fix, but it belongs in the README's deployment notes.

### Harness notes for whoever runs this next

- API tests: `ddev exec bash -c 'cd /var/www/html/dev/tests/api-functional && php -d memory_limit=-1
  ../../../vendor/bin/phpunit -c phpunit_rest.xml --testsuite "Vendor SalesProposal REST API functional tests"'`
- They run **against the installed store** (`TESTS_MAGENTO_INSTALLATION=disabled`) rather than
  reinstalling. This is deliberate and load-bearing: `WebApiApplication::install()` rewrites
  `app/etc/env.php`, and `TESTS_CLEANUP=enabled` would run `setup:uninstall` against **the live
  database**. The tests share the store's DB, which is all the framework actually requires.
- Tokens come from real admin users + roles, not OAuth integrations: 2.4.7's
  `BearerTokenValidator` rejects an integration access token as a Bearer unless
  `oauth/consumer/enable_integration_as_bearer` is switched on (default off). A test that had to turn a
  security setting *on* to pass would be testing a store nobody runs.

### Verdict

Bolt 005 complete. The REST surface is exposed and every security property it claims is verified from
the outside, over HTTP, by tests that fail when the property is removed. The two review findings were
the same mistake made twice — a rule placed where only one plane passed — and the fix moved both to the
one door every read must go through.
