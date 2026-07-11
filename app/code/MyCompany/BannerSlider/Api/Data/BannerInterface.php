<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Api\Data;

interface BannerInterface
{
    public const TABLE_NAME        = 'mycompany_bannerslider_banner';
    public const FIELD_ID          = 'banner_id';
    public const FIELD_SLIDER_ID   = 'slider_id';
    public const FIELD_TITLE       = 'title';
    public const FIELD_SUBTITLE    = 'subtitle';
    public const FIELD_IMAGE       = 'image';
    public const FIELD_LINK_URL    = 'link_url';
    public const FIELD_LINK_TARGET = 'link_target';
    public const FIELD_ALT_TEXT    = 'alt_text';
    public const FIELD_SORT_ORDER  = 'sort_order';
    public const FIELD_STATUS      = 'status';
    public const FIELD_CREATED_AT  = 'created_at';
    public const FIELD_UPDATED_AT  = 'updated_at';
    public const STATUS_ENABLED    = 1;
    public const STATUS_DISABLED   = 0;
    public const LINK_TARGET_SELF  = '_self';
    public const LINK_TARGET_BLANK = '_blank';

    /**
     * @return int|null
     */
    public function getId(): ?int;

    /**
     * @param int $id
     * @return self
     */
    public function setId($id): self;

    /**
     * @return int
     */
    public function getSliderId(): int;

    /**
     * @param int $sliderId
     * @return self
     */
    public function setSliderId(int $sliderId): self;

    /**
     * @return string
     */
    public function getTitle(): string;

    /**
     * @param string $title
     * @return self
     */
    public function setTitle(string $title): self;

    /**
     * @return string|null
     */
    public function getSubtitle(): ?string;

    /**
     * @param string|null $subtitle
     * @return self
     */
    public function setSubtitle(?string $subtitle): self;

    /**
     * @return string
     */
    public function getImage(): string;

    /**
     * @param string $image
     * @return self
     */
    public function setImage(string $image): self;

    /**
     * @return string|null
     */
    public function getLinkUrl(): ?string;

    /**
     * @param string|null $linkUrl
     * @return self
     */
    public function setLinkUrl(?string $linkUrl): self;

    /**
     * @return string
     */
    public function getLinkTarget(): string;

    /**
     * @param string $linkTarget
     * @return self
     */
    public function setLinkTarget(string $linkTarget): self;

    /**
     * @return string
     */
    public function getAltText(): string;

    /**
     * @param string $altText
     * @return self
     */
    public function setAltText(string $altText): self;

    /**
     * @return int
     */
    public function getSortOrder(): int;

    /**
     * @param int $sortOrder
     * @return self
     */
    public function setSortOrder(int $sortOrder): self;

    /**
     * @return int
     */
    public function getStatus(): int;

    /**
     * @param int $status
     * @return self
     */
    public function setStatus(int $status): self;

    /**
     * @return string|null
     */
    public function getCreatedAt(): ?string;

    /**
     * @param string $createdAt
     * @return self
     */
    public function setCreatedAt(string $createdAt): self;

    /**
     * @return string|null
     */
    public function getUpdatedAt(): ?string;

    /**
     * @param string $updatedAt
     * @return self
     */
    public function setUpdatedAt(string $updatedAt): self;
}
