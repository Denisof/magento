<?php
declare(strict_types=1);

namespace MyCompany\BannerSlider\Test\Unit\Model\Service;

use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;
use PHPUnit\Framework\TestCase;

class SliderCacheTagProviderTest extends TestCase
{
    private SliderCacheTagProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new SliderCacheTagProvider();
    }

    public function testGetTagForSliderReturnsCorrectFormat(): void
    {
        // Act
        $result = $this->provider->getTagForSlider(3);

        // Assert
        $this->assertSame('mycompany_bannerslider_3', $result);
    }

    public function testGetTagForSliderUsesPrefix(): void
    {
        // Act
        $result = $this->provider->getTagForSlider(42);

        // Assert
        $this->assertStringStartsWith('mycompany_bannerslider_', $result);
        $this->assertSame('mycompany_bannerslider_42', $result);
    }
}
