---
stage: test
bolt: 014-proposal-frontend-hyva
created: 2026-07-13T13:30:00Z
---

## Test Report: Proposal Frontend (Hyvä) — enable flow + locked-cart UX (bolt 014)

### Summary

| Check | Result |
|---|---|
| Unit tests (`Test/Unit`, whole module) | **49/49 passed**, 121 assertions (21 new for this bolt) |
| Integration tests (`Test/Integration`, whole module) | **14/14 passed**, 39 assertions (8 new) |
| PSR-12 (`phpcs --standard=PSR12 app/code/Vendor/SalesProposalHyva`) | clean, exit 0 |

Commands, executed inside ddev (host PHP is 8.4 without intl and must not be trusted):

```
ddev exec vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Vendor/SalesProposalHyva/Test/Unit
  → OK (49 tests, 121 assertions)
ddev exec "cd dev/tests/integration && ../../../vendor/bin/phpunit -c phpunit.xml \
  ../../../app/code/Vendor/SalesProposalHyva/Test/Integration"
  → OK (14 tests, 39 assertions)
ddev exec vendor/bin/phpcs --standard=PSR12 app/code/Vendor/SalesProposalHyva
  → no output, exit 0
```

### Unit suite — what the new classes prove

- **`Test/Unit/Controller/Proposal/EnableTest`** (8 tests) — the controller decides nothing itself:
  a guest is redirected to login before any service is consulted; a foreign or missing proposal id
  (`getMine()` throwing `NoSuchEntityException`) answers as the standard noroute forward with
  `enable()` never called — the enable route is no more an existence oracle than the detail page;
  the happy path delegates exactly `enable($proposalId, true)` and redirects to `checkout/cart`
  with a success message; a `terms_not_accepted` refusal surfaces the service's own phrase via
  messageManager plus a redirect back to the detail view on a page request, and as JSON
  `{message, error_code: 'terms_not_accepted'}` on AJAX; an exception without its own code falls
  back to a stable one (`invalid_transition`); `validateForCsrf()` delegates to the core form-key
  validator, and `createCsrfValidationException()` yields the redirecting `InvalidRequestException`
  with an actionable message.
- **`Test/Unit/Model/CartLockStatusTest`** (5 tests) — the single read-side lock projection mirrors
  the guard's rule exactly: an `activated` linked proposal locks; no session quote (answered
  without any repository lookup), no linkage, or an `ordered` proposal is unlocked; the answer is
  derived once per request.
- **`Test/Unit/ViewModel/IsCartLockedTest`** (2 tests) — thin delegation: the locking proposal
  projects to id/name/detail-URL for the banner; an unlocked cart answers safe empty values and
  never builds a URL.
- **`Test/Unit/CustomerData/ProposalLockTest`** (2 tests) — the section source yields the badge
  payload (`is_locked`, `proposal_id`, `proposal_url`) when locked and an explicit all-clear when
  not.
- **`Test/Unit/ViewModel/ProposalViewTest::testCanEnableFollowsTheEffectiveStatusAndExpiry`**
  (4 data-provided cases) — the enable-form gate follows the projected `effective_status` and
  `is_expired`, never `getStatus()` (asserted with `expects(never())` on the raw getter): only an
  effectively open, unexpired offer shows the button; expired-open, activated and revoked do not.

### Integration suite — real dispatch through the production stack

- **`Test/Integration/Controller/Proposal/EnableTest`** (5 tests)
  - `testGuestIsRedirectedToLogin` — a guest POST (even with a valid form key) → login redirect,
    the service never called.
  - `testPostWithoutValidFormKeyIsRefusedBeforeTheService` — CSRF validation refuses the request
    before the controller body runs: no `enable()` call, redirect + error messages. *Harness note:*
    `AbstractController::dispatch()` silently injects a **valid** form key into any POST carrying
    none, so the missing-form-key case is exercised with an explicitly invalid key — the identical
    `validateForCsrf()` refusal path.
  - `testForeignProposalIsNotFound` — another customer's proposal id answers 404; the activation
    service is never consulted.
  - `testEnableActivatesTheProposalAndRedirectsToTheCart` — happy path: `enable($id, true)` called
    once, success message, redirect to `checkout/cart`.
  - `testServiceRefusalSurfacesAndRedirectsBackToTheDetailView` — `accept_terms` absent →
    `enable($id, false)`; the service's `terms_not_accepted` message surfaces verbatim via
    messageManager and the response redirects back to `salesproposal/proposal/view`.
- **`Test/Integration/Controller/CartLockBannerTest`** (3 tests)
  - `testLockedCartRendersTheBannerLinkingToTheProposal` — a real quote (cart fixture) linked to an
    `activated` proposal renders the cart page (HTTP 200) with the lock banner and the link back to
    the proposal detail view, through the production layout, ViewModel and template.
  - `testRegularCartRendersNoLockUi` — the same quote without a linkage renders zero lock UI.
  - `testProposalLockSectionAnswersTheBadgePayload` — the `salesproposal-lock` customer section is
    genuinely wired into the section pool: `customer/section/load/?sections=salesproposal-lock`
    answers `is_locked: true` with the proposal id and detail URL for the linked quote — exactly
    the payload the FPC-cached header badge consumes.

### Deviations and decisions

1. **Bolt 009 has since shipped — the doubles were retired, the controller needed zero changes.**
   The controller was built against `ProposalManagementInterface`, not the placeholder, exactly as
   planned; once bolt 009 landed the real `enable()` (ownership → terms gate → materializer), the
   two outcome-dependent integration tests
   (`testEnableActivatesTheProposalAndRedirectsToTheCart`,
   `testTermsNotAcceptedSurfacesAndRedirectsBackToTheDetailView`) were switched from a test-local
   `ProposalManagementInterface` double to the real service — no controller edits were needed to
   make that swap. The happy path now asserts a real proposal transitions to `activated` with a
   real `materialized_quote_id`; the terms-refusal path asserts the real
   `ErrorCode::TERMS_NOT_ACCEPTED` message (HTML-escaped exactly as the message manager renders it)
   and that nothing changed. **Nothing is stubbed into `Vendor_SalesProposal`.**
2. **The CSRF method is `validateForCsrf`.** The story text names `validateForCsrfProtection`; the
   actual `CsrfAwareActionInterface` method is `validateForCsrf(RequestInterface): ?bool`.
   Implemented and tested against the real interface.
3. **The header badge carries no server-rendered state.** The header is served from full page
   cache, so the badge is an empty Alpine shell fed exclusively by the `salesproposal-lock`
   customer section (invalidated on the enable route via sections.xml, refreshed with the private
   content version on the full-page POST). Rendering lock state into the header block would leak
   between customers or force the site uncacheable.
4. **One projection class for the read side.** "Is this cart locked" is answered in exactly one
   place, `Model/CartLockStatus` (session quote id → `getByQuoteId()` → `activated` locks); the
   banner ViewModel and the section source delegate in ≤3 lines. This mirrors — deliberately does
   not replace — the rule `CartLockGuard` enforces; enforcement remains server-side in the guard,
   and the disabled controls are labelled courtesy UX in the template itself.
5. **Bolt 011 (additional guard seams) is still open** but purely server-side; the guard message
   pass-through this bolt renders was verified against the existing `CartLockGuard` messages
   (bolt 010), which surface via the standard message block on cart POSTs.

### Not automatable in PHPUnit — manual/browser checklist

- Full enable E2E driven through the rendered theme (detail page → accept terms → click Enable →
  locked cart → click Proceed to Checkout → place order) — still browser-only. The domain outcome
  the click-path would exercise is now proven in PHPUnit from two directions: this bolt's
  `EnableTest` proves the real service really activates the proposal and links a real quote, and
  bolt 011's `LockedCheckoutCompletionTest` (cart-lock-guard bolt) proves shipping, billing, payment
  and `placeOrder` all succeed on that same kind of locked/materialized quote with the negotiated
  price intact. What remains manual is purely the rendered click-path, not the domain behavior — the
  lock UX deliberately leaves the checkout button and flow untouched (FR-7).
- Badge appearing in the header without a reload after enable (section invalidation), and
  disappearing after order placement releases the lock.
- Disabled-controls shim against the live theme markup (`#shopping-cart-table` fieldset,
  update/clear buttons, coupon form): qty, remove, update and coupon are inert; Proceed to
  Checkout stays active.
- Tailwind rebuild (`hyva:config:generate` + theme build) picks up the new template classes; CSP
  clean on the cart page, detail page and header (Alpine attributes only, no inline handlers).

### Verdict

Every acceptance criterion of the implementation plan that is assertable in PHPUnit is green
through the production dispatch path; the remaining criteria are structural (FPC-safety by
construction) or on the manual checklist above with their bolt-009 dependency named. Stage 3
complete — the bolt, the unit and the intent's frontend close here.
