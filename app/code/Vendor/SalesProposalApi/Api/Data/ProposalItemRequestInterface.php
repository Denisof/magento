<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\ExtensibleDataInterface;

/**
 * The entire client-settable surface of a proposal line item (ADR-004).
 *
 * No row_total: it is derived (qty x negotiated_price) and recomputed by the repository on every
 * write, so a client-supplied value is not validated — it is unrepresentable. No proposal_id either:
 * the proposal an item belongs to comes from the route, never from the body, so an item cannot be
 * grafted onto someone else's proposal.
 *
 * @api
 */
interface ProposalItemRequestInterface extends ExtensibleDataInterface
{
    /**#@+
     * Field name constants.
     */
    public const SKU = 'sku';
    public const QTY = 'qty';
    public const NEGOTIATED_PRICE = 'negotiated_price';
    public const SORT_ORDER = 'sort_order';
    /**#@-*/

    /**
     * Get the SKU of the offered product.
     */
    public function getSku(): string;

    /**
     * Set the SKU of the offered product.
     */
    public function setSku(string $sku): ProposalItemRequestInterface;

    /**
     * Get the offered quantity; must be greater than zero.
     */
    public function getQty(): float;

    /**
     * Set the offered quantity.
     */
    public function setQty(float $qty): ProposalItemRequestInterface;

    /**
     * Get the negotiated unit price in base currency; zero is legal, negative is not.
     */
    public function getNegotiatedPrice(): float;

    /**
     * Set the negotiated unit price in base currency.
     */
    public function setNegotiatedPrice(float $negotiatedPrice): ProposalItemRequestInterface;

    /**
     * Get the requested position of the item within the proposal.
     */
    public function getSortOrder(): int;

    /**
     * Set the requested position of the item within the proposal.
     */
    public function setSortOrder(int $sortOrder): ProposalItemRequestInterface;

    /**
     * Get the extension attributes of the item request.
     *
     * The @return annotation is required by Magento's TypeProcessor, which reads the
     * docblock (not the native type) when generating the extension interface.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalItemRequestExtensionInterface|null
     */
    public function getExtensionAttributes(): ?ProposalItemRequestExtensionInterface;

    /**
     * Set the extension attributes of the item request.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalItemRequestExtensionInterface $extensionAttributes
     * @return $this
     */
    public function setExtensionAttributes(
        ProposalItemRequestExtensionInterface $extensionAttributes
    ): ProposalItemRequestInterface;
}
