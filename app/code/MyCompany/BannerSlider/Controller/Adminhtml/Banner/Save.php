<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Controller\Adminhtml\Banner;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use MyCompany\BannerSlider\Api\BannerRepositoryInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterfaceFactory;
use MyCompany\BannerSlider\Model\Banner\ImageUploader;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MyCompany_BannerSlider::manage';

    /**
     * @param Context $context
     * @param BannerRepositoryInterface $bannerRepository
     * @param BannerInterfaceFactory $bannerFactory
     * @param ImageUploader $imageUploader
     */
    public function __construct(
        Context $context,
        private readonly BannerRepositoryInterface $bannerRepository,
        private readonly BannerInterfaceFactory $bannerFactory,
        private readonly ImageUploader $imageUploader
    ) {
        parent::__construct($context);
    }

    /**
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $data           = $this->getRequest()->getPostValue();

        if (empty($data)) {
            return $resultRedirect->setPath('*/*/');
        }

        $bannerId = isset($data[BannerInterface::FIELD_ID]) && $data[BannerInterface::FIELD_ID]
            ? (int) $data[BannerInterface::FIELD_ID]
            : null;

        try {
            $imageName = $this->resolveImageName($data);

            if ($bannerId !== null) {
                $banner = $this->bannerRepository->getById($bannerId);
            } else {
                $banner = $this->bannerFactory->create();
            }

            $banner->setSliderId((int) ($data[BannerInterface::FIELD_SLIDER_ID] ?? 0));
            $banner->setTitle((string) ($data[BannerInterface::FIELD_TITLE] ?? ''));
            $banner->setSubtitle(isset($data[BannerInterface::FIELD_SUBTITLE]) ? (string) $data[BannerInterface::FIELD_SUBTITLE] : null);
            $banner->setImage($imageName);
            $banner->setLinkUrl(isset($data[BannerInterface::FIELD_LINK_URL]) && $data[BannerInterface::FIELD_LINK_URL] !== ''
                ? (string) $data[BannerInterface::FIELD_LINK_URL]
                : null);
            $allowedTargets = [BannerInterface::LINK_TARGET_SELF, BannerInterface::LINK_TARGET_BLANK];
            $linkTarget = $data[BannerInterface::FIELD_LINK_TARGET] ?? BannerInterface::LINK_TARGET_SELF;
            $banner->setLinkTarget(in_array($linkTarget, $allowedTargets, true) ? $linkTarget : BannerInterface::LINK_TARGET_SELF);
            $banner->setAltText((string) ($data[BannerInterface::FIELD_ALT_TEXT] ?? ''));
            $banner->setSortOrder((int) ($data[BannerInterface::FIELD_SORT_ORDER] ?? 0));
            $banner->setStatus((int) ($data[BannerInterface::FIELD_STATUS] ?? BannerInterface::STATUS_ENABLED));

            $this->bannerRepository->save($banner);

            $this->messageManager->addSuccessMessage(__('The banner has been saved.'));

            if ($this->getRequest()->getParam('back')) {
                return $resultRedirect->setPath(
                    '*/*/edit',
                    [BannerInterface::FIELD_ID => $banner->getId()]
                );
            }

            return $resultRedirect->setPath('*/*/');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->messageManager->addExceptionMessage(
                $e,
                __('Something went wrong while saving the banner.')
            );
        }

        if ($bannerId !== null) {
            return $resultRedirect->setPath(
                '*/*/edit',
                [BannerInterface::FIELD_ID => $bannerId]
            );
        }

        return $resultRedirect->setPath('*/*/new');
    }

    /**
     * @param array<string, mixed> $data
     * @return string
     * @throws LocalizedException
     */
    private function resolveImageName(array $data): string
    {
        $imageData = $data[BannerInterface::FIELD_IMAGE] ?? [];

        if (empty($imageData) || !is_array($imageData) || !isset($imageData[0])) {
            return '';
        }

        $imageEntry = $imageData[0];
        $imageName  = basename((string) ($imageEntry['name'] ?? ''));

        if (!empty($imageEntry['tmp_name'])) {
            $imageName = $this->imageUploader->moveFileFromTmp($imageName);
        }

        return $imageName;
    }
}
