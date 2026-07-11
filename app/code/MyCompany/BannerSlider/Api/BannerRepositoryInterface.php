<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterface;

interface BannerRepositoryInterface
{
    /**
     * @param BannerInterface $banner
     * @return BannerInterface
     * @throws CouldNotSaveException
     */
    public function save(BannerInterface $banner): BannerInterface;

    /**
     * @param int $bannerId
     * @return BannerInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $bannerId): BannerInterface;

    /**
     * @param SearchCriteriaInterface $searchCriteria
     * @return BannerSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): BannerSearchResultsInterface;

    /**
     * Return all enabled Banners for a Slider, ordered by sort_order ASC, banner_id ASC.
     *
     * @param int $sliderId
     * @return BannerInterface[]
     * @throws NoSuchEntityException When no Slider with the given ID exists.
     */
    public function getActiveBySlider(int $sliderId): array;

    /**
     * @param BannerInterface $banner
     * @return bool
     * @throws CouldNotDeleteException
     */
    public function delete(BannerInterface $banner): bool;

    /**
     * @param int $bannerId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotDeleteException
     */
    public function deleteById(int $bannerId): bool;
}
