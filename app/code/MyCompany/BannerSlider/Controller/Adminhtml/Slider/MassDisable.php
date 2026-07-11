<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Slider;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Ui\Component\MassAction\Filter;
use MyCompany\BannerSlider\Api\SliderRepositoryInterface;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\CollectionFactory;

class MassDisable extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param Filter $filter
     * @param CollectionFactory $collectionFactory
     * @param SliderRepositoryInterface $sliderRepository
     */
    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly SliderRepositoryInterface $sliderRepository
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
        foreach ($collection as $slider) {
            try {
                $slider->setStatus(SliderInterface::STATUS_DISABLED);
                $this->sliderRepository->save($slider);
                $count++;
            } catch (\Exception) {
                $errors++;
            }
        }

        if ($count) {
            $this->messageManager->addSuccessMessage(
                __('A total of %1 slider(s) have been disabled.', $count)
            );
        }
        if ($errors) {
            $this->messageManager->addErrorMessage(
                __('A total of %1 slider(s) could not be updated.', $errors)
            );
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/');
    }
}
