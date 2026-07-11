<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MyCompany\BannerSlider\Api\BannerRepositoryInterface;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterface;
use MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterfaceFactory;
use MyCompany\BannerSlider\Model\ResourceModel\Banner as BannerResource;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\CollectionFactory;

class BannerRepository implements BannerRepositoryInterface
{
    /**
     * @param BannerResource $resource
     * @param BannerFactory $bannerFactory
     * @param CollectionFactory $collectionFactory
     * @param BannerSearchResultsInterfaceFactory $searchResultsFactory
     * @param CollectionProcessorInterface $collectionProcessor
     * @param ManagerInterface $eventManager
     */
    public function __construct(
        private readonly BannerResource $resource,
        private readonly BannerFactory $bannerFactory,
        private readonly CollectionFactory $collectionFactory,
        private readonly BannerSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly CollectionProcessorInterface $collectionProcessor,
        private readonly ManagerInterface $eventManager
    ) {
    }

    /**
     * @param BannerInterface $banner
     * @return BannerInterface
     * @throws CouldNotSaveException
     */
    public function save(BannerInterface $banner): BannerInterface
    {
        try {
            $this->eventManager->dispatch('mycompany_bannerslider_banner_save_before', ['banner' => $banner]);
            $this->resource->save($banner);
            $this->eventManager->dispatch('mycompany_bannerslider_banner_save_after', ['banner' => $banner]);
        } catch (\Exception $e) {
            throw new CouldNotSaveException(__('Could not save Banner: %1', $e->getMessage()), $e);
        }

        return $banner;
    }

    /**
     * @param int $bannerId
     * @return BannerInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $bannerId): BannerInterface
    {
        $banner = $this->bannerFactory->create();
        $this->resource->load($banner, $bannerId);

        if (!$banner->getId()) {
            throw new NoSuchEntityException(__('Banner with ID "%1" does not exist.', $bannerId));
        }

        return $banner;
    }

    /**
     * @param SearchCriteriaInterface $searchCriteria
     * @return BannerSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): BannerSearchResultsInterface
    {
        $collection = $this->collectionFactory->create();
        $this->collectionProcessor->process($searchCriteria, $collection);

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems($collection->getItems());
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }

    /**
     * @param int $sliderId
     * @return BannerInterface[]
     * @throws NoSuchEntityException
     */
    public function getActiveBySlider(int $sliderId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addSliderFilter($sliderId);
        $collection->addActiveFilter();
        $collection->setOrder(BannerInterface::FIELD_SORT_ORDER, 'ASC');
        $collection->setOrder(BannerInterface::FIELD_ID, 'ASC');

        return $collection->getItems();
    }

    /**
     * @param BannerInterface $banner
     * @return bool
     * @throws CouldNotDeleteException
     */
    public function delete(BannerInterface $banner): bool
    {
        try {
            $this->eventManager->dispatch('mycompany_bannerslider_banner_delete_before', ['banner' => $banner]);
            $this->resource->delete($banner);
        } catch (\Exception $e) {
            throw new CouldNotDeleteException(__('Could not delete Banner: %1', $e->getMessage()), $e);
        }

        return true;
    }

    /**
     * @param int $bannerId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotDeleteException
     */
    public function deleteById(int $bannerId): bool
    {
        return $this->delete($this->getById($bannerId));
    }
}
