<?php

/**
 * "Free shipping on every order", live, site-wide, no coupon — the rule ADR-012 says must still
 * apply to a materialized quote.
 *
 * simple_free_shipping = FREE_SHIPPING_ITEM: the rule waives carriage on the items it matches, which
 * is how a merchant actually writes "free delivery this week". The discount amount is 0 on purpose —
 * this rule takes nothing off the negotiated prices, so if the cart's discount moves, the free
 * shipping rule is not the thing that moved it.
 */

declare(strict_types=1);

use Magento\Customer\Model\GroupManagement;
use Magento\OfflineShipping\Model\SalesRule\Rule as FreeShippingOption;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

$websiteId = $objectManager->get(StoreManagerInterface::class)->getWebsite()->getId();

/** @var Rule $salesRule */
$salesRule = $objectManager->create(Rule::class);
$salesRule->setData(
    [
        'name' => 'Free shipping on everything',
        'is_active' => 1,
        'customer_group_ids' => [GroupManagement::NOT_LOGGED_IN_ID],
        'coupon_type' => Rule::COUPON_TYPE_NO_COUPON,
        'simple_action' => 'by_percent',
        'discount_amount' => 0,
        'discount_step' => 0,
        'simple_free_shipping' => FreeShippingOption::FREE_SHIPPING_ITEM,
        'apply_to_shipping' => 0,
        'stop_rules_processing' => 0,
        'sort_order' => 0,
        'website_ids' => [$websiteId],
    ]
);
$salesRule->save();
