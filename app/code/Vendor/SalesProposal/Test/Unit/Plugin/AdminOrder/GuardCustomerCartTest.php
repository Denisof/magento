<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\AdminOrder;

use Magento\Quote\Model\Quote;
use Magento\Sales\Model\AdminOrder\Create;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\AdminOrder\GuardCustomerCart;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The admin plugin routes on core's own trigger conditions — is the customer cart addressed at all? —
 * and delegates the lock decision. The tests pin both halves: the cart-addressing verbs reach the
 * guard with the customer cart's id and the right operation, and everything else (moves to the order,
 * removals from the wishlist, sidebar data without the empty flag) never touches the guard, because
 * an over-block here would break admin ordering wholesale.
 */
class GuardCustomerCartTest extends TestCase
{
    private const CUSTOMER_CART_ID = 314;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    /**
     * @var Create&MockObject
     */
    private Create $subject;

    private GuardCustomerCart $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);

        $cart = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $cart->method('getId')->willReturn(self::CUSTOMER_CART_ID);

        $this->subject = $this->getMockBuilder(Create::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomerCart'])
            ->getMock();
        $this->subject->method('getCustomerCart')->willReturn($cart);

        $this->plugin = new GuardCustomerCart($this->guard);
    }

    /**
     * Moving an item INTO the customer cart asks the guard under admin_cart_add — including the
     * suffixed destination form core parses with explode('_').
     *
     * @dataProvider cartDestinationProvider
     */
    public function testMovingIntoTheCustomerCartDelegates(string $moveTo): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CUSTOMER_CART_ID, CartLockOperation::ADMIN_CART_ADD);

        $this->plugin->beforeMoveQuoteItem($this->subject, 5, $moveTo, 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cartDestinationProvider(): array
    {
        return [
            'plain cart' => ['cart'],
            'suffixed cart' => ['cart_1'],
        ];
    }

    /**
     * Every destination that is NOT the customer cart — the order, a wishlist, plain removal — passes
     * without a guard call: those mutate the fresh working quote or another list, never the offer.
     *
     * @dataProvider nonCartDestinationProvider
     */
    public function testMovingAnywhereElseNeverTouchesTheGuard(?string $moveTo): void
    {
        $this->guard->expects(self::never())->method('assertMutable');

        $this->plugin->beforeMoveQuoteItem($this->subject, 5, $moveTo, 1);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function nonCartDestinationProvider(): array
    {
        return [
            'to the order' => ['order'],
            'to a wishlist' => ['wishlist_2'],
            'plain removal' => ['remove'],
            'no destination' => [null],
        ];
    }

    /**
     * Removing FROM the customer cart asks the guard under admin_cart_remove; the same verb against
     * the working quote or the wishlist does not.
     */
    public function testRemovingFromTheCustomerCartDelegatesAndOtherSourcesDoNot(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CUSTOMER_CART_ID, CartLockOperation::ADMIN_CART_REMOVE);

        $this->plugin->beforeRemoveItem($this->subject, 5, 'cart');
        $this->plugin->beforeRemoveItem($this->subject, 5, 'quote');
        $this->plugin->beforeRemoveItem($this->subject, 5, 'wishlist');
    }

    /**
     * The Clear Shopping Cart flag asks the guard under admin_cart_empty; sidebar data without it —
     * adds to the order, wishlist pulls — never does.
     */
    public function testOnlyTheEmptyCartFlagDelegates(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::CUSTOMER_CART_ID, CartLockOperation::ADMIN_CART_EMPTY);

        $this->plugin->beforeApplySidebarData($this->subject, ['empty_customer_cart' => 1]);
        $this->plugin->beforeApplySidebarData($this->subject, ['empty_customer_cart' => 0]);
        $this->plugin->beforeApplySidebarData($this->subject, ['add' => [7 => 1]]);
        $this->plugin->beforeApplySidebarData($this->subject, []);
    }

    /**
     * A locked cart's refusal propagates straight out of the seam — the plugin adds no handling.
     */
    public function testTheLockPropagates(): void
    {
        $this->guard->method('assertMutable')->willThrowException(new ProposalLockedException(__('locked')));

        $this->expectException(ProposalLockedException::class);

        $this->plugin->beforeRemoveItem($this->subject, 5, 'cart');
    }
}
