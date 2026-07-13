<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model\CartFocus;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Vendor\SalesProposal\Model\ErrorCode;
use Vendor\SalesProposal\Model\Event\ProposalDisabledPayload;
use Vendor\SalesProposal\Model\Event\ProposalEnabledPayload;
use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposal\Test\Integration\Support\PayloadSpyObserver;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The cart-focus operations against the real quote engine (revision 2, stories 006 + 007).
 *
 * What a unit test cannot prove is exactly what FR-17 promises the customer: that leaving a locked
 * proposal cart gives them back the REAL cart they had before — same rows, same items — that the
 * negotiated cart survives the excursion byte-identically, that the demotion of a displaced proposal
 * really commits with the enabling one, and that "at most one enabled proposal, exactly one active
 * cart" holds in the database after every step.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class DisableResumeTest extends ManagementIntegrationTestCase
{
    private ?CartRepositoryInterface $cartRepository = null;

    private ?CartManagementInterface $cartManagement = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cartRepository = $this->objectManager->get(CartRepositoryInterface::class);
        $this->cartManagement = $this->objectManager->get(CartManagementInterface::class);
    }

    /**
     * The full round trip (story 007 ACs 1-3, 6): enable on top of a non-empty ordinary cart, disable
     * — the proposal reads accepted, its kept cart is inactive, and the ORIGINAL ordinary cart is
     * active again with its item — then re-enable: the negotiated cart returns byte-identically,
     * with a real accepted -> enabled transition, and terms_accepted_at never moved.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testDisableRestoresTheOrdinaryCartAndReEnableRestoresTheMoney(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $this->purgeQuotesOf($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver(
            [ProposalEnabledPayload::EVENT_NAME, ProposalDisabledPayload::EVENT_NAME],
            $spy
        );

        $ordinaryCartId = $this->createOrdinaryCartWithOneWidget($customerId);
        $proposalId = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]]
        )->getEntityId();

        // Enable: the ordinary cart is kept (inactive), the negotiated cart takes over.
        $this->management()->enable($proposalId, true);
        $keptQuoteId = (int)$this->rawColumn($proposalId, 'materialized_quote_id');
        $termsAcceptedAt = $this->rawColumn($proposalId, 'terms_accepted_at');
        $negotiatedMoney = $this->moneySnapshot($keptQuoteId);
        self::assertFalse($this->cartIsActive($ordinaryCartId), 'Enabling parks the ordinary cart.');

        // Disable: back to normal shopping — the SAME ordinary cart, its item intact.
        $disabled = $this->management()->disable($proposalId);

        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $disabled->getStatus());
        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $this->rawStatus($proposalId));
        self::assertTrue(
            $this->cartIsActive($ordinaryCartId),
            'Disable must restore the customer\'s own previous cart, not a fresh one.'
        );
        self::assertFalse($this->cartIsActive($keptQuoteId), 'The negotiated cart is parked, kept.');
        self::assertSame(1, $this->countActiveQuotesFor($customerId));
        self::assertCount(
            1,
            $this->cartRepository->get($ordinaryCartId)->getAllVisibleItems(),
            'The restored cart still holds what the customer had in it.'
        );

        $disabledPayloads = $spy->getPayloadsFor(ProposalDisabledPayload::EVENT_NAME);
        self::assertCount(1, $disabledPayloads, 'One explicit disable, one salesproposal_disabled.');
        self::assertFalse($disabledPayloads[0]->isAutoDemoted());
        self::assertNull($disabledPayloads[0]->getSupersededByProposalId());

        // Re-enable, WITHOUT the terms flag: the same cart comes back, the money untouched.
        $this->management()->enable($proposalId, false);

        self::assertSame(ProposalInterface::STATUS_ENABLED, $this->rawStatus($proposalId));
        self::assertSame(
            $keptQuoteId,
            (int)$this->rawColumn($proposalId, 'materialized_quote_id'),
            'The kept cart is switched back, never rebuilt while it exists.'
        );
        self::assertTrue($this->cartIsActive($keptQuoteId));
        self::assertFalse($this->cartIsActive($ordinaryCartId));
        self::assertSame(
            $negotiatedMoney,
            $this->moneySnapshot($keptQuoteId),
            'The negotiated money must survive the disable/re-enable excursion byte-identically.'
        );
        self::assertSame(
            $termsAcceptedAt,
            $this->rawColumn($proposalId, 'terms_accepted_at'),
            'Re-enable is a cart switch, not a fresh acceptance: the stamp never moves.'
        );

        $enabledPayloads = $spy->getPayloadsFor(ProposalEnabledPayload::EVENT_NAME);
        self::assertCount(2, $enabledPayloads, 'First enable plus re-enable: two real transitions.');
        self::assertSame(ProposalInterface::STATUS_OPEN, $enabledPayloads[0]->getSourceStatus());
        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $enabledPayloads[1]->getSourceStatus());
    }

    /**
     * No ordinary cart survives (story 007 AC3): resuming normal shopping still succeeds, on a fresh
     * empty active cart — never on the parked negotiated one, and never cartless.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testDisableWithNoOrdinaryCartYieldsAFreshEmptyActiveCart(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $this->purgeQuotesOf($customerId);

        $proposalId = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 50.0]]
        )->getEntityId();
        $this->management()->enable($proposalId, true);
        $keptQuoteId = (int)$this->rawColumn($proposalId, 'materialized_quote_id');

        $this->management()->disable($proposalId);

        $active = $this->cartRepository->getActiveForCustomer($customerId);
        self::assertNotSame($keptQuoteId, (int)$active->getId(), 'The parked cart must not be the answer.');
        self::assertCount(0, $active->getAllVisibleItems(), 'A fresh cart starts empty.');
        self::assertSame(1, $this->countActiveQuotesFor($customerId));
        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $this->rawStatus($proposalId));
    }

    /**
     * The single-enabled invariant end to end (story 006 AC3): enabling proposal B auto-demotes
     * enabled proposal A in the same operation — A reads accepted, its event names B as the
     * superseder, B's cart is the one active cart, and the database counts exactly one enabled row.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testEnablingASecondProposalDemotesTheFirst(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $this->purgeQuotesOf($customerId);

        $spy = new PayloadSpyObserver();
        $this->registerObserver([ProposalDisabledPayload::EVENT_NAME], $spy);

        $first = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 2.0, 'price' => 80.0]]
        )->getEntityId();
        $second = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 90.0]]
        )->getEntityId();

        $this->management()->enable($first, true);
        $firstQuoteId = (int)$this->rawColumn($first, 'materialized_quote_id');

        $this->management()->enable($second, true);

        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $this->rawStatus($first));
        self::assertSame(ProposalInterface::STATUS_ENABLED, $this->rawStatus($second));
        self::assertSame(
            1,
            $this->countEnabledProposalsFor($customerId),
            'A customer has AT MOST ONE enabled proposal, in the database, after every operation.'
        );
        self::assertFalse($this->cartIsActive($firstQuoteId), 'The demoted proposal\'s cart is parked.');
        self::assertSame(1, $this->countActiveQuotesFor($customerId));

        $demotions = $spy->getPayloadsFor(ProposalDisabledPayload::EVENT_NAME);
        self::assertCount(1, $demotions);
        self::assertTrue($demotions[0]->isAutoDemoted(), 'A displacement, not an explicit disable.');
        self::assertSame($second, $demotions[0]->getSupersededByProposalId());
        self::assertSame($first, $demotions[0]->getProposalId());
    }

    /**
     * The refusal (story 007 AC5): disable on anything not enabled is a coded conflict and changes
     * nothing — asserted through the same service the REST route will call.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     */
    public function testDoubleDisableIsRefusedWithTheStableCode(): void
    {
        $customerId = $this->customerIdOf();
        $this->actingAsCustomer($customerId);
        $this->purgeQuotesOf($customerId);

        $proposalId = (int)$this->persistOpenProposal(
            $customerId,
            [['sku' => 'sp-widget', 'qty' => 1.0, 'price' => 50.0]]
        )->getEntityId();
        $this->management()->enable($proposalId, true);
        $this->management()->disable($proposalId);

        try {
            $this->management()->disable($proposalId);
            self::fail('A second disable must be refused: the proposal is no longer enabled.');
        } catch (ProposalStateConflictException $e) {
            self::assertSame(ErrorCode::PROPOSAL_NOT_ENABLED, $e->getErrorCode());
        }

        self::assertSame(ProposalInterface::STATUS_ACCEPTED, $this->rawStatus($proposalId));
        self::assertSame(1, $this->countActiveQuotesFor($customerId), 'Still exactly one active cart.');
    }

    /**
     * Start from a clean cart slate: the shared sandbox database leaks quote rows across runs (the
     * per-test rollback does not always reclaim them — a pre-existing environment behavior the older
     * ReEnableTest also exhibits), and the fixture customer always carries id 1, so a leftover cart
     * from an earlier run would masquerade as this customer's kept ordinary cart and corrupt the
     * resume assertions. The delete runs inside the test transaction and rolls back with it.
     */
    private function purgeQuotesOf(int $customerId): void
    {
        $this->connection->delete(
            $this->resource->getTableName('quote'),
            ['customer_id = ?' => $customerId]
        );
    }

    /**
     * An ordinary active cart holding one sp-widget at catalog price, persisted for the customer.
     */
    private function createOrdinaryCartWithOneWidget(int $customerId): int
    {
        $cartId = (int)$this->cartManagement->createEmptyCartForCustomer($customerId);
        $quote = $this->cartRepository->get($cartId);
        $product = $this->objectManager->get(ProductRepositoryInterface::class)->get('sp-widget');
        $quote->addProduct($product, 1);
        $this->cartRepository->save($quote);

        return $cartId;
    }

    /**
     * How many of the customer's proposals the database says are enabled — the invariant, raw.
     */
    private function countEnabledProposalsFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_proposal'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
                ->where('status = ?', ProposalInterface::STATUS_ENABLED)
        );
    }

    /**
     * Every negotiated number on the quote, straight from the database, for byte-identity assertions.
     *
     * @return array<string, mixed>
     */
    private function moneySnapshot(int $quoteId): array
    {
        $quote = $this->connection->fetchRow(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['base_subtotal', 'base_grand_total'])
                ->where('entity_id = ?', $quoteId)
        );
        $items = $this->connection->fetchAll(
            $this->connection->select()
                ->from(
                    $this->resource->getTableName('quote_item'),
                    ['sku', 'qty', 'custom_price', 'base_price', 'base_row_total']
                )
                ->where('quote_id = ?', $quoteId)
                ->order('item_id ASC')
        );

        return ['quote' => $quote, 'items' => $items];
    }

    /**
     * Whether the quote with the given id is currently active.
     */
    private function cartIsActive(int $quoteId): bool
    {
        return (bool)$this->cartRepository->get($quoteId)->getIsActive();
    }

    /**
     * How many of the customer's quote rows are active — the "exactly one active cart" assertion.
     */
    private function countActiveQuotesFor(int $customerId): int
    {
        return (int)$this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('quote'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
                ->where('is_active = 1')
        );
    }

    /**
     * Persist an open proposal for the given customer, mirroring ReEnableTest's fixture writer.
     *
     * @param array<int, array{sku: string, qty: float, price: float}> $items
     */
    private function persistOpenProposal(int $customerId, array $items): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Disable-resume fixture');
        $proposal->setCustomerId($customerId);
        $proposal->setStoreId(1);
        $proposal->setStatus(ProposalInterface::STATUS_OPEN);
        $proposal->setCurrencyCode($this->baseCurrencyOf(1));
        $proposal->setCreatedById(1);
        $proposal->setCreatedByType('admin');

        $itemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $proposal->setItems(array_map(
            function (array $spec) use ($itemFactory): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $itemFactory->create();
                $item->setSku($spec['sku']);
                $item->setQty($spec['qty']);
                $item->setNegotiatedPrice($spec['price']);
                $item->setSortOrder(0);

                return $item;
            },
            $items
        ));

        return $this->objectManager->create(ProposalRepositoryInterface::class)->save($proposal);
    }
}
