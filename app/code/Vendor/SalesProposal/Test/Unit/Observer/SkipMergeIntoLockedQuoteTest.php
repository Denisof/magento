<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Observer\SkipMergeIntoLockedQuote;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The observer is flow control at the login seam, and these tests pin its whole decision table: no
 * guest quote → nothing asked; no saved quote → nothing asked of the guard; unlocked saved quote →
 * session untouched, core merges as stock; locked saved quote → the merge is skipped by clearing the
 * session's quote id — and never by throwing, because the lock must refuse the merge, not the login.
 * The one thing that DOES propagate is an infrastructure error: a broken lookup is not a "mutable"
 * answer at this seam any more than in the guard.
 */
class SkipMergeIntoLockedQuoteTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const GUEST_QUOTE_ID = 500;
    private const CUSTOMER_QUOTE_ID = 900;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    /**
     * @var CheckoutSession&MockObject
     */
    private CheckoutSession $checkoutSession;

    private SkipMergeIntoLockedQuote $observer;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);

        $this->checkoutSession = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuoteId', 'setQuoteId'])
            ->getMock();

        $customerSession = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomerId'])
            ->getMock();
        $customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);

        $this->observer = new SkipMergeIntoLockedQuote(
            $this->guard,
            $this->cartRepository,
            $customerSession
        );
    }

    /**
     * No guest quote in the session means nothing can merge: no lookup, no guard call, no session write.
     */
    public function testNoGuestQuoteMeansNothingToDo(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(null);
        $this->cartRepository->expects(self::never())->method('getForCustomer');
        $this->guard->expects(self::never())->method('assertMutable');
        $this->checkoutSession->expects(self::never())->method('setQuoteId');

        $this->observer->execute($this->event());
    }

    /**
     * A customer with no saved quote has nothing to protect — core will create a fresh one; the
     * observer steps aside without asking the guard.
     */
    public function testNoSavedQuoteMeansTheGuardIsNeverAsked(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(self::GUEST_QUOTE_ID);
        $this->cartRepository->method('getForCustomer')
            ->with(self::CUSTOMER_ID)
            ->willThrowException(new NoSuchEntityException(__('no cart')));
        $this->guard->expects(self::never())->method('assertMutable');
        $this->checkoutSession->expects(self::never())->method('setQuoteId');

        $this->observer->execute($this->event());
    }

    /**
     * An unlocked saved quote leaves the session untouched, so core's stock merge proceeds for the
     * entire ordinary shop — the observer must be invisible when there is no lock.
     */
    public function testAnUnlockedSavedQuoteLeavesTheSessionUntouched(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(self::GUEST_QUOTE_ID);
        $this->cartRepository->method('getForCustomer')->willReturn($this->savedQuote());
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CUSTOMER_QUOTE_ID, CartLockOperation::CART_MERGE);
        $this->checkoutSession->expects(self::never())->method('setQuoteId');

        $this->observer->execute($this->event());
    }

    /**
     * The locked case: the guard's refusal becomes a cleared session quote id — the merge is skipped,
     * the login proceeds, and no exception escapes toward the customer.
     */
    public function testALockedSavedQuoteDetachesTheGuestQuoteInsteadOfThrowing(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(self::GUEST_QUOTE_ID);
        $this->cartRepository->method('getForCustomer')->willReturn($this->savedQuote());
        $this->guard->method('assertMutable')
            ->willThrowException(new ProposalLockedException(__('locked')));
        $this->checkoutSession->expects(self::once())->method('setQuoteId')->with(null);

        $this->observer->execute($this->event());
    }

    /**
     * An infrastructure failure is not a lock and not a pass — it propagates, exactly as it does in
     * the guard; only the lock's exception FORM is converted into flow control.
     */
    public function testAnInfrastructureErrorPropagates(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(self::GUEST_QUOTE_ID);
        $this->cartRepository->method('getForCustomer')->willReturn($this->savedQuote());
        $this->guard->method('assertMutable')->willThrowException(new \RuntimeException('db down'));
        $this->checkoutSession->expects(self::never())->method('setQuoteId');

        $this->expectException(\RuntimeException::class);

        $this->observer->execute($this->event());
    }

    /**
     * An event that carries no checkout session — a foreign dispatch — is ignored, never fatal.
     */
    public function testAMissingCheckoutSessionIsIgnored(): void
    {
        $this->cartRepository->expects(self::never())->method('getForCustomer');
        $this->guard->expects(self::never())->method('assertMutable');

        $this->observer->execute(new Observer(['event' => new \Magento\Framework\Event()]));
    }

    /**
     * The observer event as loadCustomerQuote() dispatches it, carrying the checkout session.
     */
    private function event(): Observer
    {
        return new Observer(['checkout_session' => $this->checkoutSession]);
    }

    /**
     * The customer's saved quote as the repository returns it.
     *
     * @return CartInterface&MockObject
     */
    private function savedQuote(): CartInterface
    {
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getId')->willReturn(self::CUSTOMER_QUOTE_ID);

        return $quote;
    }
}
