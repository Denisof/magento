<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Materializer;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Materializer\TotalVerifier;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\Exception\ProposalValidationException;

/**
 * The verifier compares base_subtotal + fee against grand_total (ADR-012), never base_grand_total, and
 * never with ==. The tests pin the invariant and its epsilon: sub-precision noise passes, a whole-cent
 * drift fails loudly. They also prove the re-collect clears the totals flag — without which the pipeline
 * would silently measure nothing.
 */
class TotalVerifierTest extends TestCase
{
    private const PROPOSAL_ID = 42;
    private const FEE_KEY = 'base_salesproposal_fee_amount';

    /**
     * @var PriceCurrencyInterface&MockObject
     */
    private PriceCurrencyInterface $priceCurrency;

    private TotalVerifier $verifier;

    protected function setUp(): void
    {
        $this->priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        // The real PriceCurrency::round() rounds to 2 (currency precision); the verifier relies on that.
        $this->priceCurrency->method('round')->willReturnCallback(fn(float $v): float => round($v, 2));

        $this->verifier = new TotalVerifier($this->priceCurrency);
    }

    /**
     * The pre-checkout invariant holds: subtotal 200 + fee 25 == grand total 225. Activation proceeds.
     */
    public function testTheNegotiatedInvariantPasses(): void
    {
        $quote = $this->quote(200.0, 25.0);

        $this->verifier->verify($quote, $this->proposal(225.0));

        // No exception is the assertion; force PHPUnit to register one.
        $this->addToAssertionCount(1);
    }

    /**
     * A whole-cent drift — a wiped custom price, a stacked discount, an uncollected fee — fails loudly.
     */
    public function testAWholeCentDriftIsRefused(): void
    {
        $quote = $this->quote(200.0, 25.0);

        try {
            $this->verifier->verify($quote, $this->proposal(224.99));
            self::fail('A drift of a whole cent must be refused.');
        } catch (ProposalValidationException $e) {
            self::assertSame('total_mismatch', $e->getErrorCode());
        }
    }

    /**
     * The comparison is at currency (cent) precision: both sides are rounded to two decimals and then
     * compared with a tiny epsilon that only absorbs post-rounding float noise. Sub-cent differences are
     * erased by the rounding and pass; a whole cent of genuine drift survives it and fails.
     *
     * @dataProvider centPrecisionCases
     */
    public function testComparisonIsAtCentPrecision(float $grandTotal, bool $shouldPass): void
    {
        $quote = $this->quote(100.0, 0.0);

        if (!$shouldPass) {
            $this->expectException(ProposalValidationException::class);
        }

        $this->verifier->verify($quote, $this->proposal($grandTotal));

        if ($shouldPass) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array<string, array{0: float, 1: bool}>
     */
    public static function centPrecisionCases(): array
    {
        return [
            'exactly equal passes' => [100.0, true],
            'sub-cent noise is erased by rounding and passes' => [100.004, true],
            'a whole cent of drift fails' => [100.01, false],
        ];
    }

    /**
     * Re-collecting must clear totals_collected_flag first, or Quote::collectTotals() returns
     * immediately and the check measures a stale, empty collect.
     */
    public function testRecollectClearsTheTotalsFlagAndCollects(): void
    {
        $address = $this->address(0.0);
        $address->expects(self::once())->method('setCollectShippingRates')->with(true);

        $quote = $this->quoteWith($address, 50.0);
        $quote->expects(self::once())->method('setTotalsCollectedFlag')->with(false);
        $quote->expects(self::once())->method('collectTotals');

        $this->verifier->verify($quote, $this->proposal(50.0));
    }

    /**
     * A quote mock whose collected numbers are the given base subtotal and fee.
     */
    private function quote(float $baseSubtotal, float $feeBaseAmount): Quote
    {
        return $this->quoteWith($this->address($feeBaseAmount), $baseSubtotal);
    }

    /**
     * A Quote mock answering the magic getBaseSubtotal()/setTotalsCollectedFlag() the verifier uses.
     */
    private function quoteWith(Address $address, float $baseSubtotal): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getShippingAddress', 'collectTotals'])
            ->addMethods(['getBaseSubtotal', 'setTotalsCollectedFlag'])
            ->getMock();
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getBaseSubtotal')->willReturn($baseSubtotal);

        return $quote;
    }

    /**
     * An Address mock answering getData() for the fee key and the magic setCollectShippingRates().
     */
    private function address(float $feeBaseAmount): Address
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->addMethods(['setCollectShippingRates'])
            ->getMock();
        $address->method('getData')->with(self::FEE_KEY)->willReturn($feeBaseAmount);

        return $address;
    }

    private function proposal(float $grandTotal): ProposalInterface
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getGrandTotal')->willReturn($grandTotal);

        return $proposal;
    }
}
