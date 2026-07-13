<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Materializer\CartSwitcher;
use Vendor\SalesProposal\Model\Materializer\QuoteBuilder;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The builder is the one place in production that sets a custom price, and the one place that must keep
 * the customer's current cart rather than overwrite it. Both are asserted here: the old active cart is
 * deactivated (not deleted) before a fresh one is created, and each line lands with its converted
 * negotiated price under super mode.
 */
class QuoteBuilderTest extends TestCase
{
    private const CUSTOMER_ID = 5;
    private const STORE_ID = 1;
    private const NEW_CART_ID = 900;

    /**
     * @var CartManagementInterface&MockObject
     */
    private CartManagementInterface $cartManagement;

    /**
     * @var CartRepositoryInterface&MockObject
     */
    private CartRepositoryInterface $cartRepository;

    /**
     * @var ProductRepositoryInterface&MockObject
     */
    private ProductRepositoryInterface $productRepository;

    /**
     * @var PriceCurrencyInterface&MockObject
     */
    private PriceCurrencyInterface $priceCurrency;

    /**
     * @var CartSwitcher&MockObject
     */
    private CartSwitcher $cartSwitcher;

    /**
     * @var Quote&MockObject
     */
    private Quote $quote;

    private QuoteBuilder $builder;

    protected function setUp(): void
    {
        $this->cartManagement = $this->createMock(CartManagementInterface::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $this->cartSwitcher = $this->createMock(CartSwitcher::class);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $storeManager->method('getStore')->willReturn($store);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getId')->willReturn(self::NEW_CART_ID);
        $this->quote->method('isVirtual')->willReturn(false);

        $this->cartManagement->method('createEmptyCartForCustomer')->willReturn(self::NEW_CART_ID);
        $this->cartRepository->method('get')->with(self::NEW_CART_ID)->willReturn($this->quote);

        // Base == display: one code path, rate 1.0, prices land unchanged (story 001 edge).
        $this->priceCurrency->method('convert')->willReturnArgument(0);

        $this->builder = new QuoteBuilder(
            $this->cartManagement,
            $this->cartRepository,
            $this->productRepository,
            $this->priceCurrency,
            $storeManager,
            $this->cartSwitcher
        );
    }

    /**
     * The deactivate-kept move happens BEFORE the fresh cart is created, through the one class that
     * owns it (story 001 AC1; the keep-not-delete behaviour itself is CartSwitcherTest's to prove).
     * The order is load-bearing: createEmptyCartForCustomer reuses an active cart, so deactivating
     * after creating would hand the negotiated lines to the customer's existing shopping cart.
     */
    public function testTheCurrentCartIsDeactivatedBeforeTheFreshOneIsCreated(): void
    {
        $calls = [];
        $this->cartSwitcher->expects(self::once())->method('deactivateCurrent')
            ->with(self::CUSTOMER_ID)
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'deactivate';
            });
        $this->cartManagement->method('createEmptyCartForCustomer')
            ->willReturnCallback(function () use (&$calls): int {
                $calls[] = 'create';
                return self::NEW_CART_ID;
            });
        $this->cartRepository->method('save')->willReturnArgument(0);
        $this->stubOneSalableLine();

        $quote = $this->builder->buildFor($this->proposal([$this->item('sku-a', 1.0, 10.0)]));

        self::assertSame($this->quote, $quote);
        self::assertSame(['deactivate', 'create'], $calls, 'Deactivation must precede cart creation.');
    }

    /**
     * Each line lands with its negotiated price set as BOTH custom_price and original_custom_price, under
     * super mode so core does not re-price it from the catalog (story 001 AC2).
     */
    public function testEachLineGetsItsNegotiatedPriceUnderSuperMode(): void
    {
        $this->cartRepository->method('save')->willReturnArgument(0);

        $product = $this->product();
        $product->expects(self::once())->method('setIsSuperMode')->with(true);
        $this->productRepository->method('get')->willReturn($product);

        $item = $this->quoteItem($product);
        $item->expects(self::once())->method('setCustomPrice')->with(42.5);
        $item->expects(self::once())->method('setOriginalCustomPrice')->with(42.5);
        $this->quote->method('addProduct')->willReturn($item);

        $this->builder->buildFor($this->proposal([$this->item('sku-a', 2.0, 42.5)]));
    }

    /**
     * Items are added in the order the aggregate returns them — the repository's deterministic sort
     * order (story 001 AC5). Insertion order into the quote follows.
     */
    public function testItemsAreAddedInTheAggregatesSortOrder(): void
    {
        $this->cartRepository->method('save')->willReturnArgument(0);

        $seen = [];
        $this->productRepository->method('get')->willReturnCallback(
            function (string $sku) use (&$seen): Product {
                $seen[] = $sku;
                return $this->product();
            }
        );
        $this->quote->method('addProduct')->willReturnCallback(
            fn(Product $product): Item => $this->quoteItem($product)
        );

        $this->builder->buildFor($this->proposal([
            $this->item('first', 1.0, 1.0),
            $this->item('second', 1.0, 1.0),
            $this->item('third', 1.0, 1.0),
        ]));

        self::assertSame(['first', 'second', 'third'], $seen);
    }

    /**
     * A line that core refuses (addProduct returns a string error, not an Item) fails the build with a
     * typed domain exception naming the SKU and the reason.
     */
    public function testALineCoreRefusesFailsTheBuild(): void
    {
        $this->cartRepository->method('save')->willReturnArgument(0);
        $this->productRepository->method('get')->willReturn($this->product());
        $this->quote->method('addProduct')->willReturn('This product is out of stock.');

        try {
            $this->builder->buildFor($this->proposal([$this->item('sku-a', 1.0, 10.0)]));
            self::fail('A line core refuses must fail the build.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::SKU_NOT_SALABLE, $e->getErrorCode());
            self::assertStringContainsString('sku-a', $e->getMessage());
        }
    }

    /**
     * A fully-virtual quote is out of scope and refused clearly (design gate): there is no shipping
     * assignment for base_subtotal and the fee segment to land on.
     */
    public function testAFullyVirtualQuoteIsRefused(): void
    {
        $virtualQuote = $this->createMock(Quote::class);
        $virtualQuote->method('getId')->willReturn(self::NEW_CART_ID);
        $virtualQuote->method('isVirtual')->willReturn(true);
        $virtualQuote->method('addProduct')->willReturnCallback(
            fn(): Item => $this->quoteItem($this->product())
        );
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->cartRepository->method('get')->willReturn($virtualQuote);
        $this->cartRepository->method('save')->willReturnArgument(0);
        $this->productRepository->method('get')->willReturn($this->product());

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $storeManager->method('getStore')->willReturn($store);

        $builder = new QuoteBuilder(
            $this->cartManagement,
            $this->cartRepository,
            $this->productRepository,
            $this->priceCurrency,
            $storeManager,
            $this->cartSwitcher
        );

        try {
            $builder->buildFor($this->proposal([$this->item('virtual-sku', 1.0, 10.0)]));
            self::fail('A fully-virtual quote must be refused.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::QUOTE_FULLY_VIRTUAL, $e->getErrorCode());
        }
    }

    /**
     * Wire up a single salable line whose product and quote item are inert stubs.
     */
    private function stubOneSalableLine(): void
    {
        $product = $this->product();
        $this->productRepository->method('get')->willReturn($product);
        $this->quote->method('addProduct')->willReturn($this->quoteItem($product));
    }

    /**
     * A Product mock that answers the magic setIsSuperMode() the builder calls on the added line.
     */
    private function product(): Product
    {
        return $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['setIsSuperMode'])
            ->getMock();
    }

    /**
     * A quote Item mock: real setCustomPrice()/getProduct(), plus the magic setOriginalCustomPrice().
     */
    private function quoteItem(Product $product): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setCustomPrice', 'getProduct'])
            ->addMethods(['setOriginalCustomPrice'])
            ->getMock();
        $item->method('getProduct')->willReturn($product);

        return $item;
    }

    /**
     * @param ProposalItemInterface[] $items
     */
    private function proposal(array $items): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(42);
        $proposal->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $proposal->method('getStoreId')->willReturn(self::STORE_ID);
        $proposal->method('getItems')->willReturn($items);

        return $proposal;
    }

    private function item(string $sku, float $qty, float $price): ProposalItemInterface
    {
        $item = $this->createMock(ProposalItemInterface::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getQty')->willReturn($qty);
        $item->method('getNegotiatedPrice')->willReturn($price);

        return $item;
    }
}
