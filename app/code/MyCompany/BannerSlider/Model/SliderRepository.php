<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Api\Data\SliderSearchResultsInterface;
use MyCompany\BannerSlider\Api\Data\SliderSearchResultsInterfaceFactory;
use MyCompany\BannerSlider\Api\SliderRepositoryInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Slider as SliderResource;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\CollectionFactory;

class SliderRepository implements SliderRepositoryInterface
{
    /**
     * @param SliderResource $resource
     * @param SliderFactory $sliderFactory
     * @param CollectionFactory $collectionFactory
     * @param SliderSearchResultsInterfaceFactory $searchResultsFactory
     * @param CollectionProcessorInterface $collectionProcessor
     * @param EventManagerInterface $eventManager
     */
    public function __construct(
        private readonly SliderResource $resource,
        private readonly SliderFactory $sliderFactory,
        private readonly CollectionFactory $collectionFactory,
        private readonly SliderSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly CollectionProcessorInterface $collectionProcessor,
        private readonly EventManagerInterface $eventManager
    ) {
    }

    /**
     * @param SliderInterface $slider
     * @return SliderInterface
     * @throws CouldNotSaveException
     */
    public function save(SliderInterface $slider): SliderInterface
    {
        try {
            $this->eventManager->dispatch('mycompany_bannerslider_slider_save_before', ['slider' => $slider]);
            $this->resource->save($slider);
            $this->eventManager->dispatch('mycompany_bannerslider_slider_save_after', ['slider' => $slider]);
        } catch (\Exception $e) {
            throw new CouldNotSaveException(__('Could not save Slider: %1', $e->getMessage()), $e);
        }

        return $slider;
    }

    /**
     * @param int $sliderId
     * @return SliderInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $sliderId): SliderInterface
    {
        $slider = $this->sliderFactory->create();
        $this->resource->load($slider, $sliderId);

        if (!$slider->getId()) {
            throw new NoSuchEntityException(__('Slider with ID "%1" does not exist.', $sliderId));
        }

        return $slider;
    }

    /**
     * @param SearchCriteriaInterface $searchCriteria
     * @return SliderSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): SliderSearchResultsInterface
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
     * @param SliderInterface $slider
     * @return bool
     * @throws CouldNotDeleteException
     */
    public function delete(SliderInterface $slider): bool
    {
        try {
            $this->eventManager->dispatch('mycompany_bannerslider_slider_delete_before', ['slider' => $slider]);
            $this->resource->delete($slider);
        } catch (\Exception $e) {
            throw new CouldNotDeleteException(__('Could not delete Slider: %1', $e->getMessage()), $e);
        }

        return true;
    }

    /**
     * @param int $sliderId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotDeleteException
     */
    public function deleteById(int $sliderId): bool
    {
        return $this->delete($this->getById($sliderId));
    }
}
