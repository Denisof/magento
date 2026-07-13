---
stage: test
bolt: 021-proposal-frontend-hyva
created: 2026-07-13T21:20:00Z
status: SKIPPED-BY-USER
---

## Test Report: 021-proposal-frontend-hyva — ⚠️ TESTS SKIPPED (user decision)

**The user directed 2026-07-13: "go on with bolts without tests, log that is skipped to
get back later."** This bolt shipped WITHOUT its test stage. This file is the debt record.

### What ran anyway (regression gates, cheap)

- Hyvä unit suite 58/58 green — INCLUDING the maintenance updates the final gating
  required (ProposalViewTest providers: enabled → disable action, accepted → re-enable
  even with a dead link; re-enable copy sourced from `accepted`).
- Backend unit suite 501/501; PHPCS PSR-12 clean.
- Tailwind CSS rebuilt (hyva:config:generate + tailwind build); `bg-sky-100`/`text-sky-800`
  and the banner-button layout classes verified present in the compiled styles.css.

### DEBT — tests and verification to do when picked back up

1. **Live browser verification (the bolt-017 lesson: unit tests alone did not catch
   rendering defects last time)** against a real materialized proposal:
   - list + detail badges: exactly one "In your cart", others "Accepted";
   - detail page of an ENABLED proposal: "Resume normal shopping" card, no enable form;
   - detail page of an ACCEPTED proposal: switch form, NO terms checkbox, "Terms accepted
     on {date}" line; submit works without accept_terms;
   - cart page + standalone checkout page lock banners: the resume button posts, lands on
     the restored cart, success message, minicart badge and lock state refresh
     (sections.xml disable action);
   - error path: disable on an already-disabled proposal (second tab) surfaces the 409
     message on redirect.
2. **Unit tests** for the new surface: `ProposalView::canDisable()` /
   `getFormattedTermsAcceptedAt()`; `StatusPresenter::getFormattedTermsAcceptedAt()`
   (null before acceptance, store-timezone formatting).
3. **Integration controller test** for `Controller/Proposal/Disable` mirroring
   EnableTest: auth redirect for guests, 404 oracle for foreign proposals, success
   redirect to checkout/cart, messageManager on refusal (there is NO coverage of this
   controller at all right now).
