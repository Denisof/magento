<?php

declare(strict_types=1);

namespace Vendor\SalesProposalApi\Api\Data;

/**
 * Custom fee carried by a sales proposal.
 *
 * A fee is an immutable value object on the proposal aggregate; a proposal may carry several of
 * them. How fees are persisted is an implementation detail invisible at this level.
 *
 * On the @return annotations below: they restate the native types, which the project standard would
 * normally call redundant. They are not optional here. Magento's TypeProcessor builds the REST schema
 * by reflecting the DOCBLOCK — Reflection\MethodsMap calls getGetterReturnType() on every public method
 * of every type reachable from webapi.xml, and that method throws on a missing @return. A contract
 * exposed over REST without them does not merely lose its documentation; the webapi config fails to
 * compile. The framework's reader wins over the house style.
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
     *
     * @return string
     */
    public function getLabel(): string;

    /**
     * Set the customer-facing fee label.
     *
     * @param string $label
     * @return $this
     */
    public function setLabel(string $label): FeeInterface;

    /**
     * Get the fee amount in base currency, never negative.
     *
     * @return float
     */
    public function getAmount(): float;

    /**
     * Set the fee amount in base currency.
     *
     * @param float $amount
     * @return $this
     */
    public function setAmount(float $amount): FeeInterface;

    /**
     * Get the tax class the fee is taxed under.
     *
     * @return int
     */
    public function getTaxClassId(): int;

    /**
     * Set the tax class the fee is taxed under.
     *
     * @param int $taxClassId
     * @return $this
     */
    public function setTaxClassId(int $taxClassId): FeeInterface;
}
