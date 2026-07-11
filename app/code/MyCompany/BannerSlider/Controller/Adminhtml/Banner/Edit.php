<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Banner;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use MyCompany\BannerSlider\Api\BannerRepositoryInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class Edit extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param BannerRepositoryInterface $bannerRepository
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly BannerRepositoryInterface $bannerRepository
    ) {
        parent::__construct($context);
    }

    /**
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $bannerId = (int) $this->getRequest()->getParam(BannerInterface::FIELD_ID);
        $isNew    = ($bannerId === 0);

        if (!$isNew) {
            try {
                $this->bannerRepository->getById($bannerId);
            } catch (NoSuchEntityException) {
                $this->messageManager->addErrorMessage(__('This banner no longer exists.'));

                return $this->resultRedirectFactory->create()->setPath('*/*/');
            }
        }

        $page = $this->pageFactory->create();
        $page->setActiveMenu('MyCompany_BannerSlider::banner_index');

        $pageTitle = $isNew
            ? __('New Banner')
            : __('Edit Banner');

        $page->getConfig()->getTitle()->prepend($pageTitle);

        return $page;
    }
}
