<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\ResourceModel\Slider;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use MyCompany\BannerSlider\Model\Slider as SliderModel;
use MyCompany\BannerSlider\Model\ResourceModel\Slider as SliderResource;

class Collection extends AbstractCollection
{
    /**
     * @var string
     */
    protected $_idFieldName = 'slider_id';

    protected function _construct(): void
    {
        $this->_init(SliderModel::class, SliderResource::class);
    }
}
