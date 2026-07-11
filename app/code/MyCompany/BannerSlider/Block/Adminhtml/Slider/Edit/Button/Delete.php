<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Block\Adminhtml\Slider\Edit\Button;

use Magento\Backend\Block\Widget\Context;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class Delete implements ButtonProviderInterface
{
    /**
     * @param Context $context
     */
    public function __construct(
        private readonly Context $context
    ) {
    }

    /**
     * Return button configuration data. The button is hidden when creating a new slider.
     *
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        $sliderId = $this->getSliderId();

        if (!$sliderId) {
            return [];
        }

        $deleteUrl = $this->context->getUrlBuilder()->getUrl(
            'mycompany_bannerslider/slider/delete',
            ['slider_id' => $sliderId]
        );

        return [
            'label'          => __('Delete'),
            'class'          => 'delete',
            'on_click'       => sprintf(
                'deleteConfirm(\'%s\', \'%s\', {data: {}})',
                __('Are you sure you want to delete this slider?'),
                $deleteUrl
            ),
            'sort_order'     => 20,
        ];
    }

    /**
     * Return the current slider_id from the request, or 0 if not set.
     *
     * @return int
     */
    private function getSliderId(): int
    {
        return (int) $this->context->getRequest()->getParam('slider_id');
    }
}
