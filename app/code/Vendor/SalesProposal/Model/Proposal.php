<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\AbstractExtensibleModel;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use Vendor\SalesProposal\Model\ResourceModel\Proposal as ProposalResource;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\FeeInterfaceFactory;
use Vendor\SalesProposalApi\Api\Data\ProposalExtensionInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;

/**
 * Sales proposal aggregate root model.
 *
 * This class is the single decode point for the custom_fees JSON column (ADR-002): raw JSON never
 * leaves it, and no other class in the system is allowed to deserialize a fee. Items are plain data
 * here — the repository hydrates them (the model never lazy-loads, so the query count of a read
 * stays explicit and countable).
 */
class Proposal extends AbstractExtensibleModel implements ProposalInterface
{
    /**
     * Storage column behind the typed fee accessors; deliberately not part of the API contract.
     */
    public const CUSTOM_FEES = 'custom_fees';

    /**
     * Decoded fees, memoized for the lifetime of the instance.
     *
     * The repository always builds proposals through the factory, so an instance is never reloaded
     * with a different row underneath its memoized fees.
     *
     * @var FeeInterface[]|null
     */
    private ?array $fees = null;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ExtensionAttributesFactory $extensionFactory
     * @param AttributeValueFactory $customAttributeFactory
     * @param Json $serializer
     * @param FeeInterfaceFactory $feeFactory
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        private Json $serializer,
        private FeeInterfaceFactory $feeFactory,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $resource,
            $resourceCollection,
            $data
        );
    }

    /**
     * Bind the model to its resource.
     *
     * _construct is the framework's initialization hook; the underscore is Magento's, not ours.
     *
     * phpcs:disable PSR2.Methods.MethodDeclaration.Underscore
     */
    protected function _construct(): void
    {
        $this->_init(ProposalResource::class);
    }

    /**
     * @inheritDoc
     */
    public function getEntityId(): ?int
    {
        $entityId = $this->getData(self::ENTITY_ID);

        return $entityId === null ? null : (int)$entityId;
    }

    /**
     * Set the proposal identifier.
     *
     * The parameter type is deliberately omitted (PHP parameter type widening): AbstractModel
     * declares setEntityId($entityId) without a type, so a narrower ?int here would be an
     * incompatible override. The contract's ?int is still honored — an untyped parameter accepts
     * every value the interface allows.
     *
     * @param int|null $entityId
     */
    public function setEntityId($entityId): ProposalInterface
    {
        return $this->setData(self::ENTITY_ID, $entityId === null ? null : (int)$entityId);
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return (string)$this->getData(self::NAME);
    }

    /**
     * @inheritDoc
     */
    public function setName(string $name): ProposalInterface
    {
        return $this->setData(self::NAME, $name);
    }

    /**
     * @inheritDoc
     */
    public function getCustomerId(): int
    {
        return (int)$this->getData(self::CUSTOMER_ID);
    }

    /**
     * @inheritDoc
     */
    public function setCustomerId(int $customerId): ProposalInterface
    {
        return $this->setData(self::CUSTOMER_ID, $customerId);
    }

    /**
     * @inheritDoc
     */
    public function getStoreId(): int
    {
        return (int)$this->getData(self::STORE_ID);
    }

    /**
     * @inheritDoc
     */
    public function setStoreId(int $storeId): ProposalInterface
    {
        return $this->setData(self::STORE_ID, $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getStatus(): string
    {
        return (string)$this->getData(self::STATUS);
    }

    /**
     * @inheritDoc
     */
    public function setStatus(string $status): ProposalInterface
    {
        return $this->setData(self::STATUS, $status);
    }

    /**
     * @inheritDoc
     */
    public function getCurrencyCode(): string
    {
        return (string)$this->getData(self::CURRENCY_CODE);
    }

    /**
     * @inheritDoc
     */
    public function setCurrencyCode(string $currencyCode): ProposalInterface
    {
        return $this->setData(self::CURRENCY_CODE, $currencyCode);
    }

    /**
     * @inheritDoc
     */
    public function getCustomerReference(): ?string
    {
        $customerReference = $this->getData(self::CUSTOMER_REFERENCE);

        return $customerReference === null ? null : (string)$customerReference;
    }

    /**
     * @inheritDoc
     */
    public function setCustomerReference(?string $customerReference): ProposalInterface
    {
        return $this->setData(self::CUSTOMER_REFERENCE, $customerReference);
    }

    /**
     * @inheritDoc
     */
    public function getExpiresAt(): ?string
    {
        $expiresAt = $this->getData(self::EXPIRES_AT);

        return $expiresAt === null ? null : (string)$expiresAt;
    }

    /**
     * @inheritDoc
     */
    public function setExpiresAt(?string $expiresAt): ProposalInterface
    {
        return $this->setData(self::EXPIRES_AT, $expiresAt);
    }

    /**
     * @inheritDoc
     */
    public function getTermsAcceptedAt(): ?string
    {
        $termsAcceptedAt = $this->getData(self::TERMS_ACCEPTED_AT);

        return $termsAcceptedAt === null ? null : (string)$termsAcceptedAt;
    }

    /**
     * @inheritDoc
     */
    public function setTermsAcceptedAt(?string $termsAcceptedAt): ProposalInterface
    {
        return $this->setData(self::TERMS_ACCEPTED_AT, $termsAcceptedAt);
    }

    /**
     * @inheritDoc
     */
    public function getActivatedAt(): ?string
    {
        $activatedAt = $this->getData(self::ACTIVATED_AT);

        return $activatedAt === null ? null : (string)$activatedAt;
    }

    /**
     * @inheritDoc
     */
    public function setActivatedAt(?string $activatedAt): ProposalInterface
    {
        return $this->setData(self::ACTIVATED_AT, $activatedAt);
    }

    /**
     * @inheritDoc
     */
    public function getGrandTotal(): float
    {
        return (float)$this->getData(self::GRAND_TOTAL);
    }

    /**
     * @inheritDoc
     */
    public function setGrandTotal(float $grandTotal): ProposalInterface
    {
        return $this->setData(self::GRAND_TOTAL, $grandTotal);
    }

    /**
     * @inheritDoc
     */
    public function getMaterializedQuoteId(): ?int
    {
        $quoteId = $this->getData(self::MATERIALIZED_QUOTE_ID);

        return $quoteId === null ? null : (int)$quoteId;
    }

    /**
     * @inheritDoc
     */
    public function setMaterializedQuoteId(?int $materializedQuoteId): ProposalInterface
    {
        return $this->setData(self::MATERIALIZED_QUOTE_ID, $materializedQuoteId);
    }

    /**
     * @inheritDoc
     */
    public function getOrderId(): ?int
    {
        $orderId = $this->getData(self::ORDER_ID);

        return $orderId === null ? null : (int)$orderId;
    }

    /**
     * @inheritDoc
     */
    public function setOrderId(?int $orderId): ProposalInterface
    {
        return $this->setData(self::ORDER_ID, $orderId);
    }

    /**
     * @inheritDoc
     */
    public function getCreatedById(): int
    {
        return (int)$this->getData(self::CREATED_BY_ID);
    }

    /**
     * @inheritDoc
     */
    public function setCreatedById(int $createdById): ProposalInterface
    {
        return $this->setData(self::CREATED_BY_ID, $createdById);
    }

    /**
     * @inheritDoc
     */
    public function getCreatedByType(): string
    {
        return (string)$this->getData(self::CREATED_BY_TYPE);
    }

    /**
     * @inheritDoc
     */
    public function setCreatedByType(string $createdByType): ProposalInterface
    {
        return $this->setData(self::CREATED_BY_TYPE, $createdByType);
    }

    /**
     * @inheritDoc
     */
    public function getCreatedAt(): ?string
    {
        $createdAt = $this->getData(self::CREATED_AT);

        return $createdAt === null ? null : (string)$createdAt;
    }

    /**
     * @inheritDoc
     */
    public function setCreatedAt(?string $createdAt): ProposalInterface
    {
        return $this->setData(self::CREATED_AT, $createdAt);
    }

    /**
     * @inheritDoc
     */
    public function getUpdatedAt(): ?string
    {
        $updatedAt = $this->getData(self::UPDATED_AT);

        return $updatedAt === null ? null : (string)$updatedAt;
    }

    /**
     * @inheritDoc
     */
    public function setUpdatedAt(?string $updatedAt): ProposalInterface
    {
        return $this->setData(self::UPDATED_AT, $updatedAt);
    }

    /**
     * Get the line items previously hydrated onto this instance by the repository.
     *
     * List-sourced proposals carry no items by design (ADR-006); call the repository's get() for a
     * fully hydrated aggregate.
     *
     * @inheritDoc
     */
    public function getItems(): array
    {
        $items = $this->getData(self::ITEMS);

        return is_array($items) ? $items : [];
    }

    /**
     * @inheritDoc
     */
    public function setItems(array $items): ProposalInterface
    {
        return $this->setData(self::ITEMS, array_values($items));
    }

    /**
     * Get the fees decoded from the custom_fees JSON column.
     *
     * The decode happens exactly once per instance. A malformed or legacy value yields an empty
     * array rather than an exception: a corrupt row must not make a proposal unreadable, and it is
     * the validation layer — not the loader — that rejects bad fee input.
     *
     * @inheritDoc
     */
    public function getFees(): array
    {
        if ($this->fees === null) {
            $this->fees = $this->decodeFees($this->getData(self::CUSTOM_FEES));
        }

        return $this->fees;
    }

    /**
     * @inheritDoc
     */
    public function setFees(array $fees): ProposalInterface
    {
        $this->fees = array_values($fees);
        $encoded = [];
        foreach ($this->fees as $fee) {
            $encoded[] = [
                FeeInterface::LABEL => $fee->getLabel(),
                FeeInterface::AMOUNT => $fee->getAmount(),
                FeeInterface::TAX_CLASS_ID => $fee->getTaxClassId(),
            ];
        }

        return $this->setData(
            self::CUSTOM_FEES,
            $encoded === [] ? null : $this->serializer->serialize($encoded)
        );
    }

    /**
     * @inheritDoc
     */
    public function getExtensionAttributes(): ?ProposalExtensionInterface
    {
        return $this->_getExtensionAttributes();
    }

    /**
     * @inheritDoc
     */
    public function setExtensionAttributes(ProposalExtensionInterface $extensionAttributes): ProposalInterface
    {
        return $this->_setExtensionAttributes($extensionAttributes);
    }

    /**
     * Decode a raw custom_fees value into fee value objects, tolerating corruption.
     *
     * @param mixed $raw
     * @return FeeInterface[]
     */
    private function decodeFees(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = is_array($raw) ? $raw : $this->decodeJson((string)$raw);
        $fees = [];
        foreach ($decoded as $feeData) {
            if (is_array($feeData)) {
                $fees[] = $this->createFee($feeData);
            }
        }

        return $fees;
    }

    /**
     * Deserialize the JSON payload, yielding an empty list for anything that is not a fee array.
     *
     * @return array<int, mixed>
     */
    private function decodeJson(string $raw): array
    {
        try {
            $decoded = $this->serializer->unserialize($raw);
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Build a fee value object from one decoded JSON entry.
     *
     * @param array<string, mixed> $feeData
     */
    private function createFee(array $feeData): FeeInterface
    {
        $label = $feeData[FeeInterface::LABEL] ?? '';
        $amount = $feeData[FeeInterface::AMOUNT] ?? 0.0;
        $taxClassId = $feeData[FeeInterface::TAX_CLASS_ID] ?? 0;

        return $this->feeFactory->create([
            'label' => is_scalar($label) ? (string)$label : '',
            'amount' => is_numeric($amount) ? (float)$amount : 0.0,
            'taxClassId' => is_numeric($taxClassId) ? (int)$taxClassId : 0,
        ]);
    }
}
