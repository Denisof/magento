<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Slider;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use MyCompany\BannerSlider\Api\SliderRepositoryInterface;

class Edit extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param SliderRepositoryInterface $sliderRepository
     * @param PageFactory $pageFactory
     */
    public function __construct(
        Context $context,
        private readonly SliderRepositoryInterface $sliderRepository,
        private readonly PageFactory $pageFactory
    ) {
        parent::__construct($context);
    }

    /**
     * Edit or create a Slider.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $sliderId = (int) $this->getRequest()->getParam('slider_id');

        if ($sliderId) {
            try {
                $slider = $this->sliderRepository->getById($sliderId);
                $title  = __('Edit Slider: %1', $slider->getName());
            } catch (NoSuchEntityException) {
                $this->messageManager->addErrorMessage(__('This slider no longer exists.'));

                /** @var Redirect $redirect */
                $redirect = $this->resultRedirectFactory->create();

                return $redirect->setPath('*/*/index');
            }
        } else {
            $title = __('New Slider');
        }

        $page = $this->pageFactory->create();
        $page->setActiveMenu('MyCompany_BannerSlider::slider_index');
        $page->getConfig()->getTitle()->prepend(__('Sliders'));
        $page->getConfig()->getTitle()->prepend($title);

        return $page;
    }
}
