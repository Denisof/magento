<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\ViewModel;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalHyva\ViewModel\CurrencyFormatter;

/**
 * Amounts are already in the proposal's snapshot currency, so they are formatted in that currency and
 * never reconverted, and the container is omitted to keep the output CSP-safe.
 */
class CurrencyFormatterTest extends TestCase
{
    private PriceCurrencyInterface&MockObject $priceCurrency;

    private CurrencyFormatter $formatter;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $this->formatter = new CurrencyFormatter($this->priceCurrency);
    }

    /**
     * @return void
     */
    public function testFormatsInGivenCurrencyWithoutContainerOrConversion(): void
    {
        $this->priceCurrency->expects(self::once())
            ->method('format')
            ->with(1234.5, false, PriceCurrencyInterface::DEFAULT_PRECISION, null, 'GBP')
            ->willReturn('£1,234.50');

        self::assertSame('£1,234.50', $this->formatter->format(1234.5, 'GBP'));
    }
}
