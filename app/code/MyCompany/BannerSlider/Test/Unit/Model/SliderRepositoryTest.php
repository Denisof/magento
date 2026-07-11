<?php
declare(strict_types=1);

namespace MyCompany\BannerSlider\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Api\Data\SliderSearchResultsInterface;
use MyCompany\BannerSlider\Api\Data\SliderSearchResultsInterfaceFactory;
use MyCompany\BannerSlider\Model\ResourceModel\Slider as SliderResource;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\Collection;
use MyCompany\BannerSlider\Model\ResourceModel\Slider\CollectionFactory;
use MyCompany\BannerSlider\Model\Slider;
use MyCompany\BannerSlider\Model\SliderFactory;
use MyCompany\BannerSlider\Model\SliderRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SliderRepositoryTest extends TestCase
{
    private SliderResource&MockObject $resource;
    private SliderFactory&MockObject $sliderFactory;
    private CollectionFactory&MockObject $collectionFactory;
    private SliderSearchResultsInterfaceFactory&MockObject $searchResultsFactory;
    private CollectionProcessorInterface&MockObject $collectionProcessor;
    private EventManagerInterface&MockObject $eventManager;
    private SliderRepository $repository;

    protected function setUp(): void
    {
        $this->resource = $this->getMockBuilder(SliderResource::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->sliderFactory = $this->getMockBuilder(SliderFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->collectionFactory = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->searchResultsFactory = $this->getMockBuilder(SliderSearchResultsInterfaceFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->collectionProcessor = $this->createMock(CollectionProcessorInterface::class);
        $this->eventManager = $this->createMock(EventManagerInterface::class);

        $this->repository = new SliderRepository(
            $this->resource,
            $this->sliderFactory,
            $this->collectionFactory,
            $this->searchResultsFactory,
            $this->collectionProcessor,
            $this->eventManager
        );
    }

    public function testSavePersistsSlider(): void
    {
        // Arrange
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())
            ->method('save')
            ->with($slider);
        $this->eventManager->expects($this->exactly(2))
            ->method('dispatch');

        // Act
        $result = $this->repository->save($slider);

        // Assert
        $this->assertSame($slider, $result);
    }

    public function testSaveThrowsCouldNotSaveExceptionOnError(): void
    {
        // Arrange
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())
            ->method('save')
            ->willThrowException(new \Exception('DB error'));

        // Assert
        $this->expectException(CouldNotSaveException::class);
        $this->expectExceptionMessage('Could not save Slider: DB error');

        // Act
        $this->repository->save($slider);
    }

    public function testGetByIdReturnsSlider(): void
    {
        // Arrange
        $sliderId = 5;
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();
        $slider->method('getId')->willReturn($sliderId);

        $this->sliderFactory->method('create')->willReturn($slider);
        $this->resource->expects($this->once())
            ->method('load')
            ->with($slider, $sliderId);

        // Act
        $result = $this->repository->getById($sliderId);

        // Assert
        $this->assertSame($slider, $result);
    }

    public function testGetByIdThrowsNoSuchEntityException(): void
    {
        // Arrange
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();
        $slider->method('getId')->willReturn(null);

        $this->sliderFactory->method('create')->willReturn($slider);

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

        $searchResults = $this->createMock(SliderSearchResultsInterface::class);
        $searchResults->expects($this->once())->method('setSearchCriteria')->with($searchCriteria);
        $searchResults->expects($this->once())->method('setItems')->with([]);
        $searchResults->expects($this->once())->method('setTotalCount')->with(0);

        $this->searchResultsFactory->method('create')->willReturn($searchResults);

        $this->collectionProcessor->expects($this->once())
            ->method('process')
            ->with($searchCriteria, $collection);

        // Act
        $result = $this->repository->getList($searchCriteria);

        // Assert
        $this->assertSame($searchResults, $result);
    }

    public function testDeleteRemovesSlider(): void
    {
        // Arrange
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())
            ->method('delete')
            ->with($slider);
        $this->eventManager->expects($this->once())
            ->method('dispatch')
            ->with('mycompany_bannerslider_slider_delete_before', ['slider' => $slider]);

        // Act
        $result = $this->repository->delete($slider);

        // Assert
        $this->assertTrue($result);
    }

    public function testDeleteThrowsCouldNotDeleteExceptionOnError(): void
    {
        // Arrange
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->resource->expects($this->once())
            ->method('delete')
            ->willThrowException(new \Exception('FK violation'));

        // Assert
        $this->expectException(CouldNotDeleteException::class);

        // Act
        $this->repository->delete($slider);
    }

    public function testDeleteByIdDelegatesToGetByIdAndDelete(): void
    {
        // Arrange
        $sliderId = 7;
        $slider = $this->getMockBuilder(Slider::class)
            ->disableOriginalConstructor()
            ->getMock();
        $slider->method('getId')->willReturn($sliderId);

        $this->sliderFactory->method('create')->willReturn($slider);
        $this->resource->expects($this->once())->method('delete')->with($slider);

        // Act
        $result = $this->repository->deleteById($sliderId);

        // Assert
        $this->assertTrue($result);
    }
}
