<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

interface BannerSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return BannerInterface[]
     */
    public function getItems(): array;

    /**
     * @param BannerInterface[] $items
     * @return self
     */
    public function setItems(array $items): self;
}
