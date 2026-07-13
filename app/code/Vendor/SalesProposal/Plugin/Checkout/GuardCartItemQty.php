<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\UpdateItemQty;
use Magento\Checkout\Model\Session as CheckoutSession;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * The residual sub-seam: the one storefront qty path that bypasses Checkout\Model\Cart.
 *
 * Cart\UpdateItemQty::execute() mutates the checkout-session quote item DIRECTLY — $item->setQty($qty)
 * on the item fetched from checkoutSession->getQuote() — reaching neither the cart-item repository nor
 * Checkout\Model\Cart, so neither of the other two seams covers it. It never reaches Quote\Item\Updater,
 * so it does not wipe custom_price, but it still changes a negotiated quantity, and FR-16 promises
 * server-side enforcement. It has no service seam, so it is guarded at the controller: a before-plugin
 * on execute() refuses the whole request before the item is touched.
 *
 * The controller's own try/catch wraps only its body; this plugin runs before it, so the
 * ProposalLockedException propagates out and the qty is never changed. The quote id comes from the
 * checkout session — the same quote the controller is about to mutate. Stateless, delegate-only.
 */
class GuardCartItemQty
{
    /**
     * @param CartLockGuardInterface $guard
     * @param CheckoutSession $checkoutSession
     */
    public function __construct(
        private CartLockGuardInterface $guard,
        private CheckoutSession $checkoutSession
    ) {
    }

    /**
     * Refuse a direct session-quote qty change on a locked cart before the controller runs.
     *
     * @param UpdateItemQty $subject
     * @throws \Vendor\SalesProposalApi\Api\Exception\ProposalLockedException
     */
    public function beforeExecute(UpdateItemQty $subject): void
    {
        $this->guard->assertMutable(
            (int)$this->checkoutSession->getQuote()->getId(),
            CartLockOperation::STOREFRONT_UPDATE
        );
    }
}
