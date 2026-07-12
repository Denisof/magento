<?php

/**
 * The rule FR-8 exists because of: "10% off everything, this week", live, site-wide, no coupon.
 *
 * Deliberately UNCONDITIONAL — no qty condition, no product condition. A rule with conditions could
 * fail to apply for a reason that has nothing to do with this module, and the SalesRule exclusion
 * test would then pass while proving nothing. This one applies to every cart in the store unless
 * something stops it, and the only thing allowed to stop it is
 * Plugin\SalesRule\ExcludeMaterializedQuotes.
 */

declare(strict_types=1);

use Magento\Customer\Model\GroupManagement;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

$websiteId = $objectManager->get(StoreManagerInterface::class)->getWebsite()->getId();

/** @var Rule $salesRule */
$salesRule = $objectManager->create(Rule::class);
$salesRule->setData(
    [
        'name' => '10% off everything',
        'is_active' => 1,
        'customer_group_ids' => [GroupManagement::NOT_LOGGED_IN_ID],
        'coupon_type' => Rule::COUPON_TYPE_NO_COUPON,
        'simple_action' => 'by_percent',
        'discount_amount' => 10,
        'discount_step' => 0,
        'stop_rules_processing' => 0,
        'sort_order' => 0,
        'website_ids' => [$websiteId],
    ]
);
$salesRule->save();
