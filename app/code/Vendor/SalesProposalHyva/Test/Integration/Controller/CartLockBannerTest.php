<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Integration\Controller;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\TestFramework\Helper\Bootstrap;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalHyva\Test\Integration\Controller\Proposal\AbstractProposalControllerTestCase;

/**
 * The cart page renders the lock banner for a materialized proposal cart and stays untouched for a
 * regular cart — through the production layout, ViewModel and template, not a mock of them. The
 * lock state is derived from the session quote's linkage (CartLockStatus), exactly the rule the
 * server-side guard enforces.
 *
 * @magentoAppArea frontend
 */
class CartLockBannerTest extends AbstractProposalControllerTestCase
{
    /**
     * A cart whose quote is linked to an activated proposal renders the banner with the link back
     * to the proposal detail view.
     *
     * @magentoDataFixture Magento/Checkout/_files/quote_with_simple_product.php
     * @return void
     */
    public function testLockedCartRendersTheBannerLinkingToTheProposal(): void
    {
        $quoteId = $this->sessionQuoteId();
        $proposalId = $this->createProposalFor(
            self::OWNER_CUSTOMER_ID,
            ProposalInterface::STATUS_ACTIVATED,
            $quoteId
        );

        $this->dispatch('checkout/cart');

        $body = $this->getResponse()->getBody();

        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertStringContainsString('fixed by sales proposal', $body);
        self::assertStringContainsString('salesproposal/proposal/view/proposal_id/' . $proposalId, $body);
    }

    /**
     * A regular cart — same quote, no proposal linkage — renders no lock UI at all.
     *
     * @magentoDataFixture Magento/Checkout/_files/quote_with_simple_product.php
     * @return void
     */
    public function testRegularCartRendersNoLockUi(): void
    {
        $this->sessionQuoteId();

        $this->dispatch('checkout/cart');

        $body = $this->getResponse()->getBody();

        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertStringNotContainsString('fixed by sales proposal', $body);
    }

    /**
     * The minicart badge's data path is real: the salesproposal-lock customer section is registered
     * in the section pool and answers the lock payload for the linked quote over the production
     * section-load route (the FPC-cached header reads exactly this).
     *
     * @magentoDataFixture Magento/Checkout/_files/quote_with_simple_product.php
     * @return void
     */
    public function testProposalLockSectionAnswersTheBadgePayload(): void
    {
        $quoteId = $this->sessionQuoteId();
        $proposalId = $this->createProposalFor(
            self::OWNER_CUSTOMER_ID,
            ProposalInterface::STATUS_ACTIVATED,
            $quoteId
        );

        $this->dispatch('customer/section/load/?sections=salesproposal-lock');

        $payload = json_decode($this->getResponse()->getBody(), true);

        self::assertIsArray($payload);
        self::assertArrayHasKey('salesproposal-lock', $payload);
        self::assertTrue($payload['salesproposal-lock']['is_locked']);
        self::assertSame($proposalId, $payload['salesproposal-lock']['proposal_id']);
        self::assertStringContainsString(
            'salesproposal/proposal/view/proposal_id/' . $proposalId,
            (string) $payload['salesproposal-lock']['proposal_url']
        );
    }

    /**
     * The id of the quote the checkout session currently carries (set up by the cart fixture).
     *
     * @return int
     */
    private function sessionQuoteId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(CheckoutSession::class)->getQuote()->getId();
    }
}
