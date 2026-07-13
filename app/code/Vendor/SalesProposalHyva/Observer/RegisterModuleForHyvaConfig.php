<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Observer;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Filesystem\DirectoryList;

/**
 * Registers this module's directory with Hyvä's Tailwind merge configuration.
 *
 * Fires on hyva_config_generate_before: appends the module's own base-path-relative src entry to the
 * running config's `extensions` list, preserving any already present, so the theme build @source-scans
 * this module's .phtml templates. The event is dispatched only by the Hyvä theme module, so with Hyvä
 * absent the observer never runs and the domain/API are unaffected.
 */
class RegisterModuleForHyvaConfig implements ObserverInterface
{
    /**
     * @param ComponentRegistrar $componentRegistrar
     * @param DirectoryList $directoryList
     */
    public function __construct(
        private readonly ComponentRegistrar $componentRegistrar,
        private readonly DirectoryList $directoryList
    ) {
    }

    /**
     * Append this module's Tailwind source path to Hyvä's generate config.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $config = $observer->getData('config');
        $extensions = $config->hasData('extensions') ? $config->getData('extensions') : [];

        $path = $this->componentRegistrar->getPath(
            ComponentRegistrar::MODULE,
            'Vendor_SalesProposalHyva'
        );
        $root = $this->directoryList->getRoot() . '/';

        $extensions[] = [
            'src' => str_starts_with($path, $root) ? substr($path, strlen($root)) : $path,
        ];

        $config->setData('extensions', $extensions);
    }
}
