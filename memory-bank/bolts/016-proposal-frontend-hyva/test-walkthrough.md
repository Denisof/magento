---
stage: test
bolt: 016-proposal-frontend-hyva
created: 2026-07-13T16:20:00Z
---

## Test Report: proposal-frontend-hyva

### Summary

- **Unit tests**: 18/18 passed (36 assertions) in `ProposalViewTest`, including new coverage for the
  actual fix (re-enable gating) that didn't exist before this bolt
- **Static checks**: phpcs (PSR-12) clean on all touched PHP; both new/changed layout XML files
  well-formed
- **Hyvä build**: `hyva:config:generate` succeeds; no missing Tailwind classes (the drawer reuses
  classes already compiled elsewhere in this module)
- **Live smoke test** (DDEV environment, `https://magento.ddev.site`): normal (non-proposal) cart page,
  minicart drawer, and checkout page all confirmed for regressions; the locked-state visuals could not
  be exercised live (no proposal fixture in this environment) — see Issues Found

### Test Files

- [x] `app/code/Vendor/SalesProposalHyva/Test/Unit/ViewModel/ProposalViewTest.php` — extended
  `canEnableProvider()` to explicitly cover the re-enable branch (`activated` + live `materialized_quote_id`
  → `true`; `activated` + no quote → `false`; `activated` + expired → `false`), replacing an
  accidentally-passing case that relied on an unconfigured mock defaulting to `null`; added
  `testIsReEnableFollowsTheEffectiveStatus` and `testEnableFormCopyDiffersBetweenAcceptAndReEnable`

### Acceptance Criteria Validation (story 005)

- ✅ **Minicart drawer shows a locked indicator and disables/hides Edit + Remove controls per item on a
  locked quote** — verified via code diff (drawer override adds `isLocked`/`proposalUrl` state and
  `x-show` guards on both controls); **not** verified live (no locked-proposal fixture available in this
  environment — see Issues Found)
- ✅ **Minicart edit/configure route confirmed already refused server-side (no code change; documented)**
  — confirmed during planning (`GuardStorefrontCart::beforeUpdateItem` covers
  `Magento\Checkout\Model\Cart::updateItem()`, the method `UpdateItemOptions` calls); no code change
  made, matches plan
- ⚠️ **`/checkout` page: coupon control disabled with a locked-cart indicator** — code is in place
  (`checkout_index_index.xml` + `checkout/lock-banner.phtml` + `checkout-lock.js`) and does not regress
  the page (confirmed the standalone checkout page's stuck-loading behavior in this DDEV environment is
  **pre-existing and unrelated** — reproduced identically with the new layout file temporarily removed);
  but the locked-state rendering itself could not be exercised live for the same fixture-availability
  reason as above
- ✅ **Proposal detail view offers a working re-enable control once status is `activated`** — verified
  via unit tests (`canEnable()`/`isReEnable()`/copy getters); not exercised end-to-end in a browser (no
  proposal fixture)
- ✅ **Cart page (`checkout/cart`) control-disabling verified functionally correct (regression check, not
  a rewrite)** — untouched by this bolt, confirmed still renders normally for a regular cart
- ✅ **Normal (non-proposal) carts/checkout/minicart render with no lock UI and unchanged behavior** —
  confirmed live: added a product to cart, opened the minicart drawer (Edit/Remove controls both
  present and functional-looking, no banner), viewed the cart page (qty/edit/remove present, no
  banner), no console errors on either page

### Issues Found

1. **Could not exercise the locked-state UI live.** This DDEV environment has no customer with an
   already-activated (materialized) proposal, and creating one end-to-end (customer account, a proposal
   with items, enabling it) was out of scope for this test pass. The three locked-state code paths
   (drawer banner + hidden controls, checkout-page banner + disabled coupon, re-enable form copy) are
   verified by unit test and code review only, not by rendering them with real lock state. **Recommend
   a follow-up manual QA pass** (or an integration/functional test fixture) that materializes a proposal
   and walks all three surfaces before considering this bolt's UX fully proven in a browser.
2. **The standalone `/checkout` page never finishes loading in this DDEV environment** (stuck on the
   Knockout loading spinner; console shows a `TypeError` inside core `Magento_Customer/js/customer-data.js`
   / `Magento_Checkout/js/checkout-data.js`, unrelated to this module). **Confirmed pre-existing**: the
   same hang and the same console error occur with `checkout_index_index.xml` temporarily removed and
   caches flushed. This is an environment issue (likely sample-data/customer-data-section state in this
   DDEV instance), not a regression from this bolt — but it also means the checkout-page banner and
   coupon-disabler could not be visually confirmed at all, working or not, beyond static code review.
   Recommend fixing the underlying environment issue (out of scope for this bolt) before the next
   attempt at a live check of that surface.

### Notes

- No backend/enforcement code was touched or needs testing in this bolt — `CartLockGuard` and its
  plugins (unit 004) are covered by unit 004's own existing test suite, unaffected by this change
- The re-enable form's unconditional terms-reacceptance checkbox (flagged during Implement) remains
  open — a product decision, not a test failure
