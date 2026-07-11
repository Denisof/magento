<?php
declare(strict_types=1);

namespace MyCompany\BannerSlider\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterface;
use MyCompany\BannerSlider\Api\Data\BannerSearchResultsInterfaceFactory;
use MyCompany\BannerSlider\Api\SliderRepositoryInterface;
use MyCompany\BannerSlider\Model\Banner;
use MyCompany\BannerSlider\Model\BannerFactory;
use MyCompany\BannerSlider\Model\BannerRepository;
use MyCompany\BannerSlider\Model\ResourceModel\Banner as BannerResource;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\Collection;
use MyCompany\BannerSlider\Model\ResourceModel\Banner\CollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BannerRepositoryTest extends TestCase
{
    private BannerResource&MockObject $resource;
    private BannerFactory&MockObject $bannerFactory;
    private CollectionFactory&MockObject $collectionFactory;
    private BannerSearchResultsInterfaceFactory&MockObject $searchResultsFactory;
    private CollectionProcessorInterface&MockObject $collectionProcessor;
    private ManagerInterface&MockObject $eventManager;
    private SliderRepositoryInterface&MockObject $sliderRepository;
    private BannerRepository $repository;

    protected function setUp(): void
    {
        $this->resource = $this->getMockBuilder(BannerResource::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->bannerFactory = $this->getMockBuilder(BannerFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->collectionFactory = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->searchResultsFactory = $this->getMockBuilder(BannerSearchResultsInterfaceFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->sliderRepository = $this->createMock(SliderRepositoryInterface::class);

        $this->repository = new BannerRepository(
            $this->resource,
            $this->bannerFactory,
            $this->collectionFactory,
            $this->searchResultsFactory,
            $this->collectionProcessor,
            $this->eventManager,
            $this->sliderRepository
        );
    }

    public function testSavePersistsBanner(): void
    {
        // Arrange
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())->method('save')->with($banner);
        $this->eventManager->expects($this->exactly(2))->method('dispatch');

        // Act
        $result = $this->repository->save($banner);

        // Assert
        $this->assertSame($banner, $result);
    }

    public function testSaveThrowsCouldNotSaveExceptionOnError(): void
    {
        // Arrange
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->method('save')
            ->willThrowException(new \Exception('DB error'));

        // Assert
        $this->expectException(CouldNotSaveException::class);

        // Act
        $this->repository->save($banner);
    }

    public function testGetByIdReturnsBanner(): void
    {
        // Arrange
        $bannerId = 10;
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();
        $banner->method('getId')->willReturn($bannerId);

        $this->bannerFactory->method('create')->willReturn($banner);

        // Act
        $result = $this->repository->getById($bannerId);

        // Assert
        $this->assertSame($banner, $result);
    }

    public function testGetByIdThrowsNoSuchEntityException(): void
    {
        // Arrange
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();
        $banner->method('getId')->willReturn(null);

        $this->bannerFactory->method('create')->willReturn($banner);

        // Assert
        $this->expectException(NoSuchEntityException::class);

        // Act
        $this->repository->getById(999);
    }

    public function testGetListReturnsSearchResults(): void
    {
        // Arrange
        $searchCriteria = $this->createMock(SearchCriteriaInterface::class);
        $collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->getMock();
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);

        $this->collectionFactory->method('create')->willReturn($collection);

        $searchResults = $this->createMock(BannerSearchResultsInterface::class);
        $searchResults->expects($this->once())->method('setSearchCriteria')->with($searchCriteria);
        $searchResults->expects($this->once())->method('setItems')->with([]);
        $searchResults->expects($this->once())->method('setTotalCount')->with(0);

        $this->searchResultsFactory->method('create')->willReturn($searchResults);

        // Act
        $result = $this->repository->getList($searchCriteria);

        // Assert
        $this->assertSame($searchResults, $result);
    }

    public function testGetActiveBySliderReturnsEnabledBanners(): void
    {
        // Arrange
        $sliderId = 3;
        $banner1 = $this->createMock(BannerInterface::class);
        $banner2 = $this->createMock(BannerInterface::class);

        $this->sliderRepository->expects($this->once())
            ->method('getById')
            ->with($sliderId);

        $collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->getMock();
        $collection->expects($this->once())->method('addSliderFilter')->with($sliderId)->willReturn($collection);
        $collection->expects($this->once())->method('addActiveFilter')->willReturn($collection);
        $collection->expects($this->exactly(2))->method('setOrder')->willReturn($collection);
        $collection->method('getItems')->willReturn([$banner1, $banner2]);

        $this->collectionFactory->method('create')->willReturn($collection);

        // Act
        $result = $this->repository->getActiveBySlider($sliderId);

        // Assert
        $this->assertCount(2, $result);
        $this->assertSame($banner1, $result[0]);
    }

    public function testGetActiveBySliderThrowsWhenSliderNotFound(): void
    {
        // Arrange
        $this->sliderRepository->method('getById')
            ->willThrowException(new NoSuchEntityException(__('Slider not found')));

        // Assert
        $this->expectException(NoSuchEntityException::class);

        // Act
        $this->repository->getActiveBySlider(999);
    }

    public function testGetActiveBySliderReturnsEmptyArray(): void
    {
        // Arrange
        $sliderId = 1;
        $this->sliderRepository->expects($this->once())->method('getById')->with($sliderId);

        $collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->getMock();
        $collection->method('addSliderFilter')->willReturn($collection);
        $collection->method('addActiveFilter')->willReturn($collection);
        $collection->method('setOrder')->willReturn($collection);
        $collection->method('getItems')->willReturn([]);

        $this->collectionFactory->method('create')->willReturn($collection);

        // Act
        $result = $this->repository->getActiveBySlider($sliderId);

        // Assert
        $this->assertEmpty($result);
    }

    public function testDeleteRemovesBanner(): void
    {
        // Arrange
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())->method('delete')->with($banner);

        // Act
        $result = $this->repository->delete($banner);

        // Assert
        $this->assertTrue($result);
    }

    public function testDeleteThrowsCouldNotDeleteExceptionOnError(): void
    {
        // Arrange
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->method('delete')
            ->willThrowException(new \Exception('FK violation'));

        // Assert
        $this->expectException(CouldNotDeleteException::class);

        // Act
        $this->repository->delete($banner);
    }

    public function testDeleteByIdDelegatesToGetByIdAndDelete(): void
    {
        // Arrange
        $bannerId = 15;
        $banner = $this->getMockBuilder(Banner::class)
            ->disableOriginalConstructor()
            ->getMock();
        $banner->method('getId')->willReturn($bannerId);

        $this->bannerFactory->method('create')->willReturn($banner);
        $this->resource->expects($this->once())->method('delete')->with($banner);

        // Act
        $result = $this->repository->deleteById($bannerId);

        // Assert
        $this->assertTrue($result);
    }
}
