<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Quote;

use Magento\Quote\Api\CartItemRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Quote\GuardCartItems;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The plugin is delegation and nothing else: it hands the guard the quote id and the operation, and
 * returns the arguments unchanged so core proceeds. The lock decision is proven against the guard, not
 * here — here we only prove the seam reaches it with the right facts.
 */
class GuardCartItemsTest extends TestCase
{
    private const CART_ID = 55;
    private const ITEM_ID = 9;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    /**
     * @var CartItemRepositoryInterface&MockObject
     */
    private CartItemRepositoryInterface $subject;

    private GuardCartItems $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->subject = $this->createMock(CartItemRepositoryInterface::class);
        $this->plugin = new GuardCartItems($this->guard);
    }

    /**
     * beforeSave asks the guard about the item's quote under cart_item_save, then passes the item on.
     */
    public function testBeforeSaveDelegatesAndReturnsTheItemUnchanged(): void
    {
        $cartItem = $this->createMock(CartItemInterface::class);
        $cartItem->method('getQuoteId')->willReturn(self::CART_ID);

        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CART_ID, CartLockOperation::CART_ITEM_SAVE);

        self::assertSame([$cartItem], $this->plugin->beforeSave($this->subject, $cartItem));
    }

    /**
     * A locked cart's refusal propagates straight out of the seam — the plugin adds no handling.
     */
    public function testBeforeSavePropagatesTheLock(): void
    {
        $cartItem = $this->createMock(CartItemInterface::class);
        $cartItem->method('getQuoteId')->willReturn(self::CART_ID);
        $this->guard->method('assertMutable')->willThrowException(new ProposalLockedException(__('locked')));

        $this->expectException(ProposalLockedException::class);

        $this->plugin->beforeSave($this->subject, $cartItem);
    }

    /**
     * beforeDeleteById asks under cart_item_delete and passes both ids on unchanged.
     */
    public function testBeforeDeleteByIdDelegatesAndReturnsTheArgumentsUnchanged(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CART_ID, CartLockOperation::CART_ITEM_DELETE);

        self::assertSame(
            [self::CART_ID, self::ITEM_ID],
            $this->plugin->beforeDeleteById($this->subject, self::CART_ID, self::ITEM_ID)
        );
    }
}
