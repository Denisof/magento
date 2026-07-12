<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\ExtensibleDataInterface;

/**
 * The entire client-settable surface of a proposal at creation time (ADR-004).
 *
 * This is deliberately NOT the aggregate. Magento's ServiceInputProcessor deserializes a REST body by
 * calling every matching setter on the service method's parameter type, so binding ProposalInterface
 * would make status, grand_total, created_by_* and the quote/order linkage settable from a request
 * body. A field that is not on this interface cannot be set by a client — today, or after someone adds
 * a column in a year's time, which is the point.
 *
 * Everything else is derived server-side: status by the state machine, the money by the repository,
 * the creator by the actor resolver, the currency snapshot by the store.
 *
 * @api
 */
interface ProposalCreateRequestInterface extends ExtensibleDataInterface
{
    /**#@+
     * Field name constants.
     */
    public const NAME = 'name';
    public const CUSTOMER_ID = 'customer_id';
    public const STORE_ID = 'store_id';
    public const CUSTOMER_REFERENCE = 'customer_reference';
    public const EXPIRES_AT = 'expires_at';
    public const FEES = 'fees';
    /**#@-*/

    /**
     * Get the human-readable proposal name.
     */
    public function getName(): string;

    /**
     * Set the human-readable proposal name.
     */
    public function setName(string $name): ProposalCreateRequestInterface;

    /**
     * Get the identifier of the customer the proposal is addressed to.
     */
    public function getCustomerId(): int;

    /**
     * Set the identifier of the customer the proposal is addressed to.
     */
    public function setCustomerId(int $customerId): ProposalCreateRequestInterface;

    /**
     * Get the store the proposal belongs to.
     */
    public function getStoreId(): int;

    /**
     * Set the store the proposal belongs to.
     */
    public function setStoreId(int $storeId): ProposalCreateRequestInterface;

    /**
     * Get the customer's own reference, typically a purchase order number.
     */
    public function getCustomerReference(): ?string;

    /**
     * Set the customer's own reference.
     */
    public function setCustomerReference(?string $customerReference): ProposalCreateRequestInterface;

    /**
     * Get the requested expiry moment, or null when the proposal never expires.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'.
     */
    public function getExpiresAt(): ?string;

    /**
     * Set the requested expiry moment.
     *
     * @param string|null $expiresAt UTC timestamp, 'Y-m-d H:i:s'; must be strictly in the future.
     */
    public function setExpiresAt(?string $expiresAt): ProposalCreateRequestInterface;

    /**
     * Get the custom fees requested on the proposal.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\FeeInterface[]
     */
    public function getFees(): array;

    /**
     * Set the custom fees requested on the proposal.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\FeeInterface[] $fees
     */
    public function setFees(array $fees): ProposalCreateRequestInterface;

    /**
     * Get the extension attributes of the create request.
     *
     * The @return annotation is required by Magento's TypeProcessor, which reads the
     * docblock (not the native type) when generating the extension interface.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestExtensionInterface|null
     */
    public function getExtensionAttributes(): ?ProposalCreateRequestExtensionInterface;

    /**
     * Set the extension attributes of the create request.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestExtensionInterface $extensionAttributes
     * @return $this
     */
    public function setExtensionAttributes(
        ProposalCreateRequestExtensionInterface $extensionAttributes
    ): ProposalCreateRequestInterface;
}
