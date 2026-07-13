<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\UpdateItemQty;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Checkout\GuardCartItemQty;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The residual sub-seam. Cart\UpdateItemQty mutates the session quote item directly, so the plugin
 * reads the quote id from the checkout session — the same quote the controller is about to touch — and
 * refuses under storefront_update before execute() runs. The controller's own try/catch wraps only its
 * body, so the lock propagates and the qty is never changed.
 */
class GuardCartItemQtyTest extends TestCase
{
    private const QUOTE_ID = 88;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    /**
     * @var CheckoutSession&MockObject
     */
    private CheckoutSession $checkoutSession;

    /**
     * @var UpdateItemQty&MockObject
     */
    private UpdateItemQty $subject;

    private GuardCartItemQty $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->subject = $this->createMock(UpdateItemQty::class);
        $this->plugin = new GuardCartItemQty($this->guard, $this->checkoutSession);
    }

    /**
     * The plugin delegates with the session quote's id under storefront_update.
     */
    public function testBeforeExecuteDelegatesWithTheSessionQuoteId(): void
    {
        $this->checkoutSession->method('getQuote')->willReturn($this->quote(self::QUOTE_ID));

        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::QUOTE_ID, CartLockOperation::STOREFRONT_UPDATE);

        $this->plugin->beforeExecute($this->subject);
    }

    /**
     * A locked cart's refusal propagates out of the controller seam untouched, so the qty change never
     * happens.
     */
    public function testTheLockPropagates(): void
    {
        $this->checkoutSession->method('getQuote')->willReturn($this->quote(self::QUOTE_ID));
        $this->guard->method('assertMutable')->willThrowException(new ProposalLockedException(__('locked')));

        $this->expectException(ProposalLockedException::class);

        $this->plugin->beforeExecute($this->subject);
    }

    /**
     * @return Quote&MockObject
     */
    private function quote(?int $quoteId): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);

        return $quote;
    }
}
