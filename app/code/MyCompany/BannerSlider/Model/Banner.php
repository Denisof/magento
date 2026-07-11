<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model;

use Magento\Framework\Data\Collection\AbstractDb as AbstractDbCollection;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use MyCompany\BannerSlider\Api\Data\BannerInterface;
use MyCompany\BannerSlider\Model\ResourceModel\Banner as BannerResource;
use MyCompany\BannerSlider\Model\Service\SliderCacheTagProvider;

class Banner extends AbstractModel implements BannerInterface, IdentityInterface
{
    /**
     * @var string
     */
    protected $_eventPrefix = 'mycompany_bannerslider_banner';

    public function __construct(
        Context $context,
        Registry $registry,
        private readonly SliderCacheTagProvider $sliderCacheTagProvider,
        ?AbstractResource $resource = null,
        ?AbstractDbCollection $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $resource, $resourceCollection, $data);
    }

    protected function _construct(): void
    {
        $this->_init(BannerResource::class);
    }

    /**
     * @return string[]
     */
    public function getIdentities(): array
    {
        $sliderId = $this->getSliderId();

        if ($sliderId <= 0) {
            return [];
        }

        return [$this->sliderCacheTagProvider->getTagForSlider($sliderId)];
    }

    public function getId(): ?int
    {
        $value = $this->getData(BannerInterface::FIELD_ID);

        return $value !== null ? (int) $value : null;
    }

    public function setId($value): self
    {
        return $this->setData(BannerInterface::FIELD_ID, $value);
    }

    public function getSliderId(): int
    {
        return (int) $this->getData(BannerInterface::FIELD_SLIDER_ID);
    }

    public function setSliderId(int $sliderId): self
    {
        return $this->setData(BannerInterface::FIELD_SLIDER_ID, $sliderId);
    }

    public function getTitle(): string
    {
        return (string) $this->getData(BannerInterface::FIELD_TITLE);
    }

    public function setTitle(string $title): self
    {
        return $this->setData(BannerInterface::FIELD_TITLE, $title);
    }

    public function getSubtitle(): ?string
    {
        $value = $this->getData(BannerInterface::FIELD_SUBTITLE);

        return $value !== null ? (string) $value : null;
    }

    public function setSubtitle(?string $subtitle): self
    {
        return $this->setData(BannerInterface::FIELD_SUBTITLE, $subtitle);
    }

    public function getImage(): string
    {
        return (string) $this->getData(BannerInterface::FIELD_IMAGE);
    }

    public function setImage(string $image): self
    {
        return $this->setData(BannerInterface::FIELD_IMAGE, $image);
    }

    public function getLinkUrl(): ?string
    {
        $value = $this->getData(BannerInterface::FIELD_LINK_URL);

        return $value !== null ? (string) $value : null;
    }

    public function setLinkUrl(?string $linkUrl): self
    {
        return $this->setData(BannerInterface::FIELD_LINK_URL, $linkUrl);
    }

    public function getLinkTarget(): string
    {
        return (string) ($this->getData(BannerInterface::FIELD_LINK_TARGET) ?? BannerInterface::LINK_TARGET_SELF);
    }

    public function setLinkTarget(string $linkTarget): self
    {
        return $this->setData(BannerInterface::FIELD_LINK_TARGET, $linkTarget);
    }

    public function getAltText(): string
    {
        return (string) $this->getData(BannerInterface::FIELD_ALT_TEXT);
    }

    public function setAltText(string $altText): self
    {
        return $this->setData(BannerInterface::FIELD_ALT_TEXT, $altText);
    }

    public function getSortOrder(): int
    {
        return (int) ($this->getData(BannerInterface::FIELD_SORT_ORDER) ?? 0);
    }

    public function setSortOrder(int $sortOrder): self
    {
        return $this->setData(BannerInterface::FIELD_SORT_ORDER, $sortOrder);
    }

    public function getStatus(): int
    {
        return (int) ($this->getData(BannerInterface::FIELD_STATUS) ?? BannerInterface::STATUS_ENABLED);
    }

    public function setStatus(int $status): self
    {
        return $this->setData(BannerInterface::FIELD_STATUS, $status);
    }

    public function getCreatedAt(): ?string
    {
        $value = $this->getData(BannerInterface::FIELD_CREATED_AT);

        return $value !== null ? (string) $value : null;
    }

    public function setCreatedAt(string $createdAt): self
    {
        return $this->setData(BannerInterface::FIELD_CREATED_AT, $createdAt);
    }

    public function getUpdatedAt(): ?string
    {
        $value = $this->getData(BannerInterface::FIELD_UPDATED_AT);

        return $value !== null ? (string) $value : null;
    }

    public function setUpdatedAt(string $updatedAt): self
    {
        return $this->setData(BannerInterface::FIELD_UPDATED_AT, $updatedAt);
    }
}
