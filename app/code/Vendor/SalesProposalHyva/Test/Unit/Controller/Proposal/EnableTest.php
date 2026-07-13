<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\Controller\Proposal;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;
use Vendor\SalesProposalHyva\Controller\Proposal\Enable;

/**
 * The enable controller decides nothing itself: a guest is turned back before any lookup, ownership
 * is one delegated getMine() line whose refusal answers as the standard 404 (no existence oracle),
 * activation is one delegated enable() line, and every domain refusal surfaces the service's own
 * message — messageManager + redirect back to the detail view for a page request, JSON
 * {message, error_code} for AJAX. CSRF is never disabled: the form-key validator is the CSRF answer.
 */
class EnableTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const PROPOSAL_ID = 7;

    private CustomerSession&MockObject $customerSession;

    private ProposalQueryInterface&MockObject $proposalQuery;

    private ProposalManagementInterface&MockObject $proposalManagement;

    private FormKeyValidator&MockObject $formKeyValidator;

    private MessageManagerInterface&MockObject $messageManager;

    private HttpRequest&MockObject $request;

    private Redirect&MockObject $redirect;

    private Forward&MockObject $forward;

    private Json&MockObject $json;

    private Enable $controller;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->proposalQuery = $this->createMock(ProposalQueryInterface::class);
        $this->proposalManagement = $this->createMock(ProposalManagementInterface::class);
        $this->formKeyValidator = $this->createMock(FormKeyValidator::class);
        $this->messageManager = $this->createMock(MessageManagerInterface::class);
        $this->request = $this->createMock(HttpRequest::class);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $this->redirect->method('setRefererOrBaseUrl')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $this->forward = $this->createMock(Forward::class);
        $this->forward->method('forward')->willReturnSelf();
        $forwardFactory = $this->createMock(ForwardFactory::class);
        $forwardFactory->method('create')->willReturn($this->forward);

        $this->json = $this->createMock(Json::class);
        $this->json->method('setData')->willReturnSelf();
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($this->json);

        $this->controller = new Enable(
            $this->customerSession,
            $this->proposalQuery,
            $this->proposalManagement,
            $this->formKeyValidator,
            $this->messageManager,
            $this->request,
            $redirectFactory,
            $forwardFactory,
            $jsonFactory
        );
    }

    /**
     * @return void
     */
    public function testGuestIsRedirectedToLoginWithoutAnyServiceCall(): void
    {
        $this->customerSession->method('authenticate')->willReturn(false);

        $this->proposalQuery->expects(self::never())->method('getMine');
        $this->proposalManagement->expects(self::never())->method('enable');
        $this->redirect->expects(self::once())->method('setPath')->with('customer/account/login');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testForeignOrMissingProposalAnswersNorouteAndNeverEnables(): void
    {
        $this->primeAuthenticatedPost();
        $this->proposalQuery->method('getMine')
            ->with(self::CUSTOMER_ID, self::PROPOSAL_ID)
            ->willThrowException(new NoSuchEntityException(__('nope')));

        $this->proposalManagement->expects(self::never())->method('enable');
        $this->forward->expects(self::once())->method('forward')->with('noroute');

        self::assertSame($this->forward, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testHappyPathDelegatesToEnableAndRedirectsToTheCart(): void
    {
        $this->primeAuthenticatedPost();
        $this->primeOwnedProposal();

        $this->proposalManagement->expects(self::once())
            ->method('enable')
            ->with(self::PROPOSAL_ID, true)
            ->willReturn($this->createMock(ProposalInterface::class));
        $this->messageManager->expects(self::once())->method('addSuccessMessage');
        $this->redirect->expects(self::once())->method('setPath')->with('checkout/cart');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testDomainRefusalOnAPageRequestSurfacesTheMessageAndRedirectsBackToTheDetail(): void
    {
        $this->primeAuthenticatedPost();
        $this->primeOwnedProposal();
        $this->request->method('isXmlHttpRequest')->willReturn(false);

        $this->proposalManagement->method('enable')->willThrowException(
            new ProposalValidationException(__('You must accept the terms.'), 'terms_not_accepted')
        );

        $this->messageManager->expects(self::once())
            ->method('addErrorMessage')
            ->with('You must accept the terms.');
        $this->redirect->expects(self::once())
            ->method('setPath')
            ->with('salesproposal/proposal/view', ['proposal_id' => self::PROPOSAL_ID]);

        self::assertSame($this->redirect, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testTheSameRefusalOnAjaxAnswersJsonWithTheMachineReadableErrorCode(): void
    {
        $this->primeAuthenticatedPost();
        $this->primeOwnedProposal();
        $this->request->method('isXmlHttpRequest')->willReturn(true);

        $this->proposalManagement->method('enable')->willThrowException(
            new ProposalValidationException(__('You must accept the terms.'), 'terms_not_accepted')
        );

        $this->messageManager->expects(self::never())->method('addErrorMessage');
        $this->json->expects(self::once())->method('setData')->with([
            'message' => 'You must accept the terms.',
            'error_code' => 'terms_not_accepted',
        ]);

        self::assertSame($this->json, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testAnExceptionWithoutItsOwnCodeFallsBackToAStableOne(): void
    {
        $this->primeAuthenticatedPost();
        $this->primeOwnedProposal();
        $this->request->method('isXmlHttpRequest')->willReturn(true);

        $this->proposalManagement->method('enable')->willThrowException(
            new InvalidTransitionException(__('The proposal is not open.'))
        );

        $this->json->expects(self::once())->method('setData')->with([
            'message' => 'The proposal is not open.',
            'error_code' => 'invalid_transition',
        ]);

        self::assertSame($this->json, $this->controller->execute());
    }

    /**
     * @return void
     */
    public function testCsrfValidationDelegatesToTheFormKeyValidator(): void
    {
        $this->formKeyValidator->expects(self::exactly(2))
            ->method('validate')
            ->with($this->request)
            ->willReturnOnConsecutiveCalls(true, false);

        self::assertTrue($this->controller->validateForCsrf($this->request));
        self::assertFalse($this->controller->validateForCsrf($this->request));
    }

    /**
     * @return void
     */
    public function testCsrfFailureRedirectsBackWithAnActionableMessage(): void
    {
        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->redirect->expects(self::once())->method('setRefererOrBaseUrl');

        $exception = $this->controller->createCsrfValidationException($this->request);

        self::assertInstanceOf(InvalidRequestException::class, $exception);
        self::assertSame($this->redirect, $exception->getReplaceResult());
    }

    /**
     * Authenticated customer POSTing proposal_id + accept_terms.
     *
     * @return void
     */
    private function primeAuthenticatedPost(): void
    {
        $this->customerSession->method('authenticate')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key) => [
                'proposal_id' => (string) self::PROPOSAL_ID,
                'accept_terms' => '1',
            ][$key] ?? null
        );
    }

    /**
     * The ownership read succeeds: getMine() answers the owned proposal.
     *
     * @return void
     */
    private function primeOwnedProposal(): void
    {
        $this->proposalQuery->method('getMine')
            ->with(self::CUSTOMER_ID, self::PROPOSAL_ID)
            ->willReturn($this->createMock(ProposalInterface::class));
    }
}
