<?php

/**
 * The 10%-off-everything rule again, but for EVERY customer group.
 *
 * The bolt-006 fixture targets NOT_LOGGED_IN only, which is exactly right for the guest carts the
 * totals harness builds — and exactly wrong for the materializer tests, whose quotes belong to a real
 * logged-in customer (group General). A rule that never applied to the ordinary control cart would
 * make "the locked cart was not discounted" vacuously true. This one names every shipped group, so
 * the control assertion — the rule bites an ordinary cart of the SAME customer — can be made first.
 */

declare(strict_types=1);

use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

$websiteId = $objectManager->get(StoreManagerInterface::class)->getWebsite()->getId();

/** @var Rule $salesRule */
$salesRule = $objectManager->create(Rule::class);
$salesRule->setData(
    [
        'name' => '10% off everything, every group',
        'is_active' => 1,
        'customer_group_ids' => [0, 1, 2, 3],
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
