
- **2026-07-14T14:40:00Z**: 024-cart-lock-guard started (story 007-payment-retry-window,
  defect B-1: the payment-retry window). Plan folded into the story's own technical notes;
  integration test is mandated fail-first.
- **2026-07-14T15:50:00Z**: 024-cart-lock-guard COMPLETE (defect B-1). LOCKED_STATUSES gains
  `ordered` (inert for consumed quotes by construction — ADR-015 amended a second time);
  OrderRelinker moves order_id to the retried order with ONE salesproposal_ordered carrying
  previous_order_id (the audit line names both); same-order replays are silent no-ops (the
  crying-wolf error log removed); SalesProposalUi CartLockStatus now reads the guard's own list.
  Fail-first PROVEN via stash A/B: the E2E PaymentRetryWindowTest (place → restoreQuote →
  blocked mutation → retry → re-link → replay no-op) fails on pre-bolt code at the open retry
  window. Gates: 507+58 unit, 158/158 integration, PHPCS clean. Three legacy assertions encoding
  "ordered does not lock" inverted with explanatory comments.
