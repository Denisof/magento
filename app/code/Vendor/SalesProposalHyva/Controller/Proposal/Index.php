<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Controller\Proposal;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

/**
 * Renders the customer "My Proposals" list page.
 *
 * Auth is enforced HERE, explicitly, not via the AccountInterface marker: core's Account plugin
 * returns null for a denied guest and relies on the deprecated AbstractAction::dispatch() to coalesce
 * that null into the response — a composition-style controller hands the null to Http::launch(),
 * which answers 500 where the guest should get the login page (proved by the bolt-013 integration
 * tests). Session::authenticate() is the same core call the plugin makes: it records the
 * return-after-login URL and prepares the redirect; the Redirect result returned alongside it keeps
 * this method's contract strict.
 *
 * GET-only and read-only; ownership scoping happens in the ViewModel from the session id.
 */
class Index implements HttpGetActionInterface
{
    /**
     * @param PageFactory $resultPageFactory
     * @param RedirectFactory $resultRedirectFactory
     * @param CustomerSession $customerSession
     */
    public function __construct(
        private readonly PageFactory $resultPageFactory,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CustomerSession $customerSession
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

        /** @var Page $page */
        $page = $this->resultPageFactory->create();
        $page->getConfig()->getTitle()->set((string) __('My Proposals'));

        return $page;
    }
}
