<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\Configure;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * Refuses to render the reconfigure-item page for a locked quote, redirecting to the cart instead.
 *
 * The "Edit" link on a locked cart cannot be fully disabled client-side: it renders as an anchor
 * (Hyvä's php-cart/item/renderer/actions/edit.phtml), and the fieldset-disable trick the lock banner
 * uses only reaches native form controls — an <a> ignores a disabled fieldset. Hiding the link is UX
 * courtesy (bolt 016); this seam is the actual enforcement, so a bookmarked or hand-typed configure
 * URL is refused the same as a submitted change would be. The submit side of this same route
 * (UpdateItemOptions -> Cart::updateItem) was already covered by GuardStorefrontCart; this plugin
 * closes the view side so the customer is never shown a reconfigure form for an offer they cannot
 * change.
 */
class GuardCartConfigure
{
    /**
     * @param CartLockGuardInterface $guard
     * @param CheckoutSession $checkoutSession
     * @param MessageManagerInterface $messageManager
     * @param ResultFactory $resultFactory
     */
    public function __construct(
        private readonly CartLockGuardInterface $guard,
        private readonly CheckoutSession $checkoutSession,
        private readonly MessageManagerInterface $messageManager,
        private readonly ResultFactory $resultFactory
    ) {
    }

    /**
     * Redirect to the cart with the guard's message instead of rendering the configure page.
     *
     * @param Configure $subject
     * @param callable $proceed
     * @return ResultInterface
     */
    public function aroundExecute(Configure $subject, callable $proceed): ResultInterface
    {
        try {
            $this->guard->assertMutable(
                (int) $this->checkoutSession->getQuote()->getId(),
                CartLockOperation::STOREFRONT_UPDATE
            );
        } catch (ProposalLockedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());

            /** @var \Magento\Framework\Controller\Result\Redirect $redirect */
            $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

            return $redirect->setPath('checkout/cart');
        }

        return $proceed();
    }
}
