<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Checkout;

use Magento\Checkout\Model\Cart;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Checkout\GuardStorefrontCart;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The storefront choke point delegates each cart-item method to the guard with the cart's quote id and
 * the operation that method means. add/update/remove map to storefront_add/_update/_remove; every one
 * reads the quote id off the cart and refers the decision out. The custom_price-wipe door on
 * updateItem(s) is closed here by the same delegation.
 */
class GuardStorefrontCartTest extends TestCase
{
    private const QUOTE_ID = 88;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    private GuardStorefrontCart $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->plugin = new GuardStorefrontCart($this->guard);
    }

    /**
     * Each guarded method delegates with the quote id and its own operation, and nothing else.
     *
     * @dataProvider methodProvider
     */
    public function testEachMethodDelegatesWithItsOperation(string $method, string $operation): void
    {
        $cart = $this->cart(self::QUOTE_ID);
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::QUOTE_ID, $operation);

        $this->plugin->{$method}($cart);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function methodProvider(): array
    {
        return [
            'addProduct' => ['beforeAddProduct', CartLockOperation::STOREFRONT_ADD],
            'addProductsByIds' => ['beforeAddProductsByIds', CartLockOperation::STOREFRONT_ADD],
            'updateItems' => ['beforeUpdateItems', CartLockOperation::STOREFRONT_UPDATE],
            'updateItem' => ['beforeUpdateItem', CartLockOperation::STOREFRONT_UPDATE],
            'removeItem' => ['beforeRemoveItem', CartLockOperation::STOREFRONT_REMOVE],
        ];
    }

    /**
     * An unsaved cart has no quote id; the guard is still consulted, with 0, and short-circuits there.
     */
    public function testAnUnsavedCartDelegatesWithZero(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(0, CartLockOperation::STOREFRONT_ADD);

        $this->plugin->beforeAddProduct($this->cart(null));
    }

    /**
     * A locked cart's refusal propagates out of the storefront seam untouched.
     */
    public function testTheLockPropagates(): void
    {
        $this->guard->method('assertMutable')->willThrowException(new ProposalLockedException(__('locked')));

        $this->expectException(ProposalLockedException::class);

        $this->plugin->beforeUpdateItem($this->cart(self::QUOTE_ID));
    }

    /**
     * @return Cart&MockObject
     */
    private function cart(?int $quoteId): Cart
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);

        $cart = $this->createMock(Cart::class);
        $cart->method('getQuote')->willReturn($quote);

        return $cart;
    }
}
