<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;

/**
 * The one home of "which cart is active": the deactivate-kept move and the re-activation switch.
 *
 * The properties story 004 rests on are all here: a switch keeps the previous cart (deactivated, never
 * deleted), an already-active quote is a pure no-op (no churn, no save), and a customer with no active
 * cart is an edge, not an error.
 */
class CartSwitcherTest extends TestCase
{
    private const CUSTOMER_ID = 5;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    private CartSwitcher $switcher;

    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->switcher = new CartSwitcher($this->cartRepository);
    }

    /**
     * The switch: the current active cart is deactivated FIRST (kept, saved — never deleted), and only
     * then is the materialized quote set active and saved. Exactly one active cart at every step.
     */
    public function testSwitchDeactivatesTheCurrentCartThenActivatesTheGivenOne(): void
    {
        $current = $this->createMock(CartInterface::class);
        $this->cartRepository->method('getActiveForCustomer')
            ->with(self::CUSTOMER_ID)
            ->willReturn($current);

        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(false);

        $calls = [];
        $current->method('setIsActive')->willReturnCallback(
            function (bool $active) use (&$calls, $current): CartInterface {
                $calls[] = 'deactivate:' . var_export($active, true);
                return $current;
            }
        );
        $quote->method('setIsActive')->willReturnCallback(
            function (bool $active) use (&$calls, $quote): CartInterface {
                $calls[] = 'activate:' . var_export($active, true);
                return $quote;
            }
        );
        $saved = [];
        $this->cartRepository->method('save')->willReturnCallback(
            function (CartInterface $cart) use (&$saved): CartInterface {
                $saved[] = $cart;
                return $cart;
            }
        );
        $this->cartRepository->expects(self::never())->method('delete');

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);

        self::assertSame(['deactivate:false', 'activate:true'], $calls);
        self::assertSame([$current, $quote], $saved, 'Both carts are saved; neither is deleted.');
    }

    /**
     * An already-active quote IS the active cart: pure no-op — nothing loaded, nothing saved, no
     * deactivation churn (story 004 edge "re-enable when already active").
     */
    public function testSwitchIsANoOpWhenTheQuoteIsAlreadyActive(): void
    {
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(true);

        $this->cartRepository->expects(self::never())->method('getActiveForCustomer');
        $this->cartRepository->expects(self::never())->method('save');
        $quote->expects(self::never())->method('setIsActive');

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);
    }

    /**
     * No current active cart is an edge, not an error: the switch still activates the given quote.
     */
    public function testSwitchWithNoCurrentActiveCartStillActivates(): void
    {
        $this->cartRepository->method('getActiveForCustomer')
            ->willThrowException(new NoSuchEntityException(__('no active cart')));

        $quote = $this->createMock(CartInterface::class);
        $quote->method('getIsActive')->willReturn(false);
        $quote->expects(self::once())->method('setIsActive')->with(true)->willReturn($quote);
        $this->cartRepository->expects(self::once())->method('save')->with($quote)->willReturn($quote);

        $this->switcher->switchTo($quote, self::CUSTOMER_ID);
    }

    /**
     * deactivateCurrent on its own (the first-activation caller): the active cart is kept and saved
     * inactive; a missing one means there is simply nothing to do.
     */
    public function testDeactivateCurrentKeepsTheCartAndToleratesItsAbsence(): void
    {
        $current = $this->createMock(CartInterface::class);
        $this->cartRepository->method('getActiveForCustomer')->willReturn($current);
        $current->expects(self::once())->method('setIsActive')->with(false)->willReturn($current);
        $this->cartRepository->expects(self::once())->method('save')->with($current)->willReturn($current);
        $this->cartRepository->expects(self::never())->method('delete');

        $this->switcher->deactivateCurrent(self::CUSTOMER_ID);

        // And the absence case, on a fresh pair.
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('getActiveForCustomer')
            ->willThrowException(new NoSuchEntityException(__('no active cart')));
        $repository->expects(self::never())->method('save');

        (new CartSwitcher($repository))->deactivateCurrent(self::CUSTOMER_ID);
    }
}
