<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Model\AbstractExtensibleModel;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemRequestInterface;

/**
 * Carrier for the client-settable half of a proposal line item (ADR-004).
 *
 * No row_total and no proposal_id: both are derived server-side, and what is not on the contract
 * cannot be sent. Like the create request, this is a transient request object with no resource model.
 *
 * The numeric getters coerce defensively rather than throwing — a deserialized "abc" must reach the
 * validator as a rejected value with an error code, never as a TypeError rendered to a client as a
 * 500. The validator inspects the raw data, so a genuine 0 and a malformed value are still told apart.
 */
class ProposalItemRequest extends AbstractExtensibleModel implements ProposalItemRequestInterface
{
    /**
     * @inheritDoc
     */
    public function getSku(): string
    {
        $sku = $this->getData(self::SKU);

        return is_scalar($sku) ? (string)$sku : '';
    }

    /**
     * @inheritDoc
     */
    public function setSku(string $sku): ProposalItemRequestInterface
    {
        return $this->setData(self::SKU, $sku);
    }

    /**
     * @inheritDoc
     */
    public function getQty(): float
    {
        $qty = $this->getData(self::QTY);

        return is_numeric($qty) ? (float)$qty : 0.0;
    }

    /**
     * @inheritDoc
     */
    public function setQty(float $qty): ProposalItemRequestInterface
    {
        return $this->setData(self::QTY, $qty);
    }

    /**
     * @inheritDoc
     */
    public function getNegotiatedPrice(): float
    {
        $negotiatedPrice = $this->getData(self::NEGOTIATED_PRICE);

        return is_numeric($negotiatedPrice) ? (float)$negotiatedPrice : 0.0;
    }

    /**
     * @inheritDoc
     */
    public function setNegotiatedPrice(float $negotiatedPrice): ProposalItemRequestInterface
    {
        return $this->setData(self::NEGOTIATED_PRICE, $negotiatedPrice);
    }

    /**
     * @inheritDoc
     */
    public function getSortOrder(): int
    {
        $sortOrder = $this->getData(self::SORT_ORDER);

        return is_numeric($sortOrder) ? (int)$sortOrder : 0;
    }

    /**
     * @inheritDoc
     */
    public function setSortOrder(int $sortOrder): ProposalItemRequestInterface
    {
        return $this->setData(self::SORT_ORDER, $sortOrder);
    }

    /**
     * @inheritDoc
     */
    public function getExtensionAttributes(): ?ProposalItemRequestExtensionInterface
    {
        return $this->_getExtensionAttributes();
    }

    /**
     * @inheritDoc
     */
    public function setExtensionAttributes(
        ProposalItemRequestExtensionInterface $extensionAttributes
    ): ProposalItemRequestInterface {
        return $this->_setExtensionAttributes($extensionAttributes);
    }
}
