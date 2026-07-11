<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\PageCache\Model\Cache\Type as PageCacheType;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;
class InvalidateCacheOnBannerDelete implements ObserverInterface
{
    /**
     * @param PageCacheType $pageCache
     * @param SliderCacheTagProvider $cacheTagProvider
     */
    public function __construct(
        private readonly PageCacheType $pageCache,
        private readonly SliderCacheTagProvider $cacheTagProvider
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $banner = $observer->getData('banner');
        if (!$banner instanceof BannerInterface) {
            return;
        }

        $sliderId = $banner->getSliderId();
        if ($sliderId <= 0) {
            return;
        }

        $tag = $this->cacheTagProvider->getTagForSlider($sliderId);
        $this->pageCache->clean('matchingTag', [$tag]);
    }
}
