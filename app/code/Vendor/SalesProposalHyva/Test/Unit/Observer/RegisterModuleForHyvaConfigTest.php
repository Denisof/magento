<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\Observer;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem\DirectoryList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalHyva\Observer\RegisterModuleForHyvaConfig;

/**
 * The observer must contribute exactly one base-path-relative src entry and never drop entries other
 * modules have already added to the Hyvä generate config.
 */
class RegisterModuleForHyvaConfigTest extends TestCase
{
    private const MODULE_PATH = '/var/www/html/app/code/Vendor/SalesProposalHyva';

    private ComponentRegistrar&MockObject $componentRegistrar;

    private RegisterModuleForHyvaConfig $observer;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->componentRegistrar = $this->createMock(ComponentRegistrar::class);
        $this->componentRegistrar
            ->method('getPath')
            ->with(ComponentRegistrar::MODULE, 'Vendor_SalesProposalHyva')
            ->willReturn(self::MODULE_PATH);

        $directoryList = $this->createMock(DirectoryList::class);
        $directoryList->method('getRoot')->willReturn('/var/www/html');

        $this->observer = new RegisterModuleForHyvaConfig($this->componentRegistrar, $directoryList);
    }

    /**
     * @return void
     */
    public function testAppendsRelativeSrcPathToAnEmptyConfig(): void
    {
        $config = new DataObject();

        $this->observer->execute($this->makeEvent($config));

        self::assertSame(
            [['src' => 'app/code/Vendor/SalesProposalHyva']],
            $config->getData('extensions')
        );
    }

    /**
     * @return void
     */
    public function testPreservesExistingExtensions(): void
    {
        $config = new DataObject(['extensions' => [['src' => 'app/code/Other/Module']]]);

        $this->observer->execute($this->makeEvent($config));

        self::assertSame(
            [
                ['src' => 'app/code/Other/Module'],
                ['src' => 'app/code/Vendor/SalesProposalHyva'],
            ],
            $config->getData('extensions')
        );
    }

    /**
     * @param DataObject $config
     * @return Observer
     */
    private function makeEvent(DataObject $config): Observer
    {
        $event = new Observer();
        $event->setData('config', $config);

        return $event;
    }
}
