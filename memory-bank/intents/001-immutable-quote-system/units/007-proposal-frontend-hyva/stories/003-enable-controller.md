---
id: 003-enable-controller
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: should
created: 2026-07-11T20:40:00Z
assigned_bolt: 014-proposal-frontend-hyva
implemented: true
depends_on: [001-hyva-module-skeleton]
---

# Story: 003-enable-controller

## User Story

**As a** registered customer
**I want** to enable a proposal from its detail view with a single button
**So that** the proposal becomes my active cart and I am taken straight to cart/checkout to complete the purchase

## Acceptance Criteria

- [ ] **Given** a logged-in customer viewing one of their `open` proposals, **When** they submit the enable form (POST with valid form_key and the required T&C acceptance checkbox checked → `accept_terms=1`), **Then** the controller delegates to the shared `ProposalManagement::enable`, the proposal materializes as the active cart, and the customer is redirected to cart/checkout
- [ ] **Given** the enable form submitted without the T&C checkbox checked, **When** the request reaches the service, **Then** the server-side `terms_not_accepted` validation error surfaces as an actionable message (client-side `required` on the checkbox is convenience only — the server remains the enforcement point)
- [ ] **Given** an enable request without a valid form_key or via GET, **When** it reaches the controller, **Then** `CsrfAwareActionInterface` handling rejects it (no enable occurs) and the customer sees an actionable error
- [ ] **Given** the service throws a domain/guard error (e.g. expired proposal, currency drift, out-of-stock item), **When** the enable POST is a page request, **Then** the actionable message from the exception surfaces via `messageManager` and the customer is redirected back to the proposal detail view with no state change
- [ ] **Given** the same failure on an AJAX request, **When** the controller responds, **Then** it returns JSON containing the actionable message and a machine-readable `error_code`
- [ ] **Given** an already-activated proposal, **When** the customer enables it again, **Then** the idempotent service switches the existing materialized cart back to active (no duplicate quote) and the redirect proceeds normally
- [ ] **Given** a guest or a customer who does not own the proposal, **When** they POST enable, **Then** the request is denied server-side (login redirect / ownership error) with no data leak

## Technical Notes

- Controller implements `HttpPostActionInterface` + `CsrfAwareActionInterface`; form_key validation per FR-16 / NFR Security — never disable CSRF, implement `createCsrfValidationException` / `validateForCsrfProtection` properly
- Thin controller: delegates to the shared `ProposalManagement::enable` service (same contract the REST `POST /V1/sales-proposals/mine/:id/enable` uses) in ≤3 lines of decision logic; all validation, ownership, expiry, and materialization checks are server-side in the service (units 002/003)
- Error surfacing: catch domain exceptions, never bare `\Exception` handling that swallows the cause; map exception → actionable `messageManager` error for page requests, `Magento\Framework\Controller\Result\Json` with `message` + `error_code` for AJAX (detect via request `isAjax`/Accept)
- On success, invalidate the customer-section data (`sections.xml` action route match) so the minicart reflects the newly activated cart (consumed by story 004)
- Redirect target: cart (or checkout) on success; proposal detail on failure — messages must tell the customer what to do next (e.g. "This proposal expired on …")
- Strict types, PSR-12, constructor injection, PHPDoc per project standards

## Dependencies

### Requires
- 001-hyva-module-skeleton (module, routes)
- ProposalManagement::enable service contract (unit 002) and materialization (unit 003) — external to this unit

### Enables
- 004-locked-cart-ux (locked cart exists only after a successful enable; section invalidation feeds the minicart badge)

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| Enable attempt on a proposal whose `expires_at` passed (before cron ran) | Service rejects via read-time expiry; customer sees an actionable "proposal expired" message, no cart change |
| Same failure, AJAX vs page request | AJAX gets JSON `{message, error_code}`; page request gets a `messageManager` error + redirect back to the detail view — same underlying message |
| Double-submit (rapid double click) | Idempotent enable: second call switches to the already-materialized cart; no duplicate quote, no error shown to the customer |
| Out-of-stock item at enable time | Activation blocked server-side with the actionable message naming the problem; never a silent qty reduction |

## Out of Scope

- Materialization, expiry, stock, and currency checks themselves (units 002/003 — this story only surfaces their outcomes)
- Locked-cart presentation (story 004)
- Luma fallback theme, admin UI, guest access
- REST enable endpoint (unit 002; shares the same service)
