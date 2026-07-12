<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Integration\Model;

use Vendor\SalesProposal\Test\Integration\Support\ManagementIntegrationTestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;

/**
 * Temporary probe.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/customer.php
 */
class ScratchProbeTest extends ManagementIntegrationTestCase
{
    /**
     * Probe.
     */
    public function testProbe(): void
    {
        $request = $this->createRequest(
            [
                ProposalCreateRequestInterface::CUSTOMER_ID => $this->customerIdOf(),
                ProposalCreateRequestInterface::STORE_ID => 1,
            ],
            [['label' => 'Rush handling', 'amount' => 10.0, 'taxClassId' => 987654]]
        );

        fwrite(STDERR, "\nPROBE fee count=" . count($request->getFees()) . "\n");
        foreach ($request->getFees() as $fee) {
            fwrite(STDERR, sprintf(
                "PROBE fee class=%s label=%s amount=%s taxClassId=%s\n",
                get_class($fee),
                $fee->getLabel(),
                var_export($fee->getAmount(), true),
                var_export($fee->getTaxClassId(), true)
            ));
        }

        try {
            $proposal = $this->management()->create($request);
            fwrite(STDERR, "PROBE create() SUCCEEDED id=" . $proposal->getEntityId() . "\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, sprintf("PROBE create() threw %s: %s\n", get_class($e), $e->getMessage()));
        }

        self::assertTrue(true);
    }
}
