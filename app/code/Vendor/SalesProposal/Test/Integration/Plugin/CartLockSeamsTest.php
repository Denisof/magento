<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Plugin;

use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Checkout\Controller\Cart\UpdateItemQty;
use Magento\Quote\Api\CartItemRepositoryInterface;
use Magento\Quote\Api\CouponManagementInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Api\Data\CartItemInterfaceFactory;
use Magento\Quote\Model\Quote;
use Vendor\SalesProposal\Model\CartLockGuard;
use Vendor\SalesProposal\Plugin\Checkout\GuardCartItemQty;
use Vendor\SalesProposal\Test\Integration\Support\QuoteTotalsIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The seams end-to-end, through the real service contracts and the real storefront cart model.
 *
 * These prove what the guard unit and integration tests cannot: that the mutation planes actually reach
 * the guard once the di.xml plugin wiring is merged. The load-bearing one is the custom_price wipe —
 * a qty update that carries no price reaches core's Quote\Item\Updater, which drops the negotiated price
 * back to catalog (Updater::update, `elseif ($item->hasData('custom_price')) { unset… }`); the item
 * seam must refuse it BEFORE core runs, so the negotiated price survives.
 *
 * REQUIRES the wiring in memory-bank/bolts/010-cart-lock-guard/wiring-di.xml to be merged into di.xml;
 * without it the plugins are not attached and these tests will (correctly) fail. Per the bolt protocol
 * the coordinator runs this suite after merging the wiring.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CartLockSeamsTest extends QuoteTotalsIntegrationTestCase
{
    private ?CartItemRepositoryInterface $cartItemRepository = null;

    private ?CartItemInterfaceFactory $cartItemFactory = null;

    private ?CouponManagementInterface $couponManagement = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cartItemRepository = $this->objectManager->get(CartItemRepositoryInterface::class);
        $this->cartItemFactory = $this->objectManager->get(CartItemInterfaceFactory::class);
        $this->couponManagement = $this->objectManager->get(CouponManagementInterface::class);
    }

    /**
     * The API item seam: adding an item is refused on a locked cart and permitted on an ordinary one.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testApiItemAddIsBlockedOnALockedCartAndPermittedOnAnOrdinaryOne(): void
    {
        $ordinary = $this->createCart([['qty' => 1.0, 'price' => 100.0]]);
        $added = $this->cartItemRepository->save($this->newItem((int)$ordinary->getId(), 1.0));
        self::assertInstanceOf(CartItemInterface::class, $added, 'An ordinary cart accepts an item.');

        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);

        $this->expectException(ProposalLockedException::class);
        $this->cartItemRepository->save($this->newItem((int)$locked->getId(), 1.0));
    }

    /**
     * The point of the whole unit: a qty update on a locked item — no custom_price in the payload — is
     * refused BEFORE Quote\Item\Updater can wipe the negotiated price, so the price survives intact.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testTheItemSeamPreventsTheCustomPriceWipe(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $itemId = (int)$locked->getAllItems()[0]->getId();

        // A bare qty update: item id + a new qty, no custom_price — exactly the payload that wipes.
        $update = $this->cartItemFactory->create();
        $update->setQuoteId((int)$locked->getId());
        $update->setItemId($itemId);
        $update->setQty(5.0);

        try {
            $this->cartItemRepository->save($update);
            self::fail('The qty update on a locked item must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $reloaded = $this->cartRepository->get((int)$locked->getId());
        $item = $reloaded->getItemById($itemId);
        self::assertNotNull($item, 'The item must still be on the cart — nothing was removed.');
        self::assertEqualsWithDelta(
            80.0,
            (float)$item->getCustomPrice(),
            0.001,
            'The negotiated custom_price was wiped — the seam did not refuse the update in time.'
        );
        self::assertEqualsWithDelta(2.0, (float)$item->getQty(), 0.001, 'The negotiated qty is unchanged.');
    }

    /**
     * The API item seam: deleting an item is refused on a locked cart.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testApiItemDeleteIsBlockedOnALockedCart(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $itemId = (int)$locked->getAllItems()[0]->getId();

        try {
            $this->cartItemRepository->deleteById((int)$locked->getId(), $itemId);
            self::fail('Deleting an item from a locked cart must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }

        $reloaded = $this->cartRepository->get((int)$locked->getId());
        self::assertNotNull($reloaded->getItemById($itemId), 'The item must remain on the locked cart.');
    }

    /**
     * The API coupon seam: set and remove are both refused on a locked cart; an ordinary cart is left to
     * core (which may reject an unknown coupon on its own terms — but never with a lock exception).
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testCouponSetAndRemoveAreBlockedOnALockedCart(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $cartId = (int)$locked->getId();

        $set = null;
        try {
            $this->couponManagement->set($cartId, 'ANYCODE');
        } catch (\Throwable $e) {
            $set = $e;
        }
        self::assertInstanceOf(ProposalLockedException::class, $set, 'Applying a coupon must be refused.');

        $remove = null;
        try {
            $this->couponManagement->remove($cartId);
        } catch (\Throwable $e) {
            $remove = $e;
        }
        self::assertInstanceOf(
            ProposalLockedException::class,
            $remove,
            'Removing a coupon must be refused even when the locked cart carries none — the lock '
            . 'precedes core\'s own coupon-state check.'
        );

        $ordinary = $this->createCart([['qty' => 1.0, 'price' => 100.0]]);
        $ordinaryError = null;
        try {
            $this->couponManagement->set((int)$ordinary->getId(), 'ANYCODE');
        } catch (\Throwable $e) {
            $ordinaryError = $e;
        }
        self::assertNotInstanceOf(
            ProposalLockedException::class,
            $ordinaryError,
            'An ordinary cart is never blocked by the guard — core decides the coupon on its own terms.'
        );
    }

    /**
     * The storefront seam: add, update and remove through Checkout\Model\Cart are all refused on a
     * locked cart. This is the door FR-7's seam list omitted, and the storefront half of the wipe.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testStorefrontCartMutationsAreBlockedOnALockedCart(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);
        $itemId = (int)$locked->getAllItems()[0]->getId();

        $this->assertStorefrontRefuses(fn (Cart $cart) => $cart->removeItem($itemId), $locked);
        $this->assertStorefrontRefuses(fn (Cart $cart) => $cart->updateItem($itemId, ['qty' => 5]), $locked);
        $this->assertStorefrontRefuses(
            fn (Cart $cart) => $cart->addProduct($this->productRepository->get(self::SKU), 1),
            $locked
        );
    }

    /**
     * The residual sub-seam: Cart\UpdateItemQty mutates the session quote directly, so its plugin reads
     * the quote from the checkout session and delegates to a real, blocking guard. Proven here without a
     * full HTTP dispatch: the real guard, the real repository, the real session quote.
     *
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     */
    public function testTheResidualQtyControllerSeamDelegatesToABlockingGuard(): void
    {
        $locked = $this->createCart([['qty' => 2.0, 'price' => 80.0]]);
        $this->linkProposal($locked, [['qty' => 2.0, 'price' => 80.0]]);

        $checkoutSession = $this->objectManager->get(CheckoutSession::class);
        $checkoutSession->replaceQuote($locked);

        $plugin = new GuardCartItemQty(
            $this->objectManager->create(CartLockGuard::class),
            $checkoutSession
        );

        $this->expectException(ProposalLockedException::class);
        $plugin->beforeExecute($this->createMock(UpdateItemQty::class));
    }

    /**
     * Run a storefront cart operation against the locked quote and assert it is refused.
     */
    private function assertStorefrontRefuses(callable $operation, Quote $locked): void
    {
        /** @var Cart $cart */
        $cart = $this->objectManager->create(Cart::class);
        $cart->setQuote($locked);

        try {
            $operation($cart);
            self::fail('A storefront cart mutation on a locked cart must be refused.');
        } catch (ProposalLockedException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * A new API cart-item for the given quote, carrying the fixture SKU and a qty, no negotiated price.
     */
    private function newItem(int $quoteId, float $qty): CartItemInterface
    {
        /** @var CartItemInterface $item */
        $item = $this->cartItemFactory->create();
        $item->setQuoteId($quoteId);
        $item->setSku(self::SKU);
        $item->setQty($qty);

        return $item;
    }
}
