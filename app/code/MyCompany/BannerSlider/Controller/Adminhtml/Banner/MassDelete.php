<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Banner;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Ui\Component\MassAction\Filter;
use MyCompany\BannerSlider\Api\BannerRepositoryInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\CollectionFactory;

class MassDelete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param Filter $filter
     * @param CollectionFactory $collectionFactory
     * @param BannerRepositoryInterface $bannerRepository
     */
    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly BannerRepositoryInterface $bannerRepository
    ) {
        parent::__construct($context);
    }

    /**
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $collection = $this->filter->getCollection($this->collectionFactory->create());
        $count = 0;

        $errors = 0;
        foreach ($collection as $banner) {
            try {
                $this->bannerRepository->delete($banner);
                $count++;
            } catch (\Exception) {
                $errors++;
            }
        }

        if ($count) {
            $this->messageManager->addSuccessMessage(
                __('A total of %1 banner(s) have been deleted.', $count)
            );
        }
        if ($errors) {
            $this->messageManager->addErrorMessage(
                __('A total of %1 banner(s) could not be deleted.', $errors)
            );
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/');
    }
}
