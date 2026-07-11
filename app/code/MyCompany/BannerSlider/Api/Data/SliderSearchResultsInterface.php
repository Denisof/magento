<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

interface SliderSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return SliderInterface[]
     */
    public function getItems(): array;

    /**
     * @param SliderInterface[] $items
     * @return self
     */
    public function setItems(array $items): self;
}
