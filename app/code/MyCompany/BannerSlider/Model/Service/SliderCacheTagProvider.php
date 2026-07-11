<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Service;

class SliderCacheTagProvider
{
    public const CACHE_TAG_PREFIX = 'mycompany_bannerslider_';

    /**
     * Returns the FPC cache tag for the given Slider identifier.
     *
     * @param int $sliderId
     * @return string
     */
    public function getTagForSlider(int $sliderId): string
    {
        return self::CACHE_TAG_PREFIX . $sliderId;
    }
}
