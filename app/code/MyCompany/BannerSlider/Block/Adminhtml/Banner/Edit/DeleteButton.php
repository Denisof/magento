<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Block\Adminhtml\Banner\Edit;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class DeleteButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * Return the Delete button configuration, or an empty array for new records.
     *
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        $bannerId = $this->getBannerId();

        if ($bannerId === null) {
            return [];
        }

        $deleteUrl = $this->getUrl(
            '*/*/delete',
            [BannerInterface::FIELD_ID => $bannerId]
        );

        return [
            'label'          => __('Delete'),
            'class'          => 'delete',
            'on_click'       => sprintf(
                "deleteConfirm('%s', '%s')",
                __('Are you sure you want to delete this banner?'),
                $deleteUrl
            ),
            'sort_order'     => 20,
        ];
    }
}
