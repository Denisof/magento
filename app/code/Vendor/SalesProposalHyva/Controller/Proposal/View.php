<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Controller\Proposal;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Vendor\SalesProposalHyva\ViewModel\ProposalView;

/**
 * Renders one of the customer's own proposals in detail.
 *
 * Auth is enforced HERE, explicitly, not via the AccountInterface marker: core's Account plugin
 * returns null for a denied guest and relies on the deprecated AbstractAction::dispatch() to coalesce
 * that null into the response — a composition-style controller hands the null to Http::launch(),
 * which answers 500 where the guest should get the login page (proved by the bolt-013 integration
 * tests). Session::authenticate() is the same core call the plugin makes: it records the
 * return-after-login URL and prepares the redirect; the Redirect result returned alongside it keeps
 * this method's contract strict.
 *
 * Ownership is enforced by the ViewModel, which loads the proposal for the session customer id only;
 * a missing or foreign id surfaces as NoSuchEntityException and is answered with the standard 404
 * (noroute) — the same response either way, so the page is not an existence oracle. GET-only,
 * read-only.
 */
class View implements HttpGetActionInterface
{
    /**
     * @param PageFactory $resultPageFactory
     * @param ForwardFactory $resultForwardFactory
     * @param RedirectFactory $resultRedirectFactory
     * @param CustomerSession $customerSession
     * @param ProposalView $proposalView
     */
    public function __construct(
        private readonly PageFactory $resultPageFactory,
        private readonly ForwardFactory $resultForwardFactory,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CustomerSession $customerSession,
        private readonly ProposalView $proposalView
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

        try {
            $proposal = $this->proposalView->getProposal();
        } catch (NoSuchEntityException) {
            /** @var Forward $forward */
            $forward = $this->resultForwardFactory->create();

            return $forward->forward('noroute');
        }

        /** @var Page $page */
        $page = $this->resultPageFactory->create();
        $page->getConfig()->getTitle()->set((string) $proposal->getName());

        return $page;
    }
}
