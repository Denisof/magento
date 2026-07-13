<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Quote;

use Magento\Quote\Api\CouponManagementInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Quote\GuardCoupons;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;

/**
 * Delegation only: the coupon seam hands the guard the cart id and its operation, then returns the
 * arguments unchanged. set() and remove() are both offer changes and both reach the guard.
 */
class GuardCouponsTest extends TestCase
{
    private const CART_ID = 55;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    /**
     * @var CouponManagementInterface&MockObject
     */
    private CouponManagementInterface $subject;

    private GuardCoupons $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->subject = $this->createMock(CouponManagementInterface::class);
        $this->plugin = new GuardCoupons($this->guard);
    }

    /**
     * beforeSet asks under coupon_set and passes the cart id and code on unchanged.
     */
    public function testBeforeSetDelegatesAndReturnsTheArgumentsUnchanged(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CART_ID, CartLockOperation::COUPON_SET);

        self::assertSame(
            [self::CART_ID, 'SAVE10'],
            $this->plugin->beforeSet($this->subject, self::CART_ID, 'SAVE10')
        );
    }

    /**
     * beforeRemove asks under coupon_remove and passes the cart id on unchanged — the lock precedes
     * core's own "is there a coupon?" check, so it fires whether or not the cart carries one.
     */
    public function testBeforeRemoveDelegatesAndReturnsTheCartIdUnchanged(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CART_ID, CartLockOperation::COUPON_REMOVE);

        self::assertSame([self::CART_ID], $this->plugin->beforeRemove($this->subject, self::CART_ID));
    }
}
