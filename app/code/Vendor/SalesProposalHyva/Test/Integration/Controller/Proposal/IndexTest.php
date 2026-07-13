<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Integration\Controller\Proposal;

/**
 * The list page is behind login and scoped to the signed-in customer.
 *
 * @magentoAppArea frontend
 */
class IndexTest extends AbstractProposalControllerTestCase
{
    /**
     * A guest must be redirected to the login page by core's AccountInterface plugin, never shown the
     * list.
     *
     * @return void
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->dispatch('salesproposal/proposal/index');

        $this->assertRedirect($this->stringContains('customer/account/login'));
    }

    /**
     * A logged-in customer sees their own proposal and never another customer's.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testCustomerSeesOnlyOwnProposals(): void
    {
        $this->createProposalFor(self::OWNER_CUSTOMER_ID);
        $foreignId = $this->createProposalFor(self::OTHER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->dispatch('salesproposal/proposal/index');

        $body = $this->getResponse()->getBody();

        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertStringContainsString('Integration fixture proposal', $body);
        self::assertStringNotContainsString('proposal_id/' . $foreignId . '/', $body);
    }
}
