<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\CollectionFactory;

class SliderSource implements OptionSourceInterface
{
    /**
     * @var array<int, array{value: int|string, label: string}>|null
     */
    private ?array $options = null;

    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * @return array<int, array{value: int|string, label: string}>
     */
    public function toOptionArray(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }

        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter(SliderInterface::FIELD_STATUS, SliderInterface::STATUS_ENABLED);

        $this->options = [['value' => '', 'label' => (string) __('-- Select Slider --')]];
        foreach ($collection as $slider) {
            $this->options[] = [
                'value' => (int) $slider->getId(),
                'label' => $slider->getName(),
            ];
        }

        return $this->options;
    }
}
