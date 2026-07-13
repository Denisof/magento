<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Integration\Controller\Proposal;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Message\MessageInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The enable POST travels the production dispatch — form-key (CSRF) validation, the explicit
 * authenticate() guard, the delegated ownership read — and, for the two tests where the outcome is the
 * point, the REAL activation service (bolt 009's materializer-backed enable(), shipped after this
 * suite's first draft). No double: ProposalManagementInterface is never replaced, so a regression in
 * the real service would fail here exactly as it would in production.
 *
 * @magentoAppArea frontend
 */
class EnableTest extends AbstractProposalControllerTestCase
{
    /**
     * A guest POST (even with a valid form key) is turned back to login before any service call.
     *
     * @return void
     */
    public function testGuestIsRedirectedToLogin(): void
    {
        $this->postEnable(['proposal_id' => '1', 'accept_terms' => '1']);

        $this->assertRedirect($this->stringContains('customer/account/login'));
    }

    /**
     * A POST whose form key does not validate is refused by CSRF validation: the service is never
     * reached — the proposal is still open afterward — and the customer gets an actionable error, not
     * a silent drop.
     *
     * (The test harness injects a VALID form key into any POST that carries none —
     * AbstractController::dispatch() — so the missing-form-key case is exercised by sending an
     * explicitly invalid one, which travels the identical validateForCsrf() refusal path.)
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testPostWithoutValidFormKeyIsRefusedBeforeTheService(): void
    {
        $proposalId = $this->createProposalFor(self::OWNER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->postEnable(['proposal_id' => (string) $proposalId, 'accept_terms' => '1'], false);

        self::assertTrue($this->getResponse()->isRedirect());
        $this->assertSessionMessages(self::logicalNot(self::isEmpty()), MessageInterface::TYPE_ERROR);
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->reloadStatus($proposalId));
    }

    /**
     * Another customer's proposal id answers 404 — indistinguishable from a missing one — and the
     * activation service is never consulted, so the foreign proposal is untouched.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @return void
     */
    public function testForeignProposalIsNotFound(): void
    {
        $foreignId = $this->createProposalFor(self::OTHER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->postEnable(['proposal_id' => (string) $foreignId, 'accept_terms' => '1']);

        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
        self::assertSame(ProposalInterface::STATUS_OPEN, $this->reloadStatus($foreignId));
    }

    /**
     * The happy path against the real service (bolt 009): the owner accepts the terms, the controller
     * delegates to the materializer-backed enable(), the proposal is really activated and linked to a
     * real quote, and the response redirects to the cart with a success message.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Vendor_SalesProposal::Test/Integration/_files/negotiated_product.php
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 0
     * @magentoDbIsolation enabled
     * @return void
     */
    public function testEnableActivatesTheProposalAndRedirectsToTheCart(): void
    {
        $proposalId = $this->createProposalFor(self::OWNER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->postEnable(['proposal_id' => (string) $proposalId, 'accept_terms' => '1']);

        $this->assertRedirect($this->stringContains('checkout/cart'));
        $this->assertSessionMessages(self::logicalNot(self::isEmpty()), MessageInterface::TYPE_SUCCESS);

        $proposal = $this->reload($proposalId);
        self::assertSame(ProposalInterface::STATUS_ACTIVATED, $proposal->getStatus());
        self::assertNotNull($proposal->getMaterializedQuoteId(), 'The proposal must link to a real quote.');
    }

    /**
     * The real terms gate (bolt 009): omitting accept_terms surfaces the service's own actionable
     * message and error code, redirects back to the proposal detail view, and changes nothing — no
     * timestamp, no status change, the materializer is never reached.
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDbIsolation enabled
     * @return void
     */
    public function testTermsNotAcceptedSurfacesAndRedirectsBackToTheDetailView(): void
    {
        $proposalId = $this->createProposalFor(self::OWNER_CUSTOMER_ID);

        $this->loginAs(self::OWNER_CUSTOMER_ID);
        $this->postEnable(['proposal_id' => (string) $proposalId]);

        $this->assertRedirect($this->stringContains('salesproposal/proposal/view'));
        $this->assertSessionMessages(
            self::containsEqual(
                'Enabling sales proposal &quot;' . $proposalId . '&quot; constitutes acceptance of its terms '
                . 'and conditions: accept_terms must be true.'
            ),
            MessageInterface::TYPE_ERROR
        );

        $proposal = $this->reload($proposalId);
        self::assertSame(ProposalInterface::STATUS_OPEN, $proposal->getStatus());
        self::assertNull($proposal->getMaterializedQuoteId());
    }

    /**
     * Reload a proposal from the repository, bypassing anything the request cycle may have cached.
     *
     * @param int $proposalId
     * @return ProposalInterface
     */
    private function reload(int $proposalId): ProposalInterface
    {
        return Bootstrap::getObjectManager()->create(ProposalRepositoryInterface::class)->get($proposalId);
    }

    /**
     * @param int $proposalId
     * @return string
     */
    private function reloadStatus(int $proposalId): string
    {
        return $this->reload($proposalId)->getStatus();
    }

    /**
     * Dispatch a POST to the enable route, with the real storefront form key or a broken one.
     *
     * @param array<string, string> $postData
     * @param bool $withFormKey False sends a deliberately invalid form key (the harness would
     *        silently inject a valid one into a POST that has none).
     * @return void
     */
    private function postEnable(array $postData, bool $withFormKey = true): void
    {
        $postData['form_key'] = $withFormKey
            ? Bootstrap::getObjectManager()->get(FormKey::class)->getFormKey()
            : 'invalid-form-key';

        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue($postData);
        $this->dispatch('salesproposal/proposal/enable');
    }
}
