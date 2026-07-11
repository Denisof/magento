<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Banner;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\DataProvider\AbstractDataProvider;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\Collection;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\CollectionFactory;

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
     * @param StoreManagerInterface $storeManager
     * @param array $meta
     * @param array $data
     */
    public function __construct(
        string $name,
        string $primaryFieldName,
        string $requestFieldName,
        CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager,
        array $meta = [],
        array $data = []
    ) {
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
        $this->collection = $collectionFactory->create();
    }

    /**
     * Get form data for all banners in the collection.
     *
     * Converts the stored image filename into the UI component imageUploader
     * array format so the uploader widget can display the existing image.
     *
     * @return array<int, array<string, mixed>>
     * @throws NoSuchEntityException
     */
    public function getData(): array
    {
        if (!empty($this->loadedData)) {
            return $this->loadedData;
        }

        $mediaUrl = $this->storeManager
            ->getStore()
            ->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);

        /** @var \MyCompany\BannerSlider\Model\Banner $banner */
        foreach ($this->collection->getItems() as $banner) {
            $bannerData = $banner->getData();
            $bannerId   = (int) $banner->getId();

            $imageName = $bannerData[BannerInterface::FIELD_IMAGE] ?? '';

            if ($imageName !== '') {

                $bannerData[BannerInterface::FIELD_IMAGE] = [
                    [
                        'name' => $imageName,
                        'url'  => $mediaUrl . 'mycompany/bannerslider/' . $imageName,
                        'type' => 'image',
                    ],
                ];
            } else {
                $bannerData[BannerInterface::FIELD_IMAGE] = [];
            }

            $this->loadedData[$bannerId] = $bannerData;
        }

        return $this->loadedData;
    }
}
