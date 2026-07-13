<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Integration\Controller\Proposal;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\TestCase\AbstractController;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterfaceFactory;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * Shared harness for the storefront proposal controller tests.
 *
 * Exercises the real request dispatch through Magento's front controller, so the assertions about
 * authentication (the AccountInterface plugin redirecting a guest) and ownership (a foreign id
 * answered as 404, never as a data leak) travel the production path, not a mock of it.
 *
 * ObjectManager use here is the integration-test bootstrap exception to the constructor-injection rule.
 */
abstract class AbstractProposalControllerTestCase extends AbstractController
{
    protected const OWNER_CUSTOMER_ID = 1;
    protected const OTHER_CUSTOMER_ID = 9999;

    /**
     * Log in as the given customer for the duration of the request.
     *
     * @param int $customerId
     * @return void
     */
    protected function loginAs(int $customerId): void
    {
        Bootstrap::getObjectManager()->get(CustomerSession::class)->loginById($customerId);
    }

    /**
     * Persist a proposal fixture owned by the given customer and return its id.
     *
     * @param int $customerId
     * @param string $status
     * @param int|null $materializedQuoteId Link the proposal to a quote (locked-cart scenarios).
     * @return int
     */
    protected function createProposalFor(
        int $customerId,
        string $status = ProposalInterface::STATUS_OPEN,
        ?int $materializedQuoteId = null
    ): int {
        $objectManager = Bootstrap::getObjectManager();

        /** @var ProposalInterface $proposal */
        $proposal = $objectManager->get(ProposalInterfaceFactory::class)->create();
        $proposal->setName('Integration fixture proposal');
        $proposal->setCustomerId($customerId);
        $proposal->setStoreId(1);
        $proposal->setStatus($status);
        $proposal->setCurrencyCode('USD');
        $proposal->setCreatedById(1);
        $proposal->setCreatedByType(ProposalInterface::CREATED_BY_TYPE_ADMIN);
        if ($materializedQuoteId !== null) {
            $proposal->setMaterializedQuoteId($materializedQuoteId);
        }

        /** @var ProposalItemInterface $item */
        $item = $objectManager->get(ProposalItemInterfaceFactory::class)->create();
        $item->setSku('sp-widget');
        $item->setQty(2.0);
        $item->setNegotiatedPrice(50.0);
        $item->setSortOrder(0);
        $proposal->setItems([$item]);

        $saved = $objectManager->create(ProposalRepositoryInterface::class)->save($proposal);

        return (int) $saved->getEntityId();
    }
}
