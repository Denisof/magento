<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure\Config;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The window lengths an admin may pick for the rate-limit counter, in seconds.
 *
 * Mirrors core's Quote PeriodSource: the period is a fixed vocabulary, not a free int, so a counter
 * cannot be given a nonsensical or accidentally huge reset interval.
 */
class PeriodSource implements OptionSourceInterface
{
    /**
     * @inheritDoc
     *
     * @return array<string, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            '60' => ['value' => '60', 'label' => __('Minute')],
            '3600' => ['value' => '3600', 'label' => __('Hour')],
            '86400' => ['value' => '86400', 'label' => __('Day')],
        ];
    }
}
