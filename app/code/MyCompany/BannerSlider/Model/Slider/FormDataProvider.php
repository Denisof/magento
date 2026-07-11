<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Slider;

use Magento\Ui\DataProvider\AbstractDataProvider;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\CollectionFactory;

class FormDataProvider extends AbstractDataProvider
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $loadedData = [];

    /**
     * @param string $name
     * @param string $primaryFieldName
     * @param string $requestFieldName
     * @param CollectionFactory $collectionFactory
     * @param array $meta
     * @param array $data
     */
    public function __construct(
        string $name,
        string $primaryFieldName,
        string $requestFieldName,
        CollectionFactory $collectionFactory,
        array $meta = [],
        array $data = []
    ) {
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
        $this->collection = $collectionFactory->create();
    }

    /**
     * Return data for the form. Keyed by entity ID for existing records;
     * returns an empty array when no record is loaded (new slider).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getData(): array
    {
        if (!empty($this->loadedData)) {
            return $this->loadedData;
        }

        /** @var SliderInterface $slider */
        foreach ($this->collection->getItems() as $slider) {
            $sliderId = $slider->getId();

            if ($sliderId === null) {
                continue;
            }

            $this->loadedData[$sliderId] = [
                SliderInterface::FIELD_ID     => $sliderId,
                SliderInterface::FIELD_NAME   => $slider->getName(),
                SliderInterface::FIELD_STATUS => $slider->getStatus(),
            ];
        }

        return $this->loadedData;
    }
}
