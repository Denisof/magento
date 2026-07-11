<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Slider;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Api\Data\SliderInterfaceFactory;
use MyCompany\BannerSlider\Api\SliderRepositoryInterface;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param SliderRepositoryInterface $sliderRepository
     * @param SliderInterfaceFactory $sliderFactory
     */
    public function __construct(
        Context $context,
        private readonly SliderRepositoryInterface $sliderRepository,
        private readonly SliderInterfaceFactory $sliderFactory
    ) {
        parent::__construct($context);
    }

    /**
     * @return Redirect
     */
    public function execute(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();

        $postData = $this->getRequest()->getPostValue();

        if (empty($postData)) {
            return $redirect->setPath('*/*/index');
        }

        $sliderId = isset($postData[SliderInterface::FIELD_ID])
            ? (int) $postData[SliderInterface::FIELD_ID]
            : 0;

        try {
            if ($sliderId) {
                $slider = $this->sliderRepository->getById($sliderId);
            } else {
                /** @var SliderInterface $slider */
                $slider = $this->sliderFactory->create();
            }

            $slider->setName((string) ($postData[SliderInterface::FIELD_NAME] ?? ''));
            $slider->setStatus((int) ($postData[SliderInterface::FIELD_STATUS] ?? SliderInterface::STATUS_DISABLED));

            $slider = $this->sliderRepository->save($slider);

            $this->messageManager->addSuccessMessage(__('The slider has been saved.'));

            if ($this->getRequest()->getParam('back')) {
                return $redirect->setPath('*/*/edit', [SliderInterface::FIELD_ID => $slider->getId()]);
            }

            return $redirect->setPath('*/*/index');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->messageManager->addExceptionMessage($e, __('Something went wrong while saving the slider.'));
        }

        if ($sliderId) {
            return $redirect->setPath('*/*/edit', [SliderInterface::FIELD_ID => $sliderId]);
        }

        return $redirect->setPath('*/*/new');
    }
}
