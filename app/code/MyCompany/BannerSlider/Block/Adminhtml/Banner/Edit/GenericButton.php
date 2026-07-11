<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Block\Adminhtml\Banner\Edit;

use Magento\Backend\Block\Widget\Context;
use MyCompany\BannerSlider\Api\Data\BannerInterface;

class GenericButton
{
    /**
     * @param Context $context
     */
    public function __construct(
        private readonly Context $context
    ) {
    }

    /**
     * Return the current banner ID from the request, or null for new records.
     *
     * @return int|null
     */
    public function getBannerId(): ?int
    {
        $id = (int) $this->context->getRequest()->getParam(BannerInterface::FIELD_ID);

        return $id > 0 ? $id : null;
    }

    /**
     * Generate a URL for an admin route.
     *
     * @param string $route
     * @param array<string, mixed> $params
     * @return string
     */
    public function getUrl(string $route = '', array $params = []): string
    {
        return $this->context->getUrlBuilder()->getUrl($route, $params);
    }
}
