<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\Listing\Columns\Column;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class Thumbnail extends Column
{
    private const MEDIA_PATH = 'mycompany/bannerslider/';

    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param StoreManagerInterface $storeManager
     * @param array $components
     * @param array $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly StoreManagerInterface $storeManager,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * Prepend the media base URL to the image field so the grid can render a thumbnail.
     *
     * @param array $dataSource
     * @return array
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $mediaUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA)
            . self::MEDIA_PATH;

        $fieldName = $this->getData('name');

        foreach ($dataSource['data']['items'] as &$item) {
            if (isset($item[$fieldName]) && $item[$fieldName] !== '') {
                $item[$fieldName . '_src']      = $mediaUrl . $item[$fieldName];
                $item[$fieldName . '_alt']      = $item[BannerInterface::FIELD_ALT_TEXT] ?? '';
                $item[$fieldName . '_orig_src'] = $mediaUrl . $item[$fieldName];
            }
        }

        return $dataSource;
    }
}
