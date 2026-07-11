<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Model\AbstractExtensibleModel;
use Vendor\SalesProposal\Model\ResourceModel\ProposalItem as ProposalItemResource;
use Vendor\SalesProposalApi\Api\Data\ProposalItemExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalItemInterface;

/**
 * Sales proposal line item model.
 *
 * An item is an aggregate member: it is loaded, saved and deleted only through the proposal
 * repository, never on its own. row_total is derived and is recomputed on every write by the
 * repository — a caller-supplied value is overwritten, never trusted (ADR-004).
 */
class ProposalItem extends AbstractExtensibleModel implements ProposalItemInterface
{
    /**
     * Bind the model to its resource.
     *
     * _construct is the framework's initialization hook; the underscore is Magento's, not ours.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     */
    protected function _construct(): void
    {
        $this->_init(ProposalItemResource::class);
    }

    /**
     * @inheritDoc
     */
    public function getItemId(): ?int
    {
        $itemId = $this->getData(self::ITEM_ID);

        return $itemId === null ? null : (int)$itemId;
    }

    /**
     * @inheritDoc
     */
    public function setItemId(?int $itemId): ProposalItemInterface
    {
        return $this->setData(self::ITEM_ID, $itemId);
    }

    /**
     * @inheritDoc
     */
    public function getProposalId(): int
    {
        return (int)$this->getData(self::PROPOSAL_ID);
    }

    /**
     * @inheritDoc
     */
    public function setProposalId(int $proposalId): ProposalItemInterface
    {
        return $this->setData(self::PROPOSAL_ID, $proposalId);
    }

    /**
     * @inheritDoc
     */
    public function getSku(): string
    {
        return (string)$this->getData(self::SKU);
    }

    /**
     * @inheritDoc
     */
    public function setSku(string $sku): ProposalItemInterface
    {
        return $this->setData(self::SKU, $sku);
    }

    /**
     * @inheritDoc
     */
    public function getQty(): float
    {
        return (float)$this->getData(self::QTY);
    }

    /**
     * @inheritDoc
     */
    public function setQty(float $qty): ProposalItemInterface
    {
        return $this->setData(self::QTY, $qty);
    }

    /**
     * @inheritDoc
     */
    public function getNegotiatedPrice(): float
    {
        return (float)$this->getData(self::NEGOTIATED_PRICE);
    }

    /**
     * @inheritDoc
     */
    public function setNegotiatedPrice(float $negotiatedPrice): ProposalItemInterface
    {
        return $this->setData(self::NEGOTIATED_PRICE, $negotiatedPrice);
    }

    /**
     * @inheritDoc
     */
    public function getSortOrder(): int
    {
        return (int)$this->getData(self::SORT_ORDER);
    }

    /**
     * @inheritDoc
     */
    public function setSortOrder(int $sortOrder): ProposalItemInterface
    {
        return $this->setData(self::SORT_ORDER, $sortOrder);
    }

    /**
     * @inheritDoc
     */
    public function getRowTotal(): float
    {
        return (float)$this->getData(self::ROW_TOTAL);
    }

    /**
     * @inheritDoc
     */
    public function setRowTotal(float $rowTotal): ProposalItemInterface
    {
        return $this->setData(self::ROW_TOTAL, $rowTotal);
    }

    /**
     * @inheritDoc
     */
    public function getExtensionAttributes(): ?ProposalItemExtensionInterface
    {
        return $this->_getExtensionAttributes();
    }

    /**
     * @inheritDoc
     */
    public function setExtensionAttributes(
        ProposalItemExtensionInterface $extensionAttributes
    ): ProposalItemInterface {
        return $this->_setExtensionAttributes($extensionAttributes);
    }
}
