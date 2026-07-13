<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Integration\Controller\Proposal;

/**
 * The detail page is behind login, renders an owned proposal, and answers a foreign or missing id with
 * an indistinguishable 404 (no existence oracle).
 *
 * @magentoAppArea frontend
 */
class ViewTest extends AbstractProposalControllerTestCase
{
    /**
     * A guest must be redirected to login before any proposal is loaded.
     *
     * @return void
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->dispatch('salesproposal/proposal/view/proposal_id/1');

        $this->assertRedirect($this->stringContains('customer/account/login'));
    }

    /**
     * The owner sees their own proposal detail, including the ADR-012 ex-tax/ex-shipping total label.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testOwnerSeesOwnProposalDetail(): void
    {
        $proposalId = $this->createProposalFor(self::OWNER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->dispatch('salesproposal/proposal/view/proposal_id/' . $proposalId);

        $body = $this->getResponse()->getBody();

        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertStringContainsString('Integration fixture proposal', $body);
        self::assertStringContainsString('excl. tax &amp; shipping', $body);
    }

    /**
     * Another customer's proposal id must yield a 404 for the logged-in customer, with no proposal data
     * in the body.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testForeignProposalIsNotFound(): void
    {
        $foreignId = $this->createProposalFor(self::OTHER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->dispatch('salesproposal/proposal/view/proposal_id/' . $foreignId);

        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
        self::assertStringNotContainsString('Integration fixture proposal', $this->getResponse()->getBody());
    }

    /**
     * A wholly non-existent id must be indistinguishable from a foreign one: also a 404.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testMissingProposalIsNotFound(): void
    {
        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->dispatch('salesproposal/proposal/view/proposal_id/424242');

        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
    }
}
