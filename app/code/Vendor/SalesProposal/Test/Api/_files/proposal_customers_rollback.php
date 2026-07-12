<?php

/**
 * Undo proposal_customers.php.
 *
 * The customers are looked up by email, never by id, so a rollback cannot delete a row that belongs to
 * the store rather than to the test. The token throttler is reset as well: a test that mints a customer
 * token leaves a counter behind, and a locked-out email would fail the next run for reasons that have
 * nothing to do with the code under test.
 */

declare(strict_types=1);

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Integration\Model\Oauth\Token\RequestThrottler;
use Magento\TestFramework\Helper\Bootstrap;

$objectManager = Bootstrap::getObjectManager();

/** @var Registry $registry */
$registry = $objectManager->get(Registry::class);
$registry->unregister('isSecureArea');
$registry->register('isSecureArea', true);

/** @var CustomerRepositoryInterface $customerRepository */
$customerRepository = $objectManager->get(CustomerRepositoryInterface::class);
/** @var RequestThrottler $throttler */
$throttler = $objectManager->create(RequestThrottler::class);

foreach (['proposal.owner@example.com', 'proposal.other@example.com'] as $email) {
    try {
        $customerRepository->delete($customerRepository->get($email));
    } catch (NoSuchEntityException $e) {
        // Already gone: the fixture never ran, or a previous rollback removed it. Nothing to undo.
    }

    $throttler->resetAuthenticationFailuresCount($email, RequestThrottler::USER_TYPE_CUSTOMER);
}

$registry->unregister('isSecureArea');
$registry->register('isSecureArea', false);
