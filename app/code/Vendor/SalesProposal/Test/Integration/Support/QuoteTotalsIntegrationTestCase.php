<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Support;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Item;
use Magento\Tax\Model\ClassModel;
use Magento\Tax\Model\ResourceModel\TaxClass\CollectionFactory as TaxClassCollectionFactory;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Harness for the tests that run a REAL collectTotals() on a REAL quote.
 *
 * Three things here are load-bearing and would be wrong if done the obvious way:
 *
 * **The proposal is written through the SHARED repository.** The fee collector and the SalesRule
 * plugin both inject ProposalRepositoryInterface, and the object manager hands them the SHARED
 * instance — the one whose getByQuoteId() cache also caches the NEGATIVE answer (ADR-005). Saving the
 * fixture through a second, private instance (as ProposalIntegrationTestCase does, deliberately, to
 * keep its query counts honest) would leave the collector's instance still believing the cart has no
 * proposal, and every fee assertion in this file would fail for a reason that has nothing to do with
 * the collector. Writing through the shared instance is also what PRODUCTION does: the materializer
 * saves the proposal and then collects the quote's totals inside one request, and ProposalRepository
 * ::save() purges the cached "this quote has no proposal" precisely so that works.
 *
 * **The quote is saved BEFORE it is linked.** A proposal's materialized_quote_id has to point at a
 * quote that exists, so the quote is persisted first — and CartRepository::save() itself runs a
 * collectTotals() (QuoteRepository\SaveHandler), on a quote that has no id yet. That collect is the
 * ordinary-cart path, which is exactly what we want it to be.
 *
 * **Re-collecting means clearing the flag.** Quote::collectTotals() returns immediately if
 * totals_collected_flag is set — and CartRepository::save() has already set it. A test that calls
 * collectTotals() without clearing the flag measures nothing at all, quietly. recollect() clears it,
 * which is also what a real checkout request does when it loads a quote and re-collects it.
 *
 * ObjectManager use is the integration-test bootstrap exception to the constructor-injection rule.
 */
abstract class QuoteTotalsIntegrationTestCase extends ProposalIntegrationTestCase
{
    /**
     * The totals-segment code under test; the value of ProposalFee::COLLECTOR_CODE, restated so a
     * silent rename of the constant cannot silently rename the segment the checkout reads.
     */
    protected const FEE_CODE = 'salesproposal_fee';

    /**
     * The SKU of the fixture product (_files/negotiated_product.php), catalog price 100.00.
     */
    protected const SKU = 'sp-widget';

    /**
     * Magento's shipped "Taxable Goods" product tax class — 10% under _files/tax_rate_and_rules.php.
     */
    protected const TAX_CLASS_TAXABLE = 2;

    /**
     * "None": a fee that is charged and taxed at nothing. Core, not us, is what taxes it at nothing.
     */
    protected const TAX_CLASS_NONE = 0;

    /**
     * The reduced-rate product tax class created by _files/tax_rate_and_rules.php — 5%.
     */
    protected const TAX_CLASS_REDUCED_NAME = 'SalesProposalReducedRate';

    protected ?CartRepositoryInterface $cartRepository = null;

    protected ?ProductRepositoryInterface $productRepository = null;

    /**
     * The very repository instance the collector and the SalesRule plugin were injected with.
     */
    private ?ProposalRepositoryInterface $sharedRepository = null;

    private ?ProposalInterfaceFactory $proposalFactory = null;

    private ?ProposalItemInterfaceFactory $proposalItemFactory = null;

    private ?FeeInterfaceFactory $feeFactory = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cartRepository = $this->objectManager->get(CartRepositoryInterface::class);
        $this->productRepository = $this->objectManager->create(ProductRepositoryInterface::class);
        $this->sharedRepository = $this->objectManager->get(ProposalRepositoryInterface::class);
        $this->proposalFactory = $this->objectManager->get(ProposalInterfaceFactory::class);
        $this->proposalItemFactory = $this->objectManager->get(ProposalItemInterfaceFactory::class);
        $this->feeFactory = $this->objectManager->get(FeeInterfaceFactory::class);
    }

    /**
     * A real, persisted, guest cart with a real address and a real carrier — and negotiated prices.
     *
     * The item prices are set with setCustomPrice()/setOriginalCustomPrice(), which is how a
     * negotiated price reaches a quote: the catalog says 100.00 and the offer says something else, and
     * base_subtotal must come out at the offer's number, not the catalog's.
     *
     * @param array<int, array{sku?: string, qty: float, price: float}> $items
     */
    protected function createCart(array $items): Quote
    {
        /** @var Quote $quote */
        $quote = $this->objectManager->create(Quote::class);
        $quote->setStoreId(1);
        $quote->setIsActive(true);
        $quote->setIsMultiShipping(false);
        $quote->setCustomerIsGuest(true);
        $quote->setCustomerGroupId(0);
        $quote->setCustomerEmail('negotiated.buyer@example.com');

        foreach ($items as $spec) {
            $product = $this->productRepository->get((string)($spec['sku'] ?? self::SKU), false, 1, true);
            $item = $quote->addProduct($product, (float)$spec['qty']);
            self::assertInstanceOf(
                Item::class,
                $item,
                sprintf('The fixture product could not be added to the cart: %s', is_string($item) ? $item : '')
            );
            $item->setCustomPrice((float)$spec['price']);
            $item->setOriginalCustomPrice((float)$spec['price']);
            $item->getProduct()->setIsSuperMode(true);
        }

        $quote->getBillingAddress()->addData($this->addressData());
        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->addData($this->addressData());
        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->setShippingMethod('flatrate_flatrate');

        $this->cartRepository->save($quote);

        return $quote;
    }

    /**
     * Link a proposal carrying the given negotiated items and fees to an existing cart.
     *
     * The proposal's grand_total is NOT passed in: ProposalRepository::save() recomputes it server-side
     * (ADR-004) as sum(qty x negotiated price) + sum(fee amounts). That is the number the ADR-012
     * invariant is checked against, and a test that supplied it by hand would be checking its own
     * arithmetic rather than the repository's.
     *
     * @param array<int, array{sku?: string, qty: float, price: float}> $items
     * @param array<int, array{label: string, amount: float, taxClassId?: int}> $fees
     */
    protected function linkProposal(Quote $quote, array $items, array $fees = []): ProposalInterface
    {
        /** @var ProposalInterface $proposal */
        $proposal = $this->proposalFactory->create();
        $proposal->setName('Totals fixture');
        $proposal->setCustomerId(self::CUSTOMER_ID);
        $proposal->setStoreId(1);
        $proposal->setStatus(ProposalInterface::STATUS_ACTIVATED);
        $proposal->setCurrencyCode('USD');
        $proposal->setCreatedById(1);
        $proposal->setCreatedByType('admin');
        $proposal->setActivatedAt($this->utc());
        $proposal->setMaterializedQuoteId((int)$quote->getId());

        $proposal->setItems(array_map(
            function (array $spec): ProposalItemInterface {
                /** @var ProposalItemInterface $item */
                $item = $this->proposalItemFactory->create();
                $item->setSku((string)($spec['sku'] ?? self::SKU));
                $item->setQty((float)$spec['qty']);
                $item->setNegotiatedPrice((float)$spec['price']);
                $item->setSortOrder(0);

                return $item;
            },
            $items
        ));

        if ($fees !== []) {
            $proposal->setFees(array_map(
                fn (array $spec): FeeInterface => $this->feeFactory->create(
                    [
                        'label' => (string)$spec['label'],
                        'amount' => (float)$spec['amount'],
                        'taxClassId' => (int)($spec['taxClassId'] ?? self::TAX_CLASS_NONE),
                    ]
                ),
                $fees
            ));
        }

        return $this->sharedRepository->save($proposal);
    }

    /**
     * Run the real totals pipeline, the way a checkout request runs it.
     *
     * Clearing totals_collected_flag is not a trick to make the test work: it is what every checkout
     * request does. The quote is collected at the shipping estimate, again at the payment step and
     * again when the order is placed, and the fee must be the same each time.
     */
    protected function recollect(Quote $quote): void
    {
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /**
     * The totals segments as the checkout reads them: TotalsReader -> every collector's fetch().
     *
     * @return array<string, Total>
     */
    protected function segments(Quote $quote): array
    {
        return $this->addressOf($quote)->getTotals();
    }

    /**
     * The fee segment, or null when the collector produced none.
     */
    protected function feeSegment(Quote $quote): ?Total
    {
        return $this->segments($quote)[self::FEE_CODE] ?? null;
    }

    /**
     * The base-currency amount the fee collector wrote into the totals, straight off the address.
     *
     * Total::setBaseTotalAmount('salesproposal_fee', x) stores x under 'base_salesproposal_fee_amount'
     * (the prefix goes in FRONT of the whole key, not before '_amount'), and collectAddressTotals()
     * copies the total's data onto the address. This is the number ADR-012's invariant adds to
     * base_subtotal, and the number bolt 007 will read.
     */
    protected function feeBaseAmount(Quote $quote): float
    {
        return (float)$this->addressOf($quote)->getData('base_' . self::FEE_CODE . '_amount');
    }

    /**
     * The display-currency amount the fee collector wrote into the totals.
     */
    protected function feeAmount(Quote $quote): float
    {
        return (float)$this->addressOf($quote)->getData(self::FEE_CODE . '_amount');
    }

    /**
     * The address the totals of a physical quote live on.
     */
    protected function addressOf(Quote $quote): Address
    {
        return $quote->getShippingAddress();
    }

    /**
     * The id of a product tax class created by _files/tax_rate_and_rules.php, resolved by name.
     *
     * Resolved rather than hardcoded: the id is whatever auto-increment happened to hand out.
     */
    protected function productTaxClassId(string $className): int
    {
        $collection = $this->objectManager->get(TaxClassCollectionFactory::class)->create();
        $collection->addFieldToFilter('class_type', ClassModel::TAX_CLASS_TYPE_PRODUCT)
            ->addFieldToFilter('class_name', $className);

        $taxClass = $collection->getFirstItem();
        self::assertNotEmpty(
            $taxClass->getId(),
            sprintf('The tax class "%s" is missing; the tax fixture did not run.', $className)
        );

        return (int)$taxClass->getId();
    }

    /**
     * Run the given operation with the connection profiler on and return the SQL it issued.
     *
     * Transaction and connect profiles are skipped: only statements count. Same technique, and same
     * caveat, as ProposalRepositoryTest — the framework's database isolation holds an outer transaction
     * open, so nested BEGIN/COMMIT issue no statement of their own.
     *
     * @return string[]
     */
    protected function captureQueries(callable $operation): array
    {
        self::assertInstanceOf(
            Mysql::class,
            $this->connection,
            'Query counting requires the PDO MySQL adapter and its Zend_Db profiler.'
        );

        $profiler = $this->connection->getProfiler();
        $profiler->clear();
        $profiler->setEnabled(true);

        try {
            $operation();
        } finally {
            $profiler->setEnabled(false);
        }

        $queries = [];
        foreach ($profiler->getQueryProfiles() ?: [] as $profile) {
            $isBookkeeping = $profile->getQueryType()
                & (\Zend_Db_Profiler::TRANSACTION | \Zend_Db_Profiler::CONNECT);
            if ($isBookkeeping) {
                continue;
            }
            $queries[] = $profile->getQuery();
        }
        $profiler->clear();

        return $queries;
    }

    /**
     * A US/California address: the jurisdiction _files/tax_rate_and_rules.php taxes.
     *
     * @return array<string, mixed>
     */
    private function addressData(): array
    {
        return [
            'firstname' => 'Negotiated',
            'lastname' => 'Buyer',
            'street' => ['1 Market Street'],
            'city' => 'Los Angeles',
            'region_id' => 12,
            'region' => 'California',
            'postcode' => '90210',
            'country_id' => 'US',
            'telephone' => '5550100',
            'email' => 'negotiated.buyer@example.com',
            'save_in_address_book' => 0,
        ];
    }
}
