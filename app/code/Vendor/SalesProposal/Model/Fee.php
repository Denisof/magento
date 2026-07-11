<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model;

use Vendor\SalesProposalApi\Api\Data\FeeInterface;

/**
 * Custom fee value object.
 *
 * Fees have no identity and no lifecycle of their own: they are persisted inside the proposal's
 * custom_fees JSON column (ADR-002) and are only ever built by the model layer while decoding it.
 * Deliberately not an AbstractModel — there is nothing here to load, save or delete.
 */
class Fee implements FeeInterface
{
    /**
     * @param string $label Customer-facing fee label.
     * @param float $amount Fee amount in base currency.
     * @param int $taxClassId Tax class the fee is taxed under.
     */
    public function __construct(
        private string $label = '',
        private float $amount = 0.0,
        private int $taxClassId = 0
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @inheritDoc
     */
    public function setLabel(string $label): FeeInterface
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getAmount(): float
    {
        return $this->amount;
    }

    /**
     * @inheritDoc
     */
    public function setAmount(float $amount): FeeInterface
    {
        $this->amount = $amount;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getTaxClassId(): int
    {
        return $this->taxClassId;
    }

    /**
     * @inheritDoc
     */
    public function setTaxClassId(int $taxClassId): FeeInterface
    {
        $this->taxClassId = $taxClassId;

        return $this;
    }
}
