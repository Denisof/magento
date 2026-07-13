<?php

/**
 * Rollback for negotiated_product.php — needed by the tests that run with @magentoDbIsolation
 * disabled (the materializer's rollback tests): outside a wrapping transaction the fixture's
 * product would otherwise outlive the test and collide with every later sp-widget insert.
 */

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var Registry $registry */
$registry = $objectManager->get(Registry::class);
$registry->unregister('isSecureArea');
$registry->register('isSecureArea', true);

try {
    $productRepository = $objectManager->get(ProductRepositoryInterface::class);
    $productRepository->deleteById('sp-widget');
} catch (NoSuchEntityException $e) {
    // Already gone — a transactional sibling test rolled it back.
}

$registry->unregister('isSecureArea');
$registry->register('isSecureArea', false);
