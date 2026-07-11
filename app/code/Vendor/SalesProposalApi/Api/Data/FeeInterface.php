<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

/**
 * Custom fee carried by a sales proposal.
 *
 * A fee is an immutable value object on the proposal aggregate; a proposal may carry several of
 * them. How fees are persisted is an implementation detail invisible at this level.
 *
 * @api
 */
interface FeeInterface
{
    /**#@+
     * Field name constants.
     */
    public const LABEL = 'label';
    public const AMOUNT = 'amount';
    public const TAX_CLASS_ID = 'tax_class_id';
    /**#@-*/

    /**
     * Get the customer-facing fee label.
     */
    public function getLabel(): string;

    /**
     * Set the customer-facing fee label.
     */
    public function setLabel(string $label): FeeInterface;

    /**
     * Get the fee amount in base currency, never negative.
     */
    public function getAmount(): float;

    /**
     * Set the fee amount in base currency.
     */
    public function setAmount(float $amount): FeeInterface;

    /**
     * Get the tax class the fee is taxed under.
     */
    public function getTaxClassId(): int;

    /**
     * Set the tax class the fee is taxed under.
     */
    public function setTaxClassId(int $taxClassId): FeeInterface;
}
