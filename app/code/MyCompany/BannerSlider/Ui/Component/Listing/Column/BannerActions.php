<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class BannerActions extends Column
{
    private const URL_PATH_EDIT = 'mycompany_bannerslider/banner/edit';

    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param UrlInterface $urlBuilder
     * @param Escaper $escaper
     * @param array $components
     * @param array $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * Prepare the Edit action URL for each row item.
     *
     * @param array $dataSource
     * @return array
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        foreach ($dataSource['data']['items'] as &$item) {
            if (!isset($item[BannerInterface::FIELD_ID])) {
                continue;
            }

            $title = $this->escaper->escapeHtml($item[BannerInterface::FIELD_TITLE] ?? '');
            $item[$this->getData('name')] = [
                'edit' => [
                    'href'  => $this->urlBuilder->getUrl(
                        self::URL_PATH_EDIT,
                        [BannerInterface::FIELD_ID => $item[BannerInterface::FIELD_ID]]
                    ),
                    'label' => __('Edit'),
                    'title' => __('Edit %1', $title),
                ],
            ];
        }

        return $dataSource;
    }
}
