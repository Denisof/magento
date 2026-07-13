<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

use Magento\Framework\Api\ExtensibleDataInterface;

/**
 * Sales proposal aggregate root.
 *
 * A proposal is a negotiated sales offer document. It is deliberately not a cart: it carries no
 * pricing or tax logic of its own and is converted into a native Magento quote only at activation.
 * Items and fees are mutable only while the proposal is in the draft status; the status field is
 * written exclusively by the domain state machine.
 *
 * Two derived answers ride on the extension attributes rather than on the fields (bolt 005):
 * is_expired and effective_status. An 'open' proposal past its expires_at is expired in fact before
 * the sweep records it (ADR-009), and the read model says so — without overwriting the stored status,
 * which would corrupt the identity-mapped instance (ADR-005). Clients render effective_status; status
 * stays truthful.
 *
 * The @return annotations restate the native types on purpose: Magento's TypeProcessor reads the
 * docblock, not the signature, when it builds the REST schema, and a public method without one makes
 * the webapi config fail to compile. See FeeInterface for the full note.
 *
 * @api
 */
interface ProposalInterface extends ExtensibleDataInterface
{
    /**#@+
     * Field name constants.
     */
    public const ENTITY_ID = 'entity_id';
    public const NAME = 'name';
    public const CUSTOMER_ID = 'customer_id';
    public const STORE_ID = 'store_id';
    public const STATUS = 'status';
    public const CURRENCY_CODE = 'currency_code';
    public const CUSTOMER_REFERENCE = 'customer_reference';
    public const EXPIRES_AT = 'expires_at';
    public const TERMS_ACCEPTED_AT = 'terms_accepted_at';
    public const ENABLED_AT = 'enabled_at';
    public const GRAND_TOTAL = 'grand_total';
    public const MATERIALIZED_QUOTE_ID = 'materialized_quote_id';
    public const ORDER_ID = 'order_id';
    public const CREATED_BY_ID = 'created_by_id';
    public const CREATED_BY_TYPE = 'created_by_type';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = 'updated_at';
    public const ITEMS = 'items';
    public const FEES = 'fees';
    /**#@-*/

    /**#@+
     * Proposal lifecycle statuses.
     *
     * Legal transitions: draft -> open -> enabled -> ordered; enabled <-> accepted (disable /
     * re-enable); revoked from draft or open; expired from open. 'enabled' means this proposal's
     * materialized cart IS the customer's active cart (at most one per customer); 'accepted' means
     * the terms are signed and the offer is binding, but its kept cart is not the active one.
     */
    public const STATUS_DRAFT = 'draft';
    public const STATUS_OPEN = 'open';
    public const STATUS_ENABLED = 'enabled';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_ORDERED = 'ordered';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_EXPIRED = 'expired';
    /**#@-*/

    /**#@+
     * Actor types behind the created-by pair.
     */
    public const CREATED_BY_TYPE_ADMIN = 'admin';
    public const CREATED_BY_TYPE_INTEGRATION = 'integration';
    public const CREATED_BY_TYPE_CUSTOMER = 'customer';
    /**#@-*/

    /**
     * Get the proposal identifier, or null for a proposal that has never been persisted.
     *
     * @return int|null
     */
    public function getEntityId(): ?int;

    /**
     * Set the proposal identifier.
     *
     * @param int|null $entityId
     * @return $this
     */
    public function setEntityId(?int $entityId): ProposalInterface;

    /**
     * Get the human-readable proposal name shown to the sales side and the customer.
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Set the human-readable proposal name.
     *
     * @param string $name
     * @return $this
     */
    public function setName(string $name): ProposalInterface;

    /**
     * Get the identifier of the customer the proposal is addressed to.
     *
     * @return int
     */
    public function getCustomerId(): int;

    /**
     * Set the identifier of the customer the proposal is addressed to.
     *
     * @param int $customerId
     * @return $this
     */
    public function setCustomerId(int $customerId): ProposalInterface;

    /**
     * Get the store the proposal belongs to.
     *
     * @return int
     */
    public function getStoreId(): int;

    /**
     * Set the store the proposal belongs to.
     *
     * @param int $storeId
     * @return $this
     */
    public function setStoreId(int $storeId): ProposalInterface;

    /**
     * Get the current lifecycle status, one of the STATUS_* constants.
     *
     * This is the STORED status, and it is allowed to lag: an open proposal past its expires_at still
     * reads 'open' here until the sweep transitions it (ADR-009). Display code must consult the
     * effective_status extension attribute, not this field.
     *
     * @return string
     */
    public function getStatus(): string;

    /**
     * Set the lifecycle status.
     *
     * Callers outside the domain state machine must not use this setter to drive transitions.
     *
     * @param string $status One of the STATUS_* constants.
     * @return $this
     */
    public function setStatus(string $status): ProposalInterface;

    /**
     * Get the base currency code snapshotted at creation time.
     *
     * @return string
     */
    public function getCurrencyCode(): string;

    /**
     * Set the base currency code snapshot.
     *
     * @param string $currencyCode
     * @return $this
     */
    public function setCurrencyCode(string $currencyCode): ProposalInterface;

    /**
     * Get the customer's own reference for the proposal, typically a purchase order number.
     *
     * @return string|null
     */
    public function getCustomerReference(): ?string;

    /**
     * Set the customer's own reference for the proposal.
     *
     * @param string|null $customerReference
     * @return $this
     */
    public function setCustomerReference(?string $customerReference): ProposalInterface;

    /**
     * Get the expiry moment, or null when the proposal never expires.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'.
     */
    public function getExpiresAt(): ?string;

    /**
     * Set the expiry moment.
     *
     * @param string|null $expiresAt UTC timestamp, 'Y-m-d H:i:s'.
     * @return $this
     */
    public function setExpiresAt(?string $expiresAt): ProposalInterface;

    /**
     * Get the moment the customer accepted the terms and conditions by enabling the proposal.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'; null while acceptance has not happened.
     */
    public function getTermsAcceptedAt(): ?string;

    /**
     * Set the terms and conditions acceptance moment.
     *
     * @param string|null $termsAcceptedAt UTC timestamp, 'Y-m-d H:i:s'.
     * @return $this
     */
    public function setTermsAcceptedAt(?string $termsAcceptedAt): ProposalInterface;

    /**
     * Get the moment the proposal was first enabled, i.e. materialized into a native quote.
     *
     * Written once, at open -> enabled; disable/re-enable cycles never touch it.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'.
     */
    public function getEnabledAt(): ?string;

    /**
     * Set the first-enablement moment.
     *
     * @param string|null $enabledAt UTC timestamp, 'Y-m-d H:i:s'.
     * @return $this
     */
    public function setEnabledAt(?string $enabledAt): ProposalInterface;

    /**
     * Get the fee-inclusive grand total in base currency.
     *
     * @return float
     */
    public function getGrandTotal(): float;

    /**
     * Set the fee-inclusive grand total in base currency.
     *
     * @param float $grandTotal
     * @return $this
     */
    public function setGrandTotal(float $grandTotal): ProposalInterface;

    /**
     * Get the identifier of the native quote this proposal materialized into.
     *
     * Set if and only if the status is enabled, accepted, or ordered. On an accepted proposal
     * the link may be dead (Magento deletes old quotes on a schedule — ADR-013); re-enable
     * converges it by re-materializing.
     *
     * @return int|null
     */
    public function getMaterializedQuoteId(): ?int;

    /**
     * Set the identifier of the native quote this proposal materialized into.
     *
     * @param int|null $materializedQuoteId
     * @return $this
     */
    public function setMaterializedQuoteId(?int $materializedQuoteId): ProposalInterface;

    /**
     * Get the identifier of the order placed from the materialized quote.
     *
     * Set if and only if the status is ordered.
     *
     * @return int|null
     */
    public function getOrderId(): ?int;

    /**
     * Set the identifier of the order placed from the materialized quote.
     *
     * @param int|null $orderId
     * @return $this
     */
    public function setOrderId(?int $orderId): ProposalInterface;

    /**
     * Get the identifier of the actor that created the proposal, scoped by the created-by type.
     *
     * @return int
     */
    public function getCreatedById(): int;

    /**
     * Set the identifier of the actor that created the proposal.
     *
     * @param int $createdById
     * @return $this
     */
    public function setCreatedById(int $createdById): ProposalInterface;

    /**
     * Get the type of actor that created the proposal, one of the CREATED_BY_TYPE_* constants.
     *
     * @return string
     */
    public function getCreatedByType(): string;

    /**
     * Set the type of actor that created the proposal.
     *
     * @param string $createdByType One of the CREATED_BY_TYPE_* constants.
     * @return $this
     */
    public function setCreatedByType(string $createdByType): ProposalInterface;

    /**
     * Get the creation moment.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'; null before the first save.
     */
    public function getCreatedAt(): ?string;

    /**
     * Set the creation moment.
     *
     * @param string|null $createdAt UTC timestamp, 'Y-m-d H:i:s'.
     * @return $this
     */
    public function setCreatedAt(?string $createdAt): ProposalInterface;

    /**
     * Get the last modification moment.
     *
     * @return string|null UTC timestamp, 'Y-m-d H:i:s'; null before the first save.
     */
    public function getUpdatedAt(): ?string;

    /**
     * Set the last modification moment.
     *
     * @param string|null $updatedAt UTC timestamp, 'Y-m-d H:i:s'.
     * @return $this
     */
    public function setUpdatedAt(?string $updatedAt): ProposalInterface;

    /**
     * Get the proposal line items.
     *
     * A proposal obtained from a listing carries none: getList() does not hydrate items, by design
     * (ADR-006). Fetch the proposal itself to see them.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalItemInterface[]
     */
    public function getItems(): array;

    /**
     * Set the proposal line items.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalItemInterface[] $items
     * @return $this
     */
    public function setItems(array $items): ProposalInterface;

    /**
     * Get the custom fees carried by the proposal.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\FeeInterface[]
     */
    public function getFees(): array;

    /**
     * Set the custom fees carried by the proposal.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\FeeInterface[] $fees
     * @return $this
     */
    public function setFees(array $fees): ProposalInterface;

    /**
     * Get the extension attributes of the proposal.
     *
     * The @return annotation is required by Magento's TypeProcessor, which reads the
     * docblock (not the native type) when generating the extension interface.
     *
     * @return \Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface|null
     */
    public function getExtensionAttributes(): ?ProposalExtensionInterface;

    /**
     * Set the extension attributes of the proposal.
     *
     * @param \Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface $extensionAttributes
     * @return $this
     */
    public function setExtensionAttributes(ProposalExtensionInterface $extensionAttributes): ProposalInterface;
}
