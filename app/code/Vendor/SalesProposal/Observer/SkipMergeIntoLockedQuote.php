<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The login seam: a guest cart never merges into a locked quote, and the login never fails (row 9).
 *
 * Core's loadCustomerQuote() merges the session's guest quote INTO the customer's saved quote at
 * login. On a locked cart that would rewrite the negotiated composition — but throwing inside that
 * flow would abort the LOGIN, which the lock has no business doing. So this observer runs on
 * load_customer_quote_before, asks the guard the same question every plugin asks, and converts a
 * refusal into flow control: clearing the session's quote id makes core skip the merge and adopt the
 * customer's locked quote untouched. The block is not swallowed — the merge does not happen, and the
 * guard has already announced and audited the refusal before this observer catches the exception's
 * FORM; only that form, which at this seam would refuse the wrong thing, is suppressed.
 *
 * The guest quote is detached, never merged and never destroyed by us: core deletes it only on the
 * path where the session had already loaded it, and otherwise it is left to core's ordinary
 * abandoned-quote lifecycle. Programmatic merges are backstopped by Plugin\Quote\GuardCartMerge,
 * where the loud exception is the right behavior.
 *
 * The lock decision stays in the guard; this class contains routing only. An infrastructure error
 * from the lookup propagates — a broken database is not a "mutable" answer here any more than it is
 * in the guard.
 */
class SkipMergeIntoLockedQuote implements ObserverInterface
{
    /**
     * @param CartLockGuardInterface $guard
     * @param CartRepositoryInterface $cartRepository
     * @param CustomerSession $customerSession
     */
    public function __construct(
        private CartLockGuardInterface $guard,
        private CartRepositoryInterface $cartRepository,
        private CustomerSession $customerSession
    ) {
    }

    /**
     * Skip the login-time merge when the customer's saved quote is locked.
     *
     * @param Observer $observer Carries checkout_session from loadCustomerQuote().
     */
    public function execute(Observer $observer): void
    {
        $checkoutSession = $observer->getData('checkout_session');
        if (!$checkoutSession instanceof CheckoutSession || !$checkoutSession->getQuoteId()) {
            return;
        }

        try {
            $customerQuote = $this->cartRepository->getForCustomer((int)$this->customerSession->getCustomerId());
        } catch (NoSuchEntityException) {
            return;
        }

        try {
            $this->guard->assertMutable((int)$customerQuote->getId(), CartLockOperation::CART_MERGE);
        } catch (ProposalLockedException) {
            $checkoutSession->setQuoteId(null);
        }
    }
}
