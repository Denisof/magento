<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Validator;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductSearchResultsInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\ProposalItemRequest;
use Vendor\SalesProposal\Model\Validator\ItemRequestValidator;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * Two things are proven here: every rule refuses what it exists to refuse, at exactly the right
 * boundary — and the whole batch costs ONE product query, because the alternative (a get() per item)
 * is the N+1 that would make bulk item entry quietly quadratic.
 */
class ItemRequestValidatorTest extends TestCase
{
    /**
     * @var ProductRepositoryInterface&MockObject
     */
    private ProductRepositoryInterface $productRepository;

    /**
     * @var SearchCriteriaBuilder&MockObject
     */
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    /**
     * The SKU lists the validator asked the catalog for, one entry per query it issued.
     *
     * @var array<int, string[]>
     */
    private array $queriedSkus = [];

    private ItemRequestValidator $validator;

    protected function setUp(): void
    {
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);

        $this->searchCriteriaBuilder->method('addFilter')->willReturnCallback(
            function (string $field, mixed $value, ?string $conditionType = null): SearchCriteriaBuilder {
                self::assertSame(ProposalItemRequestInterface::SKU, $field);
                self::assertSame('in', $conditionType);
                $this->queriedSkus[] = is_array($value) ? $value : [$value];

                return $this->searchCriteriaBuilder;
            }
        );
        $this->searchCriteriaBuilder->method('create')
            ->willReturn($this->createMock(SearchCriteriaInterface::class));

        $this->validator = new ItemRequestValidator($this->productRepository, $this->searchCriteriaBuilder);
    }

    /**
     * Fifty items, one query. The lookup is keyed by UNIQUE sku, so a repeated SKU does not even cost
     * an extra row in the IN clause.
     */
    public function testABatchOfFiftyItemsCostsExactlyOneProductQuery(): void
    {
        $skus = [];
        $items = [];
        for ($i = 1; $i <= 50; $i++) {
            $sku = sprintf('SKU-%02d', $i);
            $skus[] = $sku;
            $items[] = $this->itemRequest($sku, 1.0, 10.0);
        }
        // The same SKU twice must not widen the query.
        $items[] = $this->itemRequest('SKU-01', 2.0, 10.0);

        $this->productRepository->expects(self::once())
            ->method('getList')
            ->willReturn($this->searchResults(array_map(fn(string $sku): ProductInterface
                => $this->product($sku, Type::TYPE_SIMPLE), $skus)));

        $this->validator->validate($items);

        self::assertCount(1, $this->queriedSkus, 'The catalog must be asked exactly once for the batch.');
        self::assertSame($skus, $this->queriedSkus[0]);
    }

    /**
     * An empty batch asks the catalog nothing at all.
     */
    public function testAnEmptyBatchIssuesNoQuery(): void
    {
        $this->productRepository->expects(self::never())->method('getList');

        $this->validator->validate([]);

        self::assertSame([], $this->queriedSkus);
    }

    public function testAnUnknownSkuIsRejected(): void
    {
        $this->givenCatalog([]);

        $this->assertRejects([$this->itemRequest('GHOST', 1.0, 10.0)], ErrorCode::SKU_NOT_FOUND);
    }

    /**
     * v1 proposes simple products only: a configurable, bundle, grouped, virtual or downloadable
     * product has pricing behavior of its own that the negotiated price would silently contradict.
     *
     * @dataProvider unsupportedProductTypeProvider
     */
    public function testAnUnsupportedProductTypeIsRejected(string $typeId): void
    {
        $this->givenCatalog([$this->product('SKU-A', $typeId)]);

        $this->assertRejects(
            [$this->itemRequest('SKU-A', 1.0, 10.0)],
            ErrorCode::PRODUCT_TYPE_NOT_SUPPORTED
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedProductTypeProvider(): array
    {
        return [
            'configurable' => ['configurable'],
            'bundle' => ['bundle'],
            'grouped' => ['grouped'],
            'virtual' => ['virtual'],
            'downloadable' => ['downloadable'],
        ];
    }

    /**
     * The qty boundary: zero is REJECTED. An item nobody is buying is not an item, and removing a line
     * is a different operation on a different route.
     *
     * @dataProvider qtyProvider
     */
    public function testTheQtyBoundaryRejectsZeroAndBelow(mixed $qty, bool $isValid): void
    {
        $this->givenCatalog([$this->product('SKU-A', Type::TYPE_SIMPLE)]);
        $items = [$this->itemRequestWithRawData('SKU-A', $qty, 10.0)];

        if ($isValid) {
            $this->validator->validate($items);
            self::assertCount(1, $this->queriedSkus, 'A valid batch is accepted after one catalog lookup.');

            return;
        }

        $this->assertRejects($items, ErrorCode::QTY_NOT_POSITIVE);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function qtyProvider(): array
    {
        return [
            'one is allowed' => [1.0, true],
            'a fraction is allowed' => [0.5, true],
            'zero is rejected' => [0.0, false],
            'negative is rejected' => [-1.0, false],
            'a non-numeric string is rejected, not fatal' => ['abc', false],
            'null is rejected, not fatal' => [null, false],
            'an array is rejected, not fatal' => [[1], false],
        ];
    }

    /**
     * The price boundary: zero is ACCEPTED. A 100% negotiated discount is a legal outcome of a
     * negotiation, and refusing it would invent a business rule nobody asked for. Only negative — and
     * anything that is not a number at all — is nonsense.
     *
     * @dataProvider priceProvider
     */
    public function testThePriceBoundaryAcceptsZeroAndRejectsNegative(mixed $price, bool $isValid): void
    {
        $this->givenCatalog([$this->product('SKU-A', Type::TYPE_SIMPLE)]);
        $items = [$this->itemRequestWithRawData('SKU-A', 1.0, $price)];

        if ($isValid) {
            $this->validator->validate($items);
            self::assertCount(1, $this->queriedSkus, 'A valid batch is accepted after one catalog lookup.');

            return;
        }

        $this->assertRejects($items, ErrorCode::PRICE_NEGATIVE);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function priceProvider(): array
    {
        return [
            'zero is allowed' => [0.0, true],
            'positive is allowed' => [10.0, true],
            'one cent negative is rejected' => [-0.01, false],
            'negative is rejected' => [-10.0, false],
            'a non-numeric string is rejected, not fatal' => ['free', false],
            'null is rejected, not fatal' => [null, false],
        ];
    }

    /**
     * Rules run in a fixed order per item: an unknown SKU is reported before its (also invalid) qty,
     * so a caller fixing errors one at a time never sees them reshuffle.
     */
    public function testTheSkuIsReportedBeforeTheQty(): void
    {
        $this->givenCatalog([]);

        $this->assertRejects([$this->itemRequest('GHOST', 0.0, -1.0)], ErrorCode::SKU_NOT_FOUND);
    }

    /**
     * The product type is reported before the qty, for the same reason.
     */
    public function testTheProductTypeIsReportedBeforeTheQty(): void
    {
        $this->givenCatalog([$this->product('SKU-A', 'configurable')]);

        $this->assertRejects(
            [$this->itemRequest('SKU-A', 0.0, 10.0)],
            ErrorCode::PRODUCT_TYPE_NOT_SUPPORTED
        );
    }

    /**
     * The first violation in the batch wins, whichever item carries it.
     */
    public function testTheFirstViolationInTheBatchIsTheOneReported(): void
    {
        $this->givenCatalog([
            $this->product('SKU-A', Type::TYPE_SIMPLE),
            $this->product('SKU-B', Type::TYPE_SIMPLE),
        ]);

        $this->assertRejects(
            [
                $this->itemRequest('SKU-A', 1.0, 10.0),
                $this->itemRequest('SKU-B', 0.0, 10.0),
            ],
            ErrorCode::QTY_NOT_POSITIVE
        );
    }

    /**
     * Assert that the batch is refused with exactly the expected machine-readable code.
     *
     * @param ProposalItemRequestInterface[] $items
     */
    private function assertRejects(array $items, string $expectedErrorCode): void
    {
        try {
            $this->validator->validate($items);
        } catch (ProposalValidationException $e) {
            self::assertSame($expectedErrorCode, $e->getErrorCode());

            return;
        }

        self::fail(sprintf('The batch should have been rejected with "%s".', $expectedErrorCode));
    }

    /**
     * Make the catalog answer the batch query with the given products.
     *
     * @param ProductInterface[] $products
     */
    private function givenCatalog(array $products): void
    {
        $this->productRepository->method('getList')->willReturn($this->searchResults($products));
    }

    /**
     * @param ProductInterface[] $products
     * @return ProductSearchResultsInterface&MockObject
     */
    private function searchResults(array $products): ProductSearchResultsInterface
    {
        $searchResults = $this->createMock(ProductSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn($products);

        return $searchResults;
    }

    /**
     * @return ProductInterface&MockObject
     */
    private function product(string $sku, string $typeId): ProductInterface
    {
        $product = $this->createMock(ProductInterface::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getTypeId')->willReturn($typeId);

        return $product;
    }

    /**
     * Build a well-typed item request.
     */
    private function itemRequest(string $sku, float $qty, float $price): ProposalItemRequest
    {
        return $this->itemRequestWithRawData($sku, $qty, $price);
    }

    /**
     * Build an item request carrying whatever a deserializer might have put in it — including values
     * that are not numbers at all, which must produce an error code and never a PHP TypeError.
     */
    private function itemRequestWithRawData(string $sku, mixed $qty, mixed $price): ProposalItemRequest
    {
        return new ProposalItemRequest(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ExtensionAttributesFactory::class),
            $this->createMock(AttributeValueFactory::class),
            null,
            null,
            [
                ProposalItemRequestInterface::SKU => $sku,
                ProposalItemRequestInterface::QTY => $qty,
                ProposalItemRequestInterface::NEGOTIATED_PRICE => $price,
                ProposalItemRequestInterface::SORT_ORDER => 1,
            ]
        );
    }
}
