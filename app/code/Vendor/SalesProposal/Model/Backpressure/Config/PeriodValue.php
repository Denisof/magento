<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure\Config;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Rejects a saved period that is not one of the offered window lengths.
 *
 * Mirrors core's Quote PeriodValue: the source constrains the dropdown, this constrains the persisted
 * value so a hand-edited or imported config cannot smuggle in an invalid period.
 */
class PeriodValue extends Value
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param PeriodSource $source
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly PeriodSource $source,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @inheritDoc
     *
     * @throws LocalizedException
     */
    public function beforeSave(): self
    {
        if ($this->isValueChanged()) {
            $value = (string)$this->getValue();
            $availableValues = $this->source->toOptionArray();
            if (!array_key_exists($value, $availableValues)) {
                throw new LocalizedException(
                    __(
                        'Please select a valid rate limit period in seconds: %1',
                        implode(', ', array_keys($availableValues))
                    )
                );
            }
        }

        return $this;
    }
}
