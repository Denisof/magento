<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Total\Quote;

use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Api\Data\ShippingInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Sales\Total\Quote\CommonTaxCollector;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Fee;
use Vendor\SalesProposal\Model\Total\Quote\ProposalFee;
use Vendor\SalesProposalApi\Api\Data\FeeInterface;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * The fee segment: what it charges, what it charges TWICE (nothing), and what it costs the rest of
 * the shop (nothing).
 *
 * Three things are being defended here.
 *
 * 1. IDEMPOTENCE. A quote is collected many times per checkout. A collector that accumulates turns a
 *    EUR 25 fee into EUR 75 by the time the order is placed — and FR-6's verification would then
 *    abort the activation of a perfectly good offer. The three-run test is the one that would have
 *    caught it.
 * 2. THE ORDINARY CART. Every cart in the shop runs this collector. It must set nothing, touch
 *    nothing and display nothing for a cart that is not a materialized quote.
 * 3. THE TAX SEAM. We hand the tax engine an amount and a tax class on the ADDRESS, and never
 *    compute a cent of tax ourselves.
 */
class ProposalFeeTest extends TestCase
{
    /**
     * The display currency is worth half the base currency in these tests: a 2x rate, so an amount
     * and a base amount that were accidentally swapped cannot pass.
     */
    private const RATE = 2.0;

    private const QUOTE_ID = 77;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * The taxables actually sitting on the address, as the collector left them.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $addressTaxables = [];

    /**
     * How many times the collector wrote the address's associated taxables.
     */
    private int $taxablesWrites = 0;

    private ProposalFee $collector;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);

        $priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $priceCurrency->method('convert')->willReturnCallback(
            static fn ($amount): float => (float)$amount * self::RATE
        );
        $priceCurrency->method('round')->willReturnCallback(
            static fn ($price): float => round((float)$price, 2)
        );

        $this->collector = new ProposalFee($this->proposalRepository, $priceCurrency);
    }

    /**
     * THE MONEY BUG. Three collect() runs on the same quote — shipping estimate, payment step, place
     * order — and the fee is the same fee each time, not two of it and then three of it.
     *
     * Asserted on the exact value, not on "it did not grow": a collector that assigns a wrong-but-
     * stable number is also broken, and this test refuses both.
     */
    public function testCollectingThreeTimesChargesTheFeeExactlyOnce(): void
    {
        $this->givenProposalWithFees([new Fee('Pallet deposit', 25.0, 2)]);

        $total = $this->total();
        $quote = $this->quote();
        $assignment = $this->shippingAssignment();

        for ($run = 1; $run <= 3; $run++) {
            $this->collector->collect($quote, $assignment, $total);

            self::assertSame(
                25.0,
                $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE),
                sprintf('Run %d: the base fee accumulated instead of being assigned.', $run)
            );
            self::assertSame(
                50.0,
                $total->getTotalAmount(ProposalFee::COLLECTOR_CODE),
                sprintf('Run %d: the display fee accumulated instead of being assigned.', $run)
            );
            self::assertCount(
                1,
                $this->addressTaxables,
                sprintf('Run %d: the fee was declared to the tax engine more than once.', $run)
            );
        }
    }

    /**
     * The ordinary cart — nearly every cart in the shop — pays for ONE request-cached lookup whose
     * negative answer is itself cached (ADR-005), and for nothing else: no fee, no taxable on the
     * address, no line in the totals.
     */
    public function testAnOrdinaryCartIsLeftCompletelyAlone(): void
    {
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn(null);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertSame(0, $total->getTotalAmount(ProposalFee::COLLECTOR_CODE));
        self::assertSame(0, $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE));
        self::assertSame(0, $this->taxablesWrites, 'An ordinary cart\'s associated taxables were touched.');
        self::assertNull($this->collector->fetch($this->quote(), $total), 'An ordinary cart got a fee line.');
    }

    /**
     * A negotiated offer that carries no fee gets no segment at all — not an empty EUR 0.00 line that
     * every customer then has to ignore.
     */
    public function testAProposalWithNoFeesProducesNoSegment(): void
    {
        $this->givenProposalWithFees([]);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertSame(0, $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE));
        self::assertSame(0, $this->taxablesWrites);
        self::assertNull($this->collector->fetch($this->quote(), $total));
    }

    /**
     * THE TAX SEAM. Each fee reaches the tax engine as an associated taxable ON THE ADDRESS — the
     * seam Tax::mapQuoteExtraTaxables() reads — carrying its amount, its base amount and its tax
     * class, and no tax. WEEE hangs its taxables off items because a WEEE fee belongs to a product; a
     * pallet deposit belongs to the offer and has no item to hang it on.
     */
    public function testEachFeeIsDeclaredToTheTaxEngineOnTheAddress(): void
    {
        $this->givenProposalWithFees([
            new Fee('Pallet deposit', 25.0, 2),
            new Fee('Rush handling', 10.5, 4),
        ]);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertCount(2, $this->addressTaxables);

        $deposit = $this->addressTaxables[0];
        self::assertSame('salesproposal_fee', $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE]);
        self::assertSame('salesproposal_fee_0', $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE]);
        self::assertSame(50.0, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE]);
        self::assertSame(25.0, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE]);
        self::assertSame(1, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_QUANTITY]);
        self::assertSame(2, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID]);
        self::assertFalse($deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_PRICE_INCLUDES_TAX]);
        self::assertNull($deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_ASSOCIATION_ITEM_CODE]);

        $rush = $this->addressTaxables[1];
        self::assertSame('salesproposal_fee_1', $rush[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE]);
        self::assertSame(21.0, $rush[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE]);
        self::assertSame(10.5, $rush[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE]);
        self::assertSame(4, $rush[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID]);

        // The whole segment is the sum of the fees, in both currencies.
        self::assertSame(35.5, $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE));
        self::assertSame(71.0, $total->getTotalAmount(ProposalFee::COLLECTOR_CODE));
    }

    /**
     * A second collect() does not declare the same fees to the tax engine a second time — they would
     * be taxed twice, and the tax would grow with every step of the checkout. Our own taxables are
     * stripped first; ANOTHER module's (a WEEE fee, say) are left exactly where they were.
     */
    public function testASecondCollectRebuildsOurTaxablesAndPreservesForeignOnes(): void
    {
        $foreign = [
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE => 'weee',
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE => 'weee_recycling',
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE => 3.0,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE => 1.5,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_QUANTITY => 1,
            CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID => 2,
        ];
        $this->addressTaxables = [$foreign];

        $this->givenProposalWithFees([
            new Fee('Pallet deposit', 25.0, 2),
            new Fee('Rush handling', 10.5, 4),
        ]);

        $quote = $this->quote();
        $assignment = $this->shippingAssignment();
        $total = $this->total();

        $this->collector->collect($quote, $assignment, $total);
        $this->collector->collect($quote, $assignment, $total);

        self::assertCount(3, $this->addressTaxables, 'The fees were declared twice over.');
        self::assertSame($foreign, $this->addressTaxables[0], 'Another module\'s taxable was thrown away.');
        self::assertSame(
            ['salesproposal_fee_0', 'salesproposal_fee_1'],
            [
                $this->addressTaxables[1][CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE],
                $this->addressTaxables[2][CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE],
            ]
        );
    }

    /**
     * A fee with tax class 0 ("None") is charged and DECLARED — with class 0 — not quietly skipped.
     * Core then taxes it at nothing. Skipping it here would be this module deciding the tax, which is
     * exactly the thing it does not do.
     */
    public function testAFeeWithNoTaxClassIsStillChargedAndStillDeclared(): void
    {
        $this->givenProposalWithFees([new Fee('Administration charge', 12.0, 0)]);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertSame(12.0, $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE));
        self::assertCount(1, $this->addressTaxables, 'An untaxed fee was not declared to the tax engine.');
        self::assertSame(
            0,
            $this->addressTaxables[0][CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID]
        );
    }

    /**
     * CURRENCY. `base_amount` is the snapshot the offer was written with (ADR-002); `amount` is that
     * snapshot converted for display — the same rule FR-6 applies to the item prices, so the fee and
     * the items cannot disagree about which currency they are in.
     */
    public function testTheBaseAmountIsTheSnapshotAndTheAmountIsConverted(): void
    {
        $this->givenProposalWithFees([new Fee('Pallet deposit', 25.0, 2)]);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertSame(25.0, $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE), 'The snapshot was converted.');
        self::assertSame(50.0, $total->getTotalAmount(ProposalFee::COLLECTOR_CODE), 'The display amount was not.');
    }

    /**
     * The customer reads the NEGOTIATED label. "Pallet deposit" and "Fee" are two different
     * conversations with the business.
     */
    public function testFetchCarriesTheNegotiatedLabelsAndTheSummedValue(): void
    {
        $this->givenProposalWithFees([
            new Fee('Pallet deposit', 25.0, 2),
            new Fee('Rush handling', 10.5, 4),
        ]);

        $total = $this->total();
        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        $segment = $this->collector->fetch($this->quote(), $total);

        self::assertIsArray($segment);
        self::assertSame(ProposalFee::COLLECTOR_CODE, $segment['code']);
        self::assertSame('Pallet deposit, Rush handling', $segment['title']);
        self::assertSame(71.0, $segment['value']);
        self::assertSame(
            [
                [FeeInterface::LABEL => 'Pallet deposit', FeeInterface::AMOUNT => 50.0, 'base_amount' => 25.0],
                [FeeInterface::LABEL => 'Rush handling', FeeInterface::AMOUNT => 21.0, 'base_amount' => 10.5],
            ],
            $segment['fees'],
            'The per-fee breakdown must travel with the segment, or the line cannot be itemised.'
        );
    }

    /**
     * A cart that has never been saved has no id to ask about, so nothing is asked.
     */
    public function testAQuoteWithNoIdAsksTheRepositoryNothing(): void
    {
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');

        $total = $this->total();

        $this->collector->collect($this->quote(null), $this->shippingAssignment(), $total);

        self::assertNull($this->collector->fetch($this->quote(null), $total));
    }

    /**
     * Put a proposal carrying the given fees behind getByQuoteId().
     *
     * @param FeeInterface[] $fees
     */
    private function givenProposalWithFees(array $fees): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getFees')->willReturn($fees);

        $this->proposalRepository->method('getByQuoteId')->with(self::QUOTE_ID)->willReturn($proposal);
    }

    /**
     * The real Total: its assign-vs-accumulate semantics ARE the subject of the idempotence test, so
     * it cannot be a mock that records intentions.
     */
    private function total(): Total
    {
        return new Total([], new Json());
    }

    /**
     * @return Quote&MockObject
     */
    private function quote(?int $quoteId = self::QUOTE_ID): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('getStore')->willReturn($this->createMock(Store::class));

        return $quote;
    }

    /**
     * A shipping assignment over an address that really holds the taxables written to it.
     *
     * getAssociatedTaxables()/setAssociatedTaxables() are DataObject magic methods, so they have to be
     * added to the double explicitly — and they are backed by real storage, because "what is on the
     * address after the second run" is the question being asked.
     */
    private function shippingAssignment(): ShippingAssignmentInterface
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->addMethods(['getAssociatedTaxables', 'setAssociatedTaxables'])
            ->getMock();

        $address->method('getAssociatedTaxables')->willReturnCallback(
            fn (): array => $this->addressTaxables
        );
        $address->method('setAssociatedTaxables')->willReturnCallback(
            function (array $taxables) use ($address): Address {
                $this->addressTaxables = $taxables;
                $this->taxablesWrites++;

                return $address;
            }
        );

        $shipping = $this->createMock(ShippingInterface::class);
        $shipping->method('getAddress')->willReturn($address);

        $assignment = $this->createMock(ShippingAssignmentInterface::class);
        $assignment->method('getShipping')->willReturn($shipping);

        return $assignment;
    }
}
