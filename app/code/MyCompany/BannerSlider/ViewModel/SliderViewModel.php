<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\ViewModel;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyCompany\BannerSlider\Api\BannerRepositoryInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class SliderViewModel implements ArgumentInterface
{
    /** @var array<int, BannerInterface[]> */
    private array $bannersCache = [];

    /**
     * @param BannerRepositoryInterface $bannerRepository
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly BannerRepositoryInterface $bannerRepository,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * @param int $sliderId
     * @return BannerInterface[]
     */
    public function getBanners(int $sliderId): array
    {
        if (isset($this->bannersCache[$sliderId])) {
            return $this->bannersCache[$sliderId];
        }

        try {
            $this->bannersCache[$sliderId] = $this->bannerRepository->getActiveBySlider($sliderId);
        } catch (NoSuchEntityException) {
            $this->bannersCache[$sliderId] = [];
        }

        return $this->bannersCache[$sliderId];
    }

    /**
     * @return int
     */
    public function getAutoPlayInterval(): int
    {
        $seconds = (int) $this->scopeConfig->getValue(
            'mycompany_bannerslider/general/autoplay_interval',
            ScopeInterface::SCOPE_STORE
        );

        return ($seconds > 0 ? $seconds : 5) * 1000;
    }

    /**
     * @return string
     */
    public function getMediaUrl(): string
    {
        try {
            return $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA)
                . 'mycompany/bannerslider/';
        } catch (NoSuchEntityException) {
            return '';
        }
    }
}
