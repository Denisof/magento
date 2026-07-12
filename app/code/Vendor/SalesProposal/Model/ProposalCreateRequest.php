<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Model\AbstractExtensibleModel;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalCreateRequestInterface;

/**
 * Carrier for the client-settable half of a proposal (ADR-004).
 *
 * A request object, not an entity: it has no resource model, is never persisted, and exists only long
 * enough for the validator to inspect it and the management service to map it onto a fresh aggregate.
 * It extends AbstractExtensibleModel purely so Magento generates its extension interface and the
 * webapi layer can deserialize a body into it.
 *
 * The getters tolerate whatever the data bag holds: a request object is fed by a deserializer and must
 * never turn a malformed value into a TypeError that surfaces as a 500. Rejecting bad values is the
 * validator's job, and it reads the raw data — not these getters — precisely so that "0" and "not a
 * number" stay distinguishable.
 */
class ProposalCreateRequest extends AbstractExtensibleModel implements ProposalCreateRequestInterface
{
    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        $name = $this->getData(self::NAME);

        return is_scalar($name) ? (string)$name : '';
    }

    /**
     * @inheritDoc
     */
    public function setName(string $name): ProposalCreateRequestInterface
    {
        return $this->setData(self::NAME, $name);
    }

    /**
     * @inheritDoc
     */
    public function getCustomerId(): int
    {
        $customerId = $this->getData(self::CUSTOMER_ID);

        return is_numeric($customerId) ? (int)$customerId : 0;
    }

    /**
     * @inheritDoc
     */
    public function setCustomerId(int $customerId): ProposalCreateRequestInterface
    {
        return $this->setData(self::CUSTOMER_ID, $customerId);
    }

    /**
     * @inheritDoc
     */
    public function getStoreId(): int
    {
        $storeId = $this->getData(self::STORE_ID);

        return is_numeric($storeId) ? (int)$storeId : 0;
    }

    /**
     * @inheritDoc
     */
    public function setStoreId(int $storeId): ProposalCreateRequestInterface
    {
        return $this->setData(self::STORE_ID, $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getCustomerReference(): ?string
    {
        $customerReference = $this->getData(self::CUSTOMER_REFERENCE);

        return is_scalar($customerReference) ? (string)$customerReference : null;
    }

    /**
     * @inheritDoc
     */
    public function setCustomerReference(?string $customerReference): ProposalCreateRequestInterface
    {
        return $this->setData(self::CUSTOMER_REFERENCE, $customerReference);
    }

    /**
     * @inheritDoc
     */
    public function getExpiresAt(): ?string
    {
        $expiresAt = $this->getData(self::EXPIRES_AT);

        return is_scalar($expiresAt) ? (string)$expiresAt : null;
    }

    /**
     * @inheritDoc
     */
    public function setExpiresAt(?string $expiresAt): ProposalCreateRequestInterface
    {
        return $this->setData(self::EXPIRES_AT, $expiresAt);
    }

    /**
     * @inheritDoc
     */
    public function getFees(): array
    {
        $fees = $this->getData(self::FEES);

        return is_array($fees) ? array_values($fees) : [];
    }

    /**
     * @inheritDoc
     */
    public function setFees(array $fees): ProposalCreateRequestInterface
    {
        return $this->setData(self::FEES, array_values($fees));
    }

    /**
     * @inheritDoc
     */
    public function getExtensionAttributes(): ?ProposalCreateRequestExtensionInterface
    {
        return $this->_getExtensionAttributes();
    }

    /**
     * @inheritDoc
     */
    public function setExtensionAttributes(
        ProposalCreateRequestExtensionInterface $extensionAttributes
    ): ProposalCreateRequestInterface {
        return $this->_setExtensionAttributes($extensionAttributes);
    }
}
