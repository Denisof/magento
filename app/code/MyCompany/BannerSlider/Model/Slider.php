<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model;

use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Data\Collection\AbstractDb as AbstractDbCollection;
use Magento\Framework\Registry;
use MyCompany\BannerSlider\Api\Data\SliderInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Slider as SliderResource;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;

class Slider extends AbstractModel implements SliderInterface, IdentityInterface
{
    /**
     * @var string
     */
    protected $_eventPrefix = 'mycompany_bannerslider_slider';

    public function __construct(
        Context $context,
        Registry $registry,
        private readonly SliderCacheTagProvider $cacheTagProvider,
        ?AbstractResource $resource = null,
        ?AbstractDbCollection $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $resource, $resourceCollection, $data);
    }

    protected function _construct(): void
    {
        $this->_init(SliderResource::class);
    }

    /**
     * Returns FPC cache tags for this Slider entity.
     *
     * @return string[]
     */
    public function getIdentities(): array
    {
        $id = $this->getId();
        if ($id === null) {
            return [];
        }

        return [$this->cacheTagProvider->getTagForSlider($id)];
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        $value = $this->getData(self::FIELD_ID);
        return $value !== null ? (int) $value : null;
    }

    /**
     * @param mixed $value
     * @return self
     */
    public function setId($value): self
    {
        return $this->setData(self::FIELD_ID, $value);
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return (string) $this->getData(self::FIELD_NAME);
    }

    /**
     * @param string $name
     * @return self
     */
    public function setName(string $name): self
    {
        return $this->setData(self::FIELD_NAME, $name);
    }

    /**
     * @return int
     */
    public function getStatus(): int
    {
        return (int) $this->getData(self::FIELD_STATUS);
    }

    /**
     * @param int $status
     * @return self
     */
    public function setStatus(int $status): self
    {
        return $this->setData(self::FIELD_STATUS, $status);
    }

    /**
     * @return string|null
     */
    public function getCreatedAt(): ?string
    {
        $value = $this->getData(self::FIELD_CREATED_AT);
        return $value !== null ? (string) $value : null;
    }

    /**
     * @param string $createdAt
     * @return self
     */
    public function setCreatedAt(string $createdAt): self
    {
        return $this->setData(self::FIELD_CREATED_AT, $createdAt);
    }

    /**
     * @return string|null
     */
    public function getUpdatedAt(): ?string
    {
        $value = $this->getData(self::FIELD_UPDATED_AT);
        return $value !== null ? (string) $value : null;
    }

    /**
     * @param string $updatedAt
     * @return self
     */
    public function setUpdatedAt(string $updatedAt): self
    {
        return $this->setData(self::FIELD_UPDATED_AT, $updatedAt);
    }
}
