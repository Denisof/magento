<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Temporary harness probe: proves the integration framework boots and the module's tables exist.
 */
class BootstrapSmokeTest extends TestCase
{
    /**
     * The declarative schema of this module is applied to the integration test database.
     */
    public function testProposalTablesExist(): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        self::assertTrue($connection->isTableExists($resource->getTableName('sales_proposal')));
        self::assertTrue($connection->isTableExists($resource->getTableName('sales_proposal_item')));
    }
}
