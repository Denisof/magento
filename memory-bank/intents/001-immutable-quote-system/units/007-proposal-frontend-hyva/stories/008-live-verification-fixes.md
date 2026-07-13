---
id: 008-live-verification-fixes
unit: 007-proposal-frontend-hyva
intent: 001-immutable-quote-system
story_type: frontend-hyva
status: complete
priority: must
created: '2026-07-13T22:55:00Z'
assigned_bolt: 022-proposal-frontend-hyva
implemented: true
depends_on:
  - 007-status-labels-and-switch-ux
---

# Story: 008-live-verification-fixes

> **Replan (recorded retroactively — process correction).** These three defects were found by
> the USER live-testing against bolt 021's skipped-verification debt and fixed ad hoc in
> commits `6e4745a`, `c933f22`, `f4f0828` before this story existed. The record is backfilled
> so the memory bank's accounting (stories own requirements, bolts own execution) matches git —
> the same correction bolt 017 needed. Defect 3 spans units 005/003 display duty but is
> recorded here, where the verification session lives.

## User Story

**As a** customer (and the admin serving them)
**I want** the lock state to clear the moment my order lands, and the negotiated fee to appear
as its own line on the cart, order, invoice and credit memo
**So that** no page ever shows stale lock UI or a grand total its visible rows cannot explain

## Defects found & fixed

1. **Stale lock badge after order placement** (`6e4745a`): sections invalidate only on their
   listed actions, and order placement never passes through this module's controllers — the
   `salesproposal-lock` section survived checkout in localStorage. Fixed by mirroring core
   `Magento_Checkout`'s order-place actions (REST payment-information customer/guest + legacy
   `checkout/onepage/saveOrder`) in sections.xml.
2. **No fee line in cart totals** (`c933f22`): `ProposalFee::fetch()` published the segment,
   but Hyvä renders one child template per segment code and an unknown code renders NOTHING.
   Fixed with `php-cart/totals/proposal-fee.phtml` (per-fee breakdown when >1) registered on
   `checkout.cart.totals`, display position pinned via `sales/totals_sort/salesproposal_fee=25`.
3. **No fee line on order / invoice / credit memo totals** (`f4f0828`): the promised "fee LINE
   rendered from the proposal via the order linkage" (sales.xml) was designed but never built.
   Fixed with the core Weee/FPT pattern: `Block\Sales\Order\FeeTotal` (initTotals child,
   `getByOrderId()` linkage, order-rate conversion) wired via 10 storefront + adminhtml layouts.

4. **Fee segment never reached the storefront + title dropped (addendum 2026-07-14, found
   after bolt 022 closed)**: two stacked backend bugs made the cart row render empty or not at
   all — (a) `ProposalFee::fetch()` read its collect-time details back from the `Total`, but the
   storefront read path (`CartTotalRepository` → `TotalsReader`) rebuilds the Total from ADDRESS
   data where those details never land, so fetch returned null and the segment vanished;
   (b) once fetch was made self-sufficient (recompute from the aggregate via the cached
   `getByQuoteId()`), the title STILL arrived empty — `TotalsConverter` keeps a segment title
   only when it is a Phrase it can render, and ours was a plain string ("no label, only
   amount", the user's exact words). Fixed: self-sufficient fetch with a billing-address guard
   (explicit collected zero → no second fee line) and a Phrase title; unit + integration
   assertions updated to pin BOTH facts.

## Acceptance Criteria (verified live by the user except where noted)

- [x] Placing an order from a locked cart clears the minicart badge / lock state without a
      manual reload (after one initial localStorage clear for pre-fix residue)
- [x] Cart totals show the fee row between subtotal and shipping; ordinary carts show nothing
- [ ] Order, invoice and credit memo totals (storefront + admin) show the fee row and the rows
      sum to the grand total — implemented, awaiting the user's re-test
- [ ] DEBT (with the bolt-020/021 test paydown): unit test for `FeeTotal`; email order/invoice
      totals + guest print pages; partial-invoice proration documented as a non-goal

## Technical Notes

- sections.xml action names mirror `vendor/magento/module-checkout/etc/frontend/sections.xml`
- Cart row: display sort (`sales/totals_sort`) is separate from collection sort (sales.xml 230)
- Document row: full fee on invoice/creditmemo — a once-negotiated fee is not prorated
- Cross-referenced FRs: FR-9, FR-11, FR-16, FR-17
