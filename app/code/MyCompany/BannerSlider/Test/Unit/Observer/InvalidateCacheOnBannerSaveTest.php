<?php
declare(strict_types=1);

namespace MyCompany\BannerSlider\Test\Unit\Observer;

use Magento\Framework\Event\Observer;
use Magento\PageCache\Model\Cache\Type as PageCacheType;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;
use MyCompany\BannerSlider\Observer\InvalidateCacheOnBannerSave;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Cache;

class InvalidateCacheOnBannerSaveTest extends TestCase
{
    private PageCacheType&MockObject $pageCache;
    private SliderCacheTagProvider $cacheTagProvider;
    private InvalidateCacheOnBannerSave $observer;

    protected function setUp(): void
    {
        $this->pageCache = $this->getMockBuilder(PageCacheType::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->cacheTagProvider = new SliderCacheTagProvider();

        $this->observer = new InvalidateCacheOnBannerSave(
            $this->pageCache,
            $this->cacheTagProvider
        );
    }

    public function testExecuteInvalidatesParentSliderTag(): void
    {
        // Arrange
        $banner = $this->createMock(BannerInterface::class);
        $banner->method('getSliderId')->willReturn(3);

        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('banner')
            ->willReturn($banner);

        $this->pageCache->expects($this->once())
            ->method('clean')
            ->with(Zend_Cache::CLEANING_MODE_MATCHING_TAG, ['mycompany_bannerslider_3']);

        // Act
        $this->observer->execute($observerMock);
    }

    public function testExecuteSkipsWhenBannerIsNull(): void
    {
        // Arrange
        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('banner')
            ->willReturn(null);

        $this->pageCache->expects($this->never())->method('clean');

        // Act
        $this->observer->execute($observerMock);
    }

    public function testExecuteSkipsWhenSliderIdIsZero(): void
    {
        // Arrange
        $banner = $this->createMock(BannerInterface::class);
        $banner->method('getSliderId')->willReturn(0);

        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getData')
            ->with('banner')
            ->willReturn($banner);

        $this->pageCache->expects($this->never())->method('clean');

        // Act
        $this->observer->execute($observerMock);
    }
}
