<?php

/**
 * A store that actually charges tax — without which the ADR-012 invariant proves nothing.
 *
 * Two product tax classes, two rates, so the "two fees with different tax classes" case has real
 * arithmetic behind it rather than one rate applied twice:
 *
 *   - "Taxable Goods" (id 2, shipped by Magento; the product fixture's class)  -> 10%
 *   - "SalesProposalReducedRate" (created here)                                ->  5%
 *
 * Both rules are written for EVERY customer tax class in the store, so they apply to the guest carts
 * these tests build (group 0 -> customer tax class "Retail Customer") without the test having to
 * assume an id.
 *
 * US / California / any postcode: the addresses the harness builds all live there, and tax is
 * calculated on the shipping address (tax/calculation/based_on = shipping, Magento's default and
 * asserted by @magentoConfigFixture in the tests).
 */

declare(strict_types=1);

use Magento\Tax\Model\Calculation\Rate;
use Magento\Tax\Model\Calculation\Rule;
use Magento\Tax\Model\ClassModel;
use Magento\Tax\Model\ResourceModel\TaxClass\CollectionFactory;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var ClassModel $reducedClass */
$reducedClass = $objectManager->create(ClassModel::class);
$reducedClass->setClassName('SalesProposalReducedRate')
    ->setClassType(ClassModel::TAX_CLASS_TYPE_PRODUCT)
    ->save();

/** @var CollectionFactory $taxClassCollectionFactory */
$taxClassCollectionFactory = $objectManager->get(CollectionFactory::class);
$customerTaxClassIds = $taxClassCollectionFactory->create()
    ->addFieldToFilter('class_type', ClassModel::TAX_CLASS_TYPE_CUSTOMER)
    ->getAllIds();

/** @var Rate $standardRate */
$standardRate = $objectManager->create(Rate::class);
$standardRate->setData(
    [
        'tax_country_id' => 'US',
        'tax_region_id' => '12',
        'tax_postcode' => '*',
        'code' => 'SP-US-CA-Standard-10',
        'rate' => '10.00',
    ]
)->save();

/** @var Rate $reducedRate */
$reducedRate = $objectManager->create(Rate::class);
$reducedRate->setData(
    [
        'tax_country_id' => 'US',
        'tax_region_id' => '12',
        'tax_postcode' => '*',
        'code' => 'SP-US-CA-Reduced-5',
        'rate' => '5.00',
    ]
)->save();

/** @var Rule $standardRule */
$standardRule = $objectManager->create(Rule::class);
$standardRule->setData(
    [
        'code' => 'SP Standard Goods 10%',
        'priority' => 0,
        'position' => 0,
        'customer_tax_class_ids' => $customerTaxClassIds,
        'product_tax_class_ids' => [2],
        'tax_rate_ids' => [$standardRate->getId()],
        'tax_rates_codes' => [$standardRate->getId() => $standardRate->getCode()],
    ]
)->save();

/** @var Rule $reducedRule */
$reducedRule = $objectManager->create(Rule::class);
$reducedRule->setData(
    [
        'code' => 'SP Reduced Goods 5%',
        'priority' => 0,
        'position' => 0,
        'customer_tax_class_ids' => $customerTaxClassIds,
        'product_tax_class_ids' => [(int)$reducedClass->getId()],
        'tax_rate_ids' => [$reducedRate->getId()],
        'tax_rates_codes' => [$reducedRate->getId() => $reducedRate->getCode()],
    ]
)->save();
