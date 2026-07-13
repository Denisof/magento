<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Controller\Proposal;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Vendor\SalesProposalApi\Api\Exception\InvalidTransitionException;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;
use Vendor\SalesProposalApi\Api\Exception\ProposalStateConflictException;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;
use Vendor\SalesProposalApi\Api\ProposalManagementInterface;
use Vendor\SalesProposalApi\Api\ProposalQueryInterface;

/**
 * Accepts and activates one of the customer's own proposals from the storefront.
 *
 * Auth is enforced HERE, explicitly, not via the AccountInterface marker: core's Account plugin
 * returns null for a denied guest and relies on the deprecated AbstractAction::dispatch() to coalesce
 * that null into the response — a composition-style controller hands the null to Http::launch(),
 * which answers 500 where the guest should get the login page (proved by the bolt-013 integration
 * tests). Session::authenticate() is the same core call the plugin makes: it records the
 * return-after-login URL and prepares the redirect; the Redirect result returned alongside it keeps
 * this method's contract strict.
 *
 * The controller decides nothing itself. Ownership is one delegated line — ProposalQueryInterface::
 * getMine() reports a foreign or missing proposal identically as NoSuchEntityException, answered with
 * the standard 404 so this route is no more an existence oracle than the detail page. Activation is
 * one delegated line — ProposalManagementInterface::enable() owns terms acceptance, expiry, stock and
 * materialization (ADR-010: it resolves the actor itself; nothing identity-shaped is passed). CSRF is
 * never disabled: validateForCsrf() delegates to the core form-key validator and a failure
 * redirects back with an actionable message. Failures surface the service's own phrase verbatim —
 * messageManager + redirect back to the detail view for page requests, JSON {message, error_code} for
 * AJAX.
 */
class Enable implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Stable machine-readable code for a failure whose exception carries no code of its own.
     */
    private const DEFAULT_ERROR_CODE = 'operation_failed';

    /**
     * @param CustomerSession $customerSession
     * @param ProposalQueryInterface $proposalQuery
     * @param ProposalManagementInterface $proposalManagement
     * @param FormKeyValidator $formKeyValidator
     * @param MessageManagerInterface $messageManager
     * @param HttpRequest $request
     * @param RedirectFactory $resultRedirectFactory
     * @param ForwardFactory $resultForwardFactory
     * @param JsonFactory $resultJsonFactory
     */
    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly ProposalQueryInterface $proposalQuery,
        private readonly ProposalManagementInterface $proposalManagement,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly MessageManagerInterface $messageManager,
        private readonly HttpRequest $request,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly ForwardFactory $resultForwardFactory,
        private readonly JsonFactory $resultJsonFactory
    ) {
    }

    /**
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        if (!$this->customerSession->authenticate()) {
            /** @var Redirect $redirect */
            $redirect = $this->resultRedirectFactory->create();

            return $redirect->setPath('customer/account/login');
        }

        $proposalId = (int) $this->request->getParam('proposal_id');

        try {
            $this->proposalQuery->getMine((int) $this->customerSession->getCustomerId(), $proposalId);
            $this->proposalManagement->enable($proposalId, (bool) $this->request->getParam('accept_terms'));
        } catch (NoSuchEntityException) {
            /** @var Forward $forward */
            $forward = $this->resultForwardFactory->create();

            return $forward->forward('noroute');
        } catch (LocalizedException $exception) {
            return $this->errorResult($exception, $proposalId);
        }

        $this->messageManager->addSuccessMessage(
            (string) __('Your proposal is now your active cart. Review it below and proceed to checkout.')
        );

        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();

        return $redirect->setPath('checkout/cart');
    }

    /**
     * Refuse a request whose form key failed validation, redirecting back with an actionable message.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        $this->messageManager->addErrorMessage(
            (string) __('Your session has expired. Please open the proposal and try again.')
        );

        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setRefererOrBaseUrl();

        return new InvalidRequestException($redirect, [__('Invalid Form Key. Please refresh the page.')]);
    }

    /**
     * Validate the storefront form key; never disabled for this state-changing route.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $this->formKeyValidator->validate($request);
    }

    /**
     * Surface a domain refusal: the service's own message, page and AJAX alike, no state changed.
     *
     * @param LocalizedException $exception
     * @param int $proposalId
     * @return ResultInterface
     */
    private function errorResult(LocalizedException $exception, int $proposalId): ResultInterface
    {
        if ($this->request->isXmlHttpRequest()) {
            /** @var Json $json */
            $json = $this->resultJsonFactory->create();

            return $json->setData([
                'message' => $exception->getMessage(),
                'error_code' => $this->errorCode($exception),
            ]);
        }

        $this->messageManager->addErrorMessage($exception->getMessage());

        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();

        return $redirect->setPath('salesproposal/proposal/view', ['proposal_id' => $proposalId]);
    }

    /**
     * Map an exception to its stable machine-readable code for AJAX consumers.
     *
     * @param LocalizedException $exception
     * @return string
     */
    private function errorCode(LocalizedException $exception): string
    {
        return match (true) {
            $exception instanceof ProposalValidationException,
            $exception instanceof ProposalStateConflictException => $exception->getErrorCode(),
            $exception instanceof InvalidTransitionException => 'invalid_transition',
            $exception instanceof ProposalLockedException => 'proposal_locked',
            default => self::DEFAULT_ERROR_CODE,
        };
    }
}
