<?php

/**
 * One simple, in-stock, TAXABLE product for the totals tests to negotiate a price on.
 *
 * Its catalog price (100.00) is deliberately NOT the price the quote item carries: every totals test
 * puts a negotiated price on the item with setCustomPrice(), and a subtotal that came out at 100.00
 * would mean the negotiated price had been wiped — which is the failure the FR-6 verification exists
 * to catch. Tax class 2 is Magento's shipped "Taxable Goods".
 */

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var Product $product */
$product = $objectManager->create(Product::class);
$product->setTypeId(Type::TYPE_SIMPLE)
    ->setAttributeSetId(4)
    ->setWebsiteIds([1])
    ->setName('Negotiated widget')
    ->setSku('sp-widget')
    ->setPrice(100.00)
    ->setTaxClassId(2)
    ->setVisibility(Visibility::VISIBILITY_BOTH)
    ->setStatus(Status::STATUS_ENABLED)
    ->setStockData(
        [
            'use_config_manage_stock' => 1,
            'qty' => 1000,
            'is_qty_decimal' => 0,
            'is_in_stock' => 1,
        ]
    );

$objectManager->get(ProductRepositoryInterface::class)->save($product);
