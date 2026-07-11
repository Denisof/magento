<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Block;

use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\View\Element\Template;
use Magento\Widget\Block\BlockInterface;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;
use MyCompany\BannerSlider\ViewModel\SliderViewModel;

class SliderBlock extends Template implements IdentityInterface, BlockInterface
{
    public function __construct(
        Template\Context $context,
        private readonly SliderViewModel $sliderViewModel,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getViewModel(): SliderViewModel
    {
        return $this->sliderViewModel;
    }

    /**
     * @return string[]
     */
    public function getIdentities(): array
    {
        $sliderId = (int) $this->getData('slider_id');

        if ($sliderId > 0) {
            return [SliderCacheTagProvider::CACHE_TAG_PREFIX . $sliderId];
        }

        return [];
    }
}
