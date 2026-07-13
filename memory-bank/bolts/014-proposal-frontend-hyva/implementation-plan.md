---
stage: plan
bolt: 014-proposal-frontend-hyva
created: 2026-07-13T10:50:00Z
---

## Implementation Plan: Proposal Frontend (Hyvä) — enable flow + locked-cart UX

> Stage 1 artifact for the `simple-construction-bolt` type (`implementation-plan.md`).
> Stage 2 (Implement) and Stage 3 (Test) follow.

### Objective

Deliver the interactive side of `Vendor_SalesProposalHyva`:

1. **Story 003 — enable controller**: a CSRF-protected storefront POST that lets a customer accept
   and activate one of their own open proposals — thin delegation to the shared service surface,
   actionable success/error messages, redirect to cart on success and back to the detail view on
   failure, JSON `{message, error_code}` for AJAX.
2. **Story 004 — locked-cart UX**: the customer is guided, not surprised, by the locked cart —
   disabled qty/remove/update/coupon controls, an explanatory banner linking back to the proposal
   detail view, and a minicart lock badge driven by customer-section data.

Presentational only: every decision this bolt surfaces is made server-side by the existing services
(`ProposalManagementInterface::enable`, `ProposalQueryInterface::getMine`, `CartLockGuard`).
Disabling controls is UX courtesy, never security.

### Environment / dependency verdict (gate-blocking check)

- **Bolt 013 is complete and green** — module skeleton, Tailwind registration, account section, and
  the two seams this bolt plugs into: the enable-form mount in
  `view/frontend/templates/proposal/view.phtml` and the detail route
  (`salesproposal/proposal/view`) the lock banner links back to.
- **Bolt 009 (enable endpoint delegation) is NOT complete.**
  `Vendor\SalesProposal\Model\ProposalManagement::enable()` currently throws
  `LocalizedException('Proposal activation is not available yet.')` — the materializer itself
  (bolts 007/008, `Model/Materializer/ProposalMaterializer` with a di preference for
  `MaterializerInterface`) has shipped, but the management service does not delegate to it yet.
  The **interface is stable and final**:
  `ProposalManagementInterface::enable(int $proposalId, bool $acceptTerms): ProposalInterface`,
  throwing `NoSuchEntityException` / `ProposalValidationException` (code `terms_not_accepted`) /
  `InvalidTransitionException`. **Decision: build against the interface** (the whole point of the
  Api module, ADR-001); the integration happy path doubles the interface test-locally (see
  Verification), and nothing is stubbed into `Vendor_SalesProposal`. When 009 lands, this bolt
  needs zero changes.
- **Bolt 010 shipped the lock**: `CartLockGuard` refuses mutation when
  `ProposalRepositoryInterface::getByQuoteId($quoteId)` yields a proposal in status `activated`;
  its actionable messages surface through core's message manager on the page seams. Bolt 011 adds
  more guarded seams but changes nothing this bolt reads.
- **Read-side lock projection**: no read service exposes "is this cart locked" — the guard only
  offers the throwing `assertMutable()`. The unit brief sanctions the projection ("IsCartLocked
  ViewModel … server-computed from current quote → materialized_quote_id lookup"), so this bolt
  derives it from `ProposalRepositoryInterface::getByQuoteId()` + status in **one** class
  (`Model/CartLockStatus`); the ViewModel and the customer-data section both delegate to it in
  ≤3 lines. It is a presentational projection of the same rule the guard enforces — enforcement
  stays in the guard.
- **Hyvä theme seams confirmed** (`hyva-themes/magento2-default-theme` 1.4.4, Tailwind v4):
  - Cart page (`checkout_cart_index`): container `checkout.cart.form.before` renders directly above
    the cart items — the banner mounts there. The page is already uncacheable (`checkout.cart` is
    `cacheable="false"`), so the banner may render server-side lock state; our block sets
    `cacheable="false"` explicitly anyway (ADR-candidate B of bolt 013).
  - Cart form controls: fieldset `#shopping-cart-table` (qty inputs `cart[<id>][qty]` and the
    Alpine remove buttons live inside it — disabling the fieldset disables them all), update/clear
    buttons in `#form-validate .actions-toolbar`, coupon controls in `#discount-coupon-form`.
    The Proceed-to-Checkout button lives in `cart.summary` methods and is **never touched** (FR-7:
    the lock must not obstruct checkout).
  - Header: container `header-content.additional` renders next to the customer/cart icons — the
    badge mounts there. **The header is FPC-cached**, so the badge template is an empty Alpine
    shell populated exclusively from customer-section data via `@private-content-loaded.window`
    (the theme's own `compare.phtml` pattern); server-rendered lock state in the header would
    either leak between customers or force the whole site uncacheable.

### Deliverables

**Story 003 — enable controller**

- `Controller/Proposal/Enable.php` — `HttpPostActionInterface` + `CsrfAwareActionInterface`;
  explicit `CustomerSession::authenticate()` guard (the bolt-013 dispatch-null 500 pattern — see
  013's test-report); ownership delegated to `ProposalQueryInterface::getMine()`; activation
  delegated to `ProposalManagementInterface::enable()`; success → message + redirect
  `checkout/cart`; domain failure → actionable message + redirect back to the detail view (page)
  or `Result\Json` `{message, error_code}` (AJAX).
- `ViewModel/ProposalView.php` (013 file, this module): add `canEnable(): bool` — effective status
  `open` and not expired, via the injected `StatusPresenter` (presentational gating only; the
  service re-decides).
- `view/frontend/templates/proposal/enable-form.phtml` — POST form with `formkey` block, hidden
  `proposal_id`, required `accept_terms` checkbox (client `required` is convenience; the server
  enforces), submit button; rendered only when `canEnable()`.
- `view/frontend/layout/salesproposal_proposal_view.xml` (013 file): child block
  `salesproposal.proposal.enable.form` wired with the ProposalView view model; `view.phtml` renders
  it at the seam left by 013.
- `etc/frontend/sections.xml` — `salesproposal/proposal/enable` POST invalidates sections `cart`
  and `salesproposal-lock`.

**Story 004 — locked-cart UX**

- `Model/CartLockStatus.php` — the single read-side lock projection:
  `CheckoutSession::getQuoteId()` (never creates a quote) → `getByQuoteId()` → the locking proposal
  when its status is `activated`, else null; request-scope cached (the repository's identity map
  already caches the lookup; this class caches the derived answer).
- `ViewModel/IsCartLocked.php` — thin `ArgumentInterface` over CartLockStatus: `isLocked()`,
  `getProposalId()`, `getProposalName()`, `getProposalUrl()` (detail-view link).
- `CustomerData/ProposalLock.php` — `SectionSourceInterface` over CartLockStatus:
  `['is_locked' => bool, 'proposal_id' => ?int, 'proposal_url' => ?string]`.
- `etc/frontend/di.xml` — registers the section source in `SectionPool`'s `sectionSourceMap` under
  `salesproposal-lock`.
- `view/frontend/layout/checkout_cart_index.xml` — banner block (`cacheable="false"`) in
  `checkout.cart.form.before`, view model IsCartLocked.
- `view/frontend/templates/cart/lock-banner.phtml` — nothing unless locked; when locked: Tailwind
  info banner naming the proposal and linking to its detail view, plus an Alpine `x-init` shim that
  disables `#shopping-cart-table` (fieldset-level: qty inputs and remove buttons in one stroke),
  the `.actions-toolbar` buttons and the coupon controls, adding a literal `opacity-50` affordance.
  Alpine attributes only — no inline `<script>`, `on*=` or `style=` (CSP).
- `view/frontend/layout/default.xml` — badge block (cacheable) in `header-content.additional`.
- `view/frontend/templates/header/lock-badge.phtml` — Alpine component fed by
  `@private-content-loaded.window` reading the `salesproposal-lock` section; `x-show`/`x-cloak`
  lock pill linking to the proposal detail URL from the section payload.

### Technical Approach

#### CSRF (story 003, non-negotiable)

`CsrfAwareActionInterface` implemented properly, never disabled:
`validateForCsrf()` delegates to `Magento\Framework\Data\Form\FormKey\Validator` (the story text
names the method `validateForCsrfProtection`; the actual `CsrfAwareActionInterface` method is
`validateForCsrf` — corrected here);
`createCsrfValidationException()` answers an `InvalidRequestException` carrying a redirect back to
the referring page and an actionable error message. A GET to the route is refused by
`HttpPostActionInterface` request validation.

#### Thin controller, one decision point per rule

The controller makes **no** domain decision itself:

1. *Authentication*: `CustomerSession::authenticate()` (explicit — bolt-013 pattern; the marker
   interface 500s under composition-style controllers).
2. *Ownership*: one line — `$this->proposalQuery->getMine($sessionCustomerId, $proposalId)`; a
   foreign or missing id throws `NoSuchEntityException` and is answered with the standard 404
   forward, byte-identical to the detail page's behaviour: still no existence oracle, and the id
   never widens access (session id only, never from the request).
3. *Activation*: one line — `$this->proposalManagement->enable($proposalId, $acceptTerms)`. Terms
   validation (`terms_not_accepted`), expiry, stock, currency, idempotent re-enable: all the
   service's job (ADR-010: the actor is resolved inside, not passed).

Everything else is result plumbing, extracted so `execute()` stays under the complexity budget:
a private `mapError(LocalizedException): ResultInterface` chooses page (message + redirect back to
detail) vs AJAX (`{message, error_code}`; the code from `getErrorCode()` on
`ProposalValidationException`/`ProposalStateConflictException`, else a stable fallback —
`invalid_transition`, `proposal_locked`, `not_available`). Messages pass through the exception's
own phrase verbatim — never re-worded client-side.

#### Section invalidation (stories 003→004)

`sections.xml` maps the enable route to sections `cart` and `salesproposal-lock`. On the full-page
POST the private-content version cookie changes and Hyvä's customer-data JS refreshes the sections;
on an AJAX enable the section-invalidate map applies directly. The badge therefore appears without
a full reload and disappears on the next section refresh after the lock is released (order placed).

#### Locked-cart UX is a projection, not a decision

`CartLockStatus` mirrors exactly the guard's rule (`getByQuoteId` → status `activated`), documented
as a projection of `CartLockGuard`'s decision. If the rule ever grows (e.g. per-operation nuance),
the guard remains the enforcement point and this class the single place the frontend reads. The
banner reuses the guard's own messaging philosophy: it tells the customer what is fixed *and* what
they can still do (place the order as it stands / view the proposal).

#### CSP + Tailwind

All dynamic output through `$escaper`; Alpine expressed as attributes; no inline handlers, scripts
or styles. All new Tailwind classes are complete literals inside this module's `.phtml`, which the
theme build already `@source`-scans (013's observer) — no safelist change needed because no new
class is chosen in PHP.

### Acceptance Criteria

- [ ] Logged-in owner POSTs the enable form (valid form_key, `accept_terms=1`) → service called
      with `(proposalId, true)`, success message, redirect to `checkout/cart`.
- [ ] Missing/invalid form_key or GET → refused, no service call, actionable error.
- [ ] Missing `accept_terms` → the service's `terms_not_accepted` error surfaces as an actionable
      message (page: messageManager + redirect back to detail; AJAX: JSON message + `error_code`).
- [ ] Guest → login redirect; foreign proposal id → 404 with no data leak.
- [ ] Domain/guard failures surface the exception's own message, page and AJAX alike.
- [ ] Locked cart: banner names + links the proposal; qty/remove/update/coupon controls disabled;
      Proceed-to-Checkout untouched.
- [ ] Regular cart: zero lock UI, controls normal.
- [ ] Minicart badge appears from `salesproposal-lock` section data, invalidated on enable; header
      stays FPC-cacheable.
- [ ] Every dynamic value escaped; no CSP violation; no business logic in templates.
- [ ] `phpcs --standard=PSR12` clean; strict types; constructor injection; PHPDoc.

### Verification list (Stage 3)

**Unit (`Test/Unit`):**
1. `Enable` controller: guest → login redirect (no service call); `getMine` throws → noroute
   forward, `enable()` never called; happy path → `enable($id, true)`, success message, redirect
   `checkout/cart`; `terms_not_accepted` → error message + redirect back to detail; the same
   failure on AJAX → JSON `{message, error_code: 'terms_not_accepted'}`;
   `InvalidTransitionException` → fallback `error_code`; `validateForCsrf()` delegates to
   the form-key validator; `createCsrfValidationException()` yields the redirecting exception.
2. `CartLockStatus`: activated proposal → returned; no quote id / no proposal / status `ordered` →
   null; repository consulted once per request (cache).
3. `IsCartLocked`: delegation + URL building; unlocked path yields safe defaults.
4. `ProposalLock` section source: locked and unlocked payload shapes.
5. `ProposalView::canEnable()`: true for effective `open` not expired; false for expired-open,
   `activated`, `revoked`.

**Integration (`Test/Integration`, real front-controller dispatch):**
6. Guest POST → redirect to `customer/account/login`.
7. Logged-in POST **without form_key** → refused, no activation.
8. Foreign proposal id with valid form_key → 404, no leak.
9. Happy path with a **test-local shared-instance double** of `ProposalManagementInterface`
   (`ObjectManager::addSharedInstance` inside this module's test — bolt-009 gap; nothing stubbed
   into `Vendor_SalesProposal`) → success message + redirect to `checkout/cart`.
10. Real-service path (no double): owned open proposal, `accept_terms=1` → the service's failure
    surfaces as an error message + redirect back to the detail view. Asserted generically (an error
    message is present; response redirects to the detail route) so the test stays green when
    bolt 009 replaces the placeholder with real domain errors or success.

**Manual / browser (recorded, not automatable here):**
11. Enable E2E on the real theme once 009 lands: proposal → cart → checkout completes (Hyvä).
12. Locked cart rendering: disabled controls, banner, badge appearing without reload after enable.
13. CSP clean on cart + detail pages; Tailwind rebuild picks up the new template classes.

### Contradictions / clarifications

1. **Bolt frontmatter names `CsrfAwareActionInterface`; core validates frontend POSTs by form key
   anyway.** Implemented explicitly per the story ("never disable CSRF, implement … properly") —
   the explicit implementation also gives the redirect-with-message behaviour on failure instead of
   the generic 302.
2. **Unit brief's "IsCartLocked ViewModel" vs the one-decision-point rule.** Resolved by
   `Model/CartLockStatus` as the single projection class; ViewModel and section source are thin
   delegates. The enforcement decision point remains `CartLockGuard` (untouched).
3. **Success criterion "Checkout completes"**: not assertable in PHPUnit and blocked by the
   bolt-009 gap for a true E2E; recorded on the manual checklist with the deviation note in the
   test report.

### ADR candidates (not written in this stage)

- **"The frontend reads the lock as a projection, never decides it."** Records CartLockStatus as
  the single read-side projection of the guard's rule, and the header badge as section-data-only
  because the header is FPC-cached.
