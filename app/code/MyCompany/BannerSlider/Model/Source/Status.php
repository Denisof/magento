<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MyCompany\BannerSlider\Api\Data\SliderInterface;

class Status implements OptionSourceInterface
{
    /**
     * Return status options for the admin grid filter and column.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => SliderInterface::STATUS_ENABLED,  'label' => (string) __('Enabled')],
            ['value' => SliderInterface::STATUS_DISABLED, 'label' => (string) __('Disabled')],
        ];
    }
}
