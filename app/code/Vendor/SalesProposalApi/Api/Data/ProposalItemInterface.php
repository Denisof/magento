<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\ExtensibleDataInterface;

/**
 * Line item of a sales proposal.
 *
 * Items belong to the proposal aggregate and may only be added or removed while the proposal is in
 * the draft status. The negotiated price is a base-currency value; display conversion happens at
 * materialization, never here.
 *
 * The @return annotations restate the native types on purpose: Magento's TypeProcessor reads the
 * docblock, not the signature, when it builds the REST schema, and a public method without one makes
 * the webapi config fail to compile. See FeeInterface for the full note.
 *
 * @api
 */
interface ProposalItemInterface extends ExtensibleDataInterface
{
    /**#@+
     * Field name constants.
     */
    public const ITEM_ID = 'item_id';
    public const PROPOSAL_ID = 'proposal_id';
    public const SKU = 'sku';
    public const QTY = 'qty';
    public const NEGOTIATED_PRICE = 'negotiated_price';
    public const SORT_ORDER = 'sort_order';
    public const ROW_TOTAL = 'row_total';
    /**#@-*/

    /**
     * Get the item identifier, or null for an item that has never been persisted.
     *
     * @return int|null
     */
    public function getItemId(): ?int;

    /**
     * Set the item identifier.
     *
     * @param int|null $itemId
     * @return $this
     */
    public function setItemId(?int $itemId): ProposalItemInterface;

    /**
     * Get the identifier of the proposal that owns this item.
     *
     * @return int
     */
    public function getProposalId(): int;

    /**
     * Set the identifier of the proposal that owns this item.
     *
     * @param int $proposalId
     * @return $this
     */
    public function setProposalId(int $proposalId): ProposalItemInterface;

    /**
     * Get the SKU of the offered product.
     *
     * @return string
     */
    public function getSku(): string;

    /**
     * Set the SKU of the offered product.
     *
     * @param string $sku
     * @return $this
     */
    public function setSku(string $sku): ProposalItemInterface;

    /**
     * Get the offered quantity, always greater than zero.
     *
     * @return float
     */
    public function getQty(): float;

    /**
     * Set the offered quantity.
     *
     * @param float $qty
     * @return $this
     */
    public function setQty(float $qty): ProposalItemInterface;

    /**
     * Get the negotiated unit price in base currency.
     *
     * @return float
     */
    public function getNegotiatedPrice(): float;

    /**
     * Set the negotiated unit price in base currency.
     *
     * @param float $negotiatedPrice
     * @return $this
     */
    public function setNegotiatedPrice(float $negotiatedPrice): ProposalItemInterface;

    /**
     * Get the position of the item within the proposal.
     *
     * @return int
     */
    public function getSortOrder(): int;

    /**
     * Set the position of the item within the proposal.
     *
     * @param int $sortOrder
     * @return $this
     */
    public function setSortOrder(int $sortOrder): ProposalItemInterface;

    /**
     * Get the row total in base currency, i.e. the negotiated price multiplied by the quantity.
     *
     * @return float
     */
    public function getRowTotal(): float;

    /**
     * Set the row total in base currency.
     *
     * @param float $rowTotal
     * @return $this
     */
    public function setRowTotal(float $rowTotal): ProposalItemInterface;

    /**
     * Get the extension attributes of the item.
     *
     * The @return annotation is required by Magento's TypeProcessor, which reads the
     * docblock (not the native type) when generating the extension interface.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalItemExtensionInterface|null
     */
    public function getExtensionAttributes(): ?ProposalItemExtensionInterface;

    /**
     * Set the extension attributes of the item.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalItemExtensionInterface $extensionAttributes
     * @return $this
     */
    public function setExtensionAttributes(
        ProposalItemExtensionInterface $extensionAttributes
    ): ProposalItemInterface;
}
