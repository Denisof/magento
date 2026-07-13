<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\Data\ProductSalableResultInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Actor\ActorResolver;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Event\ProposalModificationBlockedPayload;
use Vendor\SalesProposal\Model\Expiry\ExpiryChecker;
use Vendor\SalesProposal\Model\Materializer\ActivationPreflight;
use Vendor\SalesProposal\Model\Proposal\TransitionContext;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The five gates are the module's front door: every refusal must be typed, carry a stable error_code,
 * and be audited (approved design gate: ALL refusals dispatch salesproposal_modification_blocked, not
 * only the stock one). The gates also run cheapest-first, so a wrong status refuses before an MSI query
 * is ever issued — asserted by proving the stock services are never touched on the cheap refusals.
 */
class ActivationPreflightTest extends TestCase
{
    private const STORE_ID = 1;
    private const PROPOSAL_ID = 42;
    private const WEBSITE_CODE = 'base';
    private const STOCK_ID = 7;

    /**
     * @var StoreManagerInterface&MockObject
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var TaxConfig&MockObject
     */
    private TaxConfig $taxConfig;

    /**
     * @var ExpiryChecker&MockObject
     */
    private ExpiryChecker $expiryChecker;

    /**
     * @var StockResolverInterface&MockObject
     */
    private StockResolverInterface $stockResolver;

    /**
     * @var IsProductSalableForRequestedQtyInterface&MockObject
     */
    private IsProductSalableForRequestedQtyInterface $isSalable;

    /**
     * @var ActorResolver&MockObject
     */
    private ActorResolver $actorResolver;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $eventManager;

    private ActivationPreflight $preflight;

    protected function setUp(): void
    {
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->taxConfig = $this->createMock(TaxConfig::class);
        $this->expiryChecker = $this->createMock(ExpiryChecker::class);
        $this->stockResolver = $this->createMock(StockResolverInterface::class);
        $this->isSalable = $this->createMock(IsProductSalableForRequestedQtyInterface::class);
        $this->actorResolver = $this->createMock(ActorResolver::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-07-12 12:00:00');

        $this->actorResolver->method('resolve')->willReturn(TransitionContext::customer(5));

        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn(self::WEBSITE_CODE);
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $this->storeManager->method('getStore')->willReturn($store);
        $this->storeManager->method('getWebsite')->willReturn($website);

        $stock = $this->createMock(StockInterface::class);
        $stock->method('getStockId')->willReturn(self::STOCK_ID);
        $this->stockResolver->method('execute')->willReturn($stock);

        $this->preflight = new ActivationPreflight(
            $this->storeManager,
            $this->taxConfig,
            $this->expiryChecker,
            $this->stockResolver,
            $this->isSalable,
            $this->actorResolver,
            $this->eventManager,
            $dateTime
        );
    }

    /**
     * The legal path: an open, live, currency-matched, tax-exclusive proposal whose every SKU is salable
     * passes with no exception and — this is the assertion that matters — no blocked-attempt event.
     */
    public function testAValidProposalPassesEveryGateWithoutAuditingARefusal(): void
    {
        $this->taxConfig->method('priceIncludesTax')->willReturn(false);
        $this->isSalable->method('execute')->willReturn($this->salableResult(true));
        $this->eventManager->expects(self::never())->method('dispatch');

        $proposal = $this->proposal([
            $this->item('sku-a', 2.0),
            $this->item('sku-b', 1.0),
        ]);

        $this->preflight->assertCanMaterialize($proposal);
    }

    /**
     * Gate 1 refuses a non-open proposal with the contract's InvalidTransitionException, and audits it —
     * before any expiry, currency, tax or stock work is done (the stock services are never called).
     *
     * @dataProvider nonOpenStatuses
     */
    public function testWrongStatusIsRefusedAndAuditedBeforeAnyOtherGate(string $status): void
    {
        $this->stockResolver->expects(self::never())->method('execute');
        $this->isSalable->expects(self::never())->method('execute');
        $this->expectBlockedEvent();

        $proposal = $this->proposal([$this->item('sku-a', 1.0)], $status);

        $this->expectException(InvalidTransitionException::class);
        $this->preflight->assertCanMaterialize($proposal);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonOpenStatuses(): array
    {
        return [
            'draft' => [ProposalInterface::STATUS_DRAFT],
            'activated' => [ProposalInterface::STATUS_ACTIVATED],
            'ordered' => [ProposalInterface::STATUS_ORDERED],
            'revoked' => [ProposalInterface::STATUS_REVOKED],
            'expired' => [ProposalInterface::STATUS_EXPIRED],
        ];
    }

    public function testExpiredProposalIsRefusedAndAudited(): void
    {
        $this->expiryChecker->method('isExpired')->willReturn(true);
        $this->expectBlockedEvent();

        $proposal = $this->proposal([$this->item('sku-a', 1.0)]);

        $this->assertValidationError(ErrorCode::PROPOSAL_EXPIRED, $proposal);
    }

    public function testCurrencyDriftIsRefusedAndAudited(): void
    {
        $this->expiryChecker->method('isExpired')->willReturn(false);
        $this->expectBlockedEvent();

        $proposal = $this->proposal([$this->item('sku-a', 1.0)], ProposalInterface::STATUS_OPEN, 'EUR');

        $this->assertValidationError(ErrorCode::CURRENCY_MISMATCH, $proposal);
    }

    public function testTaxInclusiveStoreIsRefusedAndAudited(): void
    {
        $this->expiryChecker->method('isExpired')->willReturn(false);
        $this->taxConfig->method('priceIncludesTax')->willReturn(true);
        $this->expectBlockedEvent();

        $proposal = $this->proposal([$this->item('sku-a', 1.0)]);

        $this->assertValidationError(ErrorCode::TAX_INCLUSIVE_NOT_SUPPORTED, $proposal);
    }

    /**
     * Every failing SKU is named, not just the first: a customer with two dead lines gets one message
     * listing both.
     */
    public function testEveryOutOfStockSkuIsNamedInOneAuditedRefusal(): void
    {
        $this->expiryChecker->method('isExpired')->willReturn(false);
        $this->taxConfig->method('priceIncludesTax')->willReturn(false);
        $this->isSalable->method('execute')->willReturnCallback(
            fn(string $sku): ProductSalableResultInterface => $this->salableResult($sku === 'ok')
        );
        $this->expectBlockedEvent();

        $proposal = $this->proposal([
            $this->item('dead-1', 1.0),
            $this->item('ok', 1.0),
            $this->item('dead-2', 3.0),
        ]);

        try {
            $this->preflight->assertCanMaterialize($proposal);
            self::fail('An out-of-stock proposal must be refused.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::SKU_NOT_SALABLE, $e->getErrorCode());
            self::assertStringContainsString('dead-1', $e->getMessage());
            self::assertStringContainsString('dead-2', $e->getMessage());
            self::assertStringNotContainsString('ok', $e->getMessage());
        }
    }

    /**
     * The re-materialize entry point (bolt 008): gates 3-5 only. An ACTIVATED proposal whose expiry
     * moment has long passed sails through — status is a first-activation question, and expiry is
     * decided only while a proposal is open (ADR-009: an accepted offer does not lapse out of its own
     * cart) — which is proven by never consulting the ExpiryChecker at all.
     */
    public function testRematerializeSkipsTheStatusAndExpiryGates(): void
    {
        $this->taxConfig->method('priceIncludesTax')->willReturn(false);
        $this->isSalable->method('execute')->willReturn($this->salableResult(true));
        $this->expiryChecker->expects(self::never())->method('isExpired');
        $this->eventManager->expects(self::never())->method('dispatch');

        $proposal = $this->proposal(
            [$this->item('sku-a', 2.0)],
            ProposalInterface::STATUS_ACTIVATED
        );

        $this->preflight->assertCanRematerialize($proposal);
    }

    /**
     * The gates that DO run on re-materialization refuse and audit exactly as on first activation:
     * the cart may be rebuilt only if it can be rebuilt truthfully.
     */
    public function testRematerializeStillRefusesCurrencyDriftAudited(): void
    {
        $this->expectBlockedEvent();

        $proposal = $this->proposal(
            [$this->item('sku-a', 1.0)],
            ProposalInterface::STATUS_ACTIVATED,
            'EUR'
        );

        try {
            $this->preflight->assertCanRematerialize($proposal);
            self::fail('Currency drift must refuse a re-materialization too.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::CURRENCY_MISMATCH, $e->getErrorCode());
        }
    }

    /**
     * And the stock gate: a vanished cart may not be rebuilt around lines the store can no longer sell.
     */
    public function testRematerializeStillRefusesUnsalableSkusAudited(): void
    {
        $this->taxConfig->method('priceIncludesTax')->willReturn(false);
        $this->isSalable->method('execute')->willReturn($this->salableResult(false));
        $this->expectBlockedEvent();

        $proposal = $this->proposal(
            [$this->item('dead-sku', 2.0)],
            ProposalInterface::STATUS_ACTIVATED
        );

        try {
            $this->preflight->assertCanRematerialize($proposal);
            self::fail('An unsalable line must refuse a re-materialization too.');
        } catch (ProposalValidationException $e) {
            self::assertSame(ErrorCode::SKU_NOT_SALABLE, $e->getErrorCode());
            self::assertStringContainsString('dead-sku', $e->getMessage());
        }
    }

    /**
     * Assert the given proposal is refused with a ProposalValidationException carrying the given code.
     */
    private function assertValidationError(string $expectedCode, ProposalInterface $proposal): void
    {
        try {
            $this->preflight->assertCanMaterialize($proposal);
            self::fail('The proposal should have been refused.');
        } catch (ProposalValidationException $e) {
            self::assertSame($expectedCode, $e->getErrorCode());
        }
    }

    /**
     * Assert exactly one blocked-attempt event is dispatched, with a null quote id and 'enable' operation.
     */
    private function expectBlockedEvent(): void
    {
        $this->eventManager->expects(self::once())
            ->method('dispatch')
            ->with(
                ProposalModificationBlockedPayload::EVENT_NAME,
                self::callback(function (array $data): bool {
                    $payload = $data['payload'] ?? null;
                    return $payload instanceof ProposalModificationBlockedPayload
                        && $payload->getQuoteId() === null
                        && $payload->getOperation() === 'enable'
                        && $payload->getProposalId() === self::PROPOSAL_ID;
                })
            );
    }

    /**
     * @param ProposalItemInterface[] $items
     */
    private function proposal(
        array $items,
        string $status = ProposalInterface::STATUS_OPEN,
        string $currency = 'USD'
    ): ProposalInterface {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getStatus')->willReturn($status);
        $proposal->method('getStoreId')->willReturn(self::STORE_ID);
        $proposal->method('getCurrencyCode')->willReturn($currency);
        $proposal->method('getExpiresAt')->willReturn('2026-12-31 00:00:00');
        $proposal->method('getItems')->willReturn($items);

        return $proposal;
    }

    private function item(string $sku, float $qty): ProposalItemInterface
    {
        $item = $this->createMock(ProposalItemInterface::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getQty')->willReturn($qty);

        return $item;
    }

    private function salableResult(bool $salable): ProductSalableResultInterface
    {
        $result = $this->createMock(ProductSalableResultInterface::class);
        $result->method('isSalable')->willReturn($salable);
        $result->method('getErrors')->willReturn([]);

        return $result;
    }
}
