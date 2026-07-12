<?php

/**
 * Two real customers: the owner of the proposals under test, and a second customer who must never see
 * them.
 *
 * Deliberately NOT Magento/Customer/_files/customer.php: that fixture pins entity_id to 1, and these
 * tests run against an installed store whose customer 1 already exists. Forcing the id would overwrite
 * a real row and then delete it on rollback. Ids are left to the database; the tests look the customers
 * up by email, so nothing depends on the value.
 */

declare(strict_types=1);

use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerRegistry;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var CustomerRegistry $customerRegistry */
$customerRegistry = $objectManager->get(CustomerRegistry::class);

$fixtures = [
    ['email' => 'proposal.owner@example.com', 'firstname' => 'Olive', 'lastname' => 'Owner'],
    ['email' => 'proposal.other@example.com', 'firstname' => 'Otto', 'lastname' => 'Other'],
];

foreach ($fixtures as $fixture) {
    /** @var Customer $customer */
    $customer = $objectManager->create(Customer::class);
    $customer->setWebsiteId(1)
        ->setEmail($fixture['email'])
        ->setPassword('Proposal123!')
        ->setGroupId(1)
        ->setStoreId(1)
        ->setIsActive(1)
        ->setFirstname($fixture['firstname'])
        ->setLastname($fixture['lastname']);

    $customer->isObjectNew(true);
    $customer->save();
    $customerRegistry->remove((int)$customer->getId());
}
