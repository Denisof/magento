<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\ViewModel;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/**
 * Formats a proposal's base-currency amounts in the currency snapshotted on the proposal.
 *
 * A proposal's monetary fields (row totals, fee amounts, grand total) are stored in the base currency it
 * was created under (ProposalInterface::getCurrencyCode()); they are already in that currency and are
 * NOT reconverted here. The container is omitted so the caller receives a plain string it escapes itself,
 * keeping the output CSP-safe (no wrapper markup, no inline style).
 */
class CurrencyFormatter implements ArgumentInterface
{
    /**
     * @param PriceCurrencyInterface $priceCurrency
     */
    public function __construct(
        private readonly PriceCurrencyInterface $priceCurrency
    ) {
    }

    /**
     * Format an amount already expressed in the given currency.
     *
     * @param float $amount
     * @param string $currencyCode
     * @return string
     */
    public function format(float $amount, string $currencyCode): string
    {
        return (string) $this->priceCurrency->format(
            $amount,
            false,
            PriceCurrencyInterface::DEFAULT_PRECISION,
            null,
            $currencyCode
        );
    }
}
