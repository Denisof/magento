<?php
declare(strict_types=1);

namespace MyCompany\BannerSlider\Test\Unit\Observer;

use Magento\Framework\Event\Observer;
use Magento\PageCache\Model\Cache\Type as PageCacheType;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;
use MyCompany\BannerSlider\Observer\InvalidateCacheOnSliderSave;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Cache;

class InvalidateCacheOnSliderSaveTest extends TestCase
{
    private PageCacheType&MockObject $pageCache;
    private SliderCacheTagProvider $cacheTagProvider;
    private InvalidateCacheOnSliderSave $observer;

    protected function setUp(): void
    {
        $this->pageCache = $this->getMockBuilder(PageCacheType::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->cacheTagProvider = new SliderCacheTagProvider();

        $this->observer = new InvalidateCacheOnSliderSave(
            $this->pageCache,
            $this->cacheTagProvider
        );
    }

    public function testExecuteInvalidatesTagForSlider(): void
    {
        // Arrange
        $sliderId = 5;
        $slider = $this->createMock(SliderInterface::class);
        $slider->method('getId')->willReturn($sliderId);

        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('slider')
            ->willReturn($slider);

        $this->pageCache->expects($this->once())
            ->method('clean')
            ->with(Zend_Cache::CLEANING_MODE_MATCHING_TAG, ['mycompany_bannerslider_5']);

        // Act
        $this->observer->execute($observerMock);
    }

    public function testExecuteSkipsWhenSliderIsNull(): void
    {
        // Arrange
        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('slider')
            ->willReturn(null);

        $this->pageCache->expects($this->never())->method('clean');

        // Act
        $this->observer->execute($observerMock);
    }

    public function testExecuteSkipsWhenSliderIdIsNull(): void
    {
        // Arrange
        $slider = $this->createMock(SliderInterface::class);
        $slider->method('getId')->willReturn(null);

        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('slider')
            ->willReturn($slider);

        $this->pageCache->expects($this->never())->method('clean');

        // Act
        $this->observer->execute($observerMock);
    }
}
