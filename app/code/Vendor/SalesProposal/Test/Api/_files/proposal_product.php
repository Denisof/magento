<?php

/**
 * A real, simple, enabled product for the item routes to price.
 *
 * The two item rules a stub could only pretend to prove — does this SKU exist, and is it a product type
 * the module supports — are decided by the merchant's catalog, so the API tests give it one.
 */

declare(strict_types=1);

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config as EavConfig;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

$attributeSetId = (int)$objectManager->get(EavConfig::class)
    ->getEntityType(ProductAttributeInterface::ENTITY_TYPE_CODE)
    ->getDefaultAttributeSetId();

/** @var ProductInterface $product */
$product = $objectManager->create(ProductInterfaceFactory::class)->create();
$product->setTypeId(Type::TYPE_SIMPLE)
    ->setAttributeSetId($attributeSetId)
    ->setSku('proposal-simple-1')
    ->setName('Proposal Simple Product')
    ->setPrice(10.0)
    ->setVisibility(Visibility::VISIBILITY_BOTH)
    ->setStatus(Status::STATUS_ENABLED);
$product->setData('website_ids', [1]);
$product->setData('stock_data', ['qty' => 100, 'is_in_stock' => 1, 'manage_stock' => 1]);

$objectManager->create(ProductRepositoryInterface::class)->save($product);
