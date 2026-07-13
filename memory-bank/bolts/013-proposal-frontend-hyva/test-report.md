---
stage: test
bolt: 013-proposal-frontend-hyva
created: 2026-07-13T10:30:00Z
---

## Test Report: Proposal Frontend (Hyvä) — read side (bolt 013)

### Summary

| Check | Result |
|---|---|
| Unit tests (`Test/Unit`) | **28/28 passed**, 63 assertions |
| Integration tests (`Test/Integration`) | **6/6 passed**, 13 assertions |
| PSR-12 (`phpcs --standard=PSR12 app/code/Vendor/SalesProposalHyva`) | clean, exit 0 |

Commands, executed inside ddev (host PHP is 8.4 without intl and must not be trusted):

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposalHyva/Test/Unit
  → OK (28 tests, 63 assertions)
ddev exec "cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
  ../../../app/code/Vendor/SalesProposalHyva/Test/Integration"
  → OK (6 tests, 13 assertions)
ddev exec vendor/bin/phpcs --standard=PSR12 app/code/Vendor/SalesProposalHyva
  → no output, exit 0
```

### Unit suite — what each class proves

- **`Test/Unit/Observer/RegisterModuleForHyvaConfigTest`** — the `hyva_config_generate_before`
  observer appends exactly one `['src' => <module path>]` record to the config DataObject and
  preserves the `extensions` entries other modules registered before it. This is the mechanism the
  Tailwind v4 build discovers the module by; a regression here silently un-styles the whole section.
- **`Test/Unit/ViewModel/StatusPresenterTest`** — every `effective_status` maps to its label and to
  a **complete literal** Tailwind badge class string (purge-safety rule); an unknown status falls
  back to the safe default badge without throwing; the presented status comes from the
  `effective_status` extension attribute and the `is_expired` flag, never from `getStatus()` — an
  open-in-the-column but expired-in-fact proposal presents as "Expired" (ADR-009, FR-10); expiry
  timestamps render in the store timezone, and a proposal without `expires_at` renders none.
- **`Test/Unit/ViewModel/ProposalListTest`** — the list ViewModel hands `listMine()` the customer id
  taken from the **session**, never a request value (ownership-by-construction); the result is
  request-cached (one query per request); an anonymous/absent customer id short-circuits to an empty
  list; a failing read degrades to an empty list and an operational log line, never a fatal page;
  presentation calls delegate to StatusPresenter/CurrencyFormatter; the detail URL is built from the
  proposal's own entity id.
- **`Test/Unit/ViewModel/ProposalViewTest`** — the detail ViewModel passes session customer id plus
  request `proposal_id` to `getMine()` and caches the single ownership-checked load for the request;
  `NoSuchEntityException` from a foreign or missing id propagates to the caller (the controller's
  404 guard) — the legal and the illegal path are both covered; items/fees/totals project through;
  the ADR-012 duty is pinned: the total label reads "Total (excl. tax & shipping)" and the
  explanatory note promises tax and shipping at checkout while promising **no** promotion or
  free-shipping benefit.
- **`Test/Unit/ViewModel/CurrencyFormatterTest`** — amounts format in the proposal's snapshotted
  currency without reconversion and without wrapper markup (the caller escapes the plain string).

### Integration suite — real dispatch through the front controller

- **`Test/Integration/Controller/Proposal/IndexTest`**
  - `testGuestIsRedirectedToLogin` — a guest requesting `salesproposal/proposal/index` is redirected
    to `customer/account/login`.
  - `testCustomerSeesOnlyOwnProposals` — a logged-in customer's list page (HTTP 200) renders their
    own fixture proposal and contains no link to another customer's proposal id.
- **`Test/Integration/Controller/Proposal/ViewTest`**
  - `testGuestIsRedirectedToLogin` — guest on the detail route → login redirect.
  - `testOwnerSeesOwnProposalDetail` — the owner gets HTTP 200 with the hydrated detail.
  - `testForeignProposalIsNotFound` — another customer's proposal id answers as a 404 (noroute), not
    a leak and not a distinguishable "forbidden": the page is not an existence oracle.
  - `testMissingProposalIsNotFound` — a nonexistent id answers identically to the foreign one.

### The dispatch-null 500 proof

The controllers deliberately do **not** implement the `Magento\Customer\Controller\AccountInterface`
marker the plan originally proposed. During implementation the guest-redirect integration tests
failed against that variant with an HTTP **500**: core's `Magento\Customer\Controller\Plugin\Account`
returns `null` for a denied guest and relies on the deprecated `AbstractAction::dispatch()` to
coalesce that null into a response — a composition-style controller (plain
`HttpGetActionInterface::execute(): ResultInterface`) hands the null to `Http::launch()`, which has
no result to render and answers 500 where the guest should get the login page.

The shipped pattern — an explicit `CustomerSession::authenticate()` guard returning a strict
`Redirect` result — makes the same core call the plugin makes (it records the return-after-login URL
and prepares the redirect) while keeping `execute()`'s non-nullable contract. The two
`testGuestIsRedirectedToLogin` tests dispatch the production front controller and pin the correct
behaviour: **any regression back to the marker-interface pattern turns these green redirect
assertions into 500s.** The rationale is recorded in both controllers' class docblocks so the next
controller (bolt 014's enable POST) copies the working pattern.

### Not automatable in PHPUnit — manual/browser checklist (carried to 014's E2E pass)

- Tailwind: a module-only utility class survives `hyva:config:generate` + theme rebuild (purge).
- CSP: both pages clean under the 2.4.4+ policy (no `unsafe-inline` violations; Alpine attributes
  only, badge classes via the `@source inline()` safelist in `tailwind-source.css`).
- Rendering fidelity: long name/reference truncation, zero-item + fees-only proposal, store-timezone
  expiry display.
- Disabled-module smoke: domain and REST API unaffected with `Vendor_SalesProposalHyva` disabled.

### Verdict

All acceptance criteria of the implementation plan that are assertable in PHPUnit are green; the
FPC criterion is enforced structurally (`cacheable="false"` on both page blocks) and the Tailwind/
CSP criteria are on the manual checklist above. Stage 3 complete; the bolt closes with the seams for
014 (enable form mount in `view.phtml`, detail-route link target for the lock banner) in place.
