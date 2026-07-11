<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\ResourceModel\Banner;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Model\Banner as BannerModel;
use MyCompany\BannerSlider\Model\ResourceModel\Banner as BannerResource;

class Collection extends AbstractCollection
{
    protected $_idFieldName = 'banner_id';

    protected function _construct(): void
    {
        $this->_init(BannerModel::class, BannerResource::class);
    }

    public function addSliderFilter(int $sliderId): self
    {
        return $this->addFieldToFilter(BannerInterface::FIELD_SLIDER_ID, $sliderId);
    }

    public function addActiveFilter(): self
    {
        return $this->addFieldToFilter(BannerInterface::FIELD_STATUS, BannerInterface::STATUS_ENABLED);
    }
}
