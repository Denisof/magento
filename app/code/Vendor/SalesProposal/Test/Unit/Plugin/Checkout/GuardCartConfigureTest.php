<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Checkout;

use Magento\Checkout\Controller\Cart\Configure;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Checkout\GuardCartConfigure;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The view-side residual: Configure::execute() renders the reconfigure-item page for an <a> link the
 * lock banner cannot disable. Refused the same as the submit side — under storefront_update — but as
 * an around-plugin, since refusing the view means returning a redirect instead of core's page result,
 * not merely letting an exception propagate through a page-render controller.
 */
class GuardCartConfigureTest extends TestCase
{
    private const QUOTE_ID = 77;

    private CartLockGuardInterface&MockObject $guard;

    private CheckoutSession&MockObject $checkoutSession;

    private MessageManagerInterface&MockObject $messageManager;

    private ResultFactory&MockObject $resultFactory;

    private Configure&MockObject $subject;

    private GuardCartConfigure $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->messageManager = $this->createMock(MessageManagerInterface::class);
        $this->resultFactory = $this->createMock(ResultFactory::class);
        $this->subject = $this->createMock(Configure::class);

        $this->plugin = new GuardCartConfigure(
            $this->guard,
            $this->checkoutSession,
            $this->messageManager,
            $this->resultFactory
        );
    }

    /**
     * @return void
     */
    public function testAnUnlockedQuoteLetsTheConfigurePageRenderNormally(): void
    {
        $this->primeSessionQuote(self::QUOTE_ID);
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::QUOTE_ID, CartLockOperation::STOREFRONT_UPDATE);

        $coreResult = $this->createMock(ResultInterface::class);
        $this->messageManager->expects(self::never())->method('addErrorMessage');
        $this->resultFactory->expects(self::never())->method('create');

        $result = $this->plugin->aroundExecute($this->subject, fn (): ResultInterface => $coreResult);

        self::assertSame($coreResult, $result);
    }

    /**
     * @return void
     */
    public function testALockedQuoteRedirectsToTheCartWithTheGuardsMessageInsteadOfRendering(): void
    {
        $this->primeSessionQuote(self::QUOTE_ID);
        $this->guard->method('assertMutable')
            ->willThrowException(new ProposalLockedException(__('This offer cannot be changed.')));

        $this->messageManager->expects(self::once())
            ->method('addErrorMessage')
            ->with('This offer cannot be changed.');

        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('checkout/cart')->willReturnSelf();
        $this->resultFactory->expects(self::once())
            ->method('create')
            ->with(ResultFactory::TYPE_REDIRECT)
            ->willReturn($redirect);

        $proceedCalled = false;
        $result = $this->plugin->aroundExecute($this->subject, function () use (&$proceedCalled): ResultInterface {
            $proceedCalled = true;

            return $this->createMock(ResultInterface::class);
        });

        self::assertSame($redirect, $result);
        self::assertFalse($proceedCalled, 'The reconfigure page must never render for a locked quote.');
    }

    /**
     * @param int $quoteId
     * @return void
     */
    private function primeSessionQuote(int $quoteId): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);
        $this->checkoutSession->method('getQuote')->willReturn($quote);
    }
}
