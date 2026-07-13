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
 * The fee segment: what it charges, what it declares to the tax engine TWICE (nothing), and what it
 * costs the rest of the shop (nothing).
 *
 * Three things are being defended here.
 *
 * 1. IDEMPOTENCE, AND WHERE IT ACTUALLY LIVES. A quote is collected many times per checkout, and the
 *    hazard is NOT the fee amount: TotalsCollector::collectAddressTotals() builds a FRESH Total for
 *    every pass and AbstractTotal::collect() assigns zero to our segment of it, so the amount cannot
 *    accumulate no matter what this collector does. The ADDRESS, however, survives every pass — and
 *    so does its associated_taxables array. Appending our taxables without stripping the previous
 *    ones would declare the same fee to the tax engine once per pass and MULTIPLY THE TAX on it.
 *    That is the money bug, and the three-pass test below is the one that catches it.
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
     * THE MONEY BUG, TESTED WHERE IT ACTUALLY LIVES — the tax engine, not the fee amount.
     *
     * Set up exactly as production is: three collect passes over ONE quote and ONE address (shipping
     * estimate, payment step, place order), each pass handed a FRESH Total, because that is precisely
     * what TotalsCollector::collectAddressTotals() does — it builds a new Total from the factory on
     * every pass. Anything that survives a pass survives it on the ADDRESS.
     *
     * The amount assertions are the cheap half, and they are honest about being cheap: the framework
     * guarantees them (a fresh Total, zeroed by AbstractTotal::collect()), so they would hold even if
     * this collector accumulated. They are here to catch a wrong-but-stable number, not accumulation.
     *
     * The assertion that BITES is the last one. `associated_taxables` lives on the address, which is
     * reused across all three passes; a collector that appends its taxables instead of rebuilding them
     * would hand the tax engine two pallet deposits after the second pass and three after the third,
     * and the customer would be charged the TAX on a EUR 25 fee three times over. Exactly one taxable
     * per fee, after three passes, is the invariant that keeps the tax honest.
     */
    public function testThreeCollectPassesDeclareTheFeeToTheTaxEngineExactlyOnce(): void
    {
        $this->givenProposalWithFees([new Fee('Pallet deposit', 25.0, 2)]);

        // One quote, one address — reused across the passes, as in a real checkout.
        $quote = $this->quote();
        $assignment = $this->shippingAssignment();

        for ($pass = 1; $pass <= 3; $pass++) {
            // A NEW Total per pass: TotalsCollector::collectAddressTotals() creates one every time.
            $total = $this->total();

            $this->collector->collect($quote, $assignment, $total);

            self::assertSame(
                25.0,
                $total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE),
                sprintf('Pass %d: the base fee is not the single negotiated fee.', $pass)
            );
            self::assertSame(
                50.0,
                $total->getTotalAmount(ProposalFee::COLLECTOR_CODE),
                sprintf('Pass %d: the display fee is not the single negotiated fee.', $pass)
            );

            self::assertCount(
                1,
                $this->addressTaxables,
                sprintf(
                    'Pass %d: the address carries %d taxables for ONE fee. The fee has been declared to '
                    . 'the tax engine once per collect pass, and its tax will be charged that many times.',
                    $pass,
                    count($this->addressTaxables)
                )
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
     * THE BILLING ADDRESS IS CHARGED NOTHING — and this is a money bug, not a tidiness one.
     *
     * TotalsCollector::collect() runs every collector over EVERY address of the quote and then SUMS
     * each address's grand total into the quote's. A physical quote has two addresses, and the billing
     * one carries no items: its shipping assignment is empty. A collector that writes the fee there as
     * well is a collector that charges it TWICE — and base_subtotal, which FR-6 pins, does not move, so
     * the verification passes and the overcharge ships to the customer.
     *
     * Every core collector that handles money guards this the same way, on the assignment's items
     * rather than on the address type: Subtotal, Tax, Shipping, and SalesRule's Discount. The guard is
     * on the items because a VIRTUAL quote has no shipping address at all and hangs its items off the
     * billing one — an address-type check would then charge nothing to anybody.
     */
    public function testTheBillingAddressOfAPhysicalQuoteIsChargedNothing(): void
    {
        $this->givenProposalWithFees([new Fee('Pallet deposit', 25.0, 2)]);

        $total = $this->total();

        // The billing address's assignment: no items on it, because the goods are on the shipping one.
        $this->collector->collect($this->quote(), $this->shippingAssignment([]), $total);

        // Zero, and cast rather than asserted identical: the 0 on the segment is the one
        // AbstractTotal::collect() wrote when it reset us, and core resets with an INT.
        self::assertEqualsWithDelta(0.0, (float)$total->getBaseTotalAmount(ProposalFee::COLLECTOR_CODE), 0.001);
        self::assertEqualsWithDelta(0.0, (float)$total->getTotalAmount(ProposalFee::COLLECTOR_CODE), 0.001);
        self::assertSame([], $this->addressTaxables, 'Nothing is declared to the tax engine there either.');
        self::assertNull(
            $this->collector->fetch($this->quote(), $total),
            'And there is no second fee line to render on the billing address.'
        );
    }

    /**
     * THE TAX SEAM, KEY BY KEY. This is the entire contract between this module and the tax engine:
     * an amount, a quantity, a tax class — and no tax. Asserted as a WHOLE-ARRAY equality, so a key
     * that is missing, misspelled or quietly added is a failure; the tax engine reads this array by
     * key, and a key it cannot find is a fee it taxes wrongly or not at all.
     *
     * `price_includes_tax` is false because the negotiated amounts of this module are ex-tax by
     * definition (ADR-012), whatever the catalog's price display is set to; declaring them tax-
     * inclusive would make core BACK OUT a tax that was never in the number, and undercharge.
     * `association_item_code` is null because a pallet deposit belongs to the offer, not to any line
     * of it — which is why these taxables hang off the ADDRESS, the seam
     * Tax::mapQuoteExtraTaxables() reads, and not off an item as WEEE's do.
     */
    public function testTheDeclaredTaxableCarriesTheFeesAmountQuantityAndTaxClassAndNoTax(): void
    {
        $this->givenProposalWithFees([new Fee('Pallet deposit', 25.0, 7)]);

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $this->total());

        self::assertCount(1, $this->addressTaxables);
        self::assertSame(
            [
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TYPE => 'salesproposal_fee',
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE => 'salesproposal_fee_0',
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE => 50.0,
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE => 25.0,
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_QUANTITY => 1,
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID => 7,
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_PRICE_INCLUDES_TAX => false,
                CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_ASSOCIATION_ITEM_CODE => null,
            ],
            $this->addressTaxables[0]
        );
    }

    /**
     * Several fees are several taxables, each with ITS OWN tax class — a taxable pallet deposit and a
     * zero-rated handling charge are not averaged into one line the tax engine has to guess at — and
     * each with a distinct code, or core would map two fees onto one taxable and tax one of them.
     * The segment itself is their sum, in both currencies.
     */
    public function testEveryFeeIsDeclaredSeparatelyAndTheSegmentIsTheirSum(): void
    {
        $this->givenProposalWithFees([
            new Fee('Pallet deposit', 25.0, 2),
            new Fee('Rush handling', 10.5, 4),
        ]);

        $total = $this->total();

        $this->collector->collect($this->quote(), $this->shippingAssignment(), $total);

        self::assertCount(2, $this->addressTaxables);

        $deposit = $this->addressTaxables[0];
        self::assertSame('salesproposal_fee_0', $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_CODE]);
        self::assertSame(50.0, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_UNIT_PRICE]);
        self::assertSame(25.0, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_BASE_UNIT_PRICE]);
        self::assertSame(2, $deposit[CommonTaxCollector::KEY_ASSOCIATED_TAXABLE_TAX_CLASS_ID]);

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
     * We strip OUR taxables between passes; we do not strip ANYONE ELSE'S.
     *
     * The three-pass test above proves we rebuild our own taxables rather than piling them up. It
     * cannot prove we rebuild them SURGICALLY — a collector that simply cleared the whole array would
     * satisfy it completely, while silently untaxing the WEEE fee the module next door had declared on
     * the same address. That is the half this test owns: after a re-collect, a foreign taxable is still
     * there, byte for byte, and ours have been rebuilt around it.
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
        // A Phrase OBJECT, and that is load-bearing (live-testing finding): TotalsConverter keeps a
        // segment title only when it can ->render() it — a plain string reaches the storefront as ''.
        self::assertInstanceOf(\Magento\Framework\Phrase::class, $segment['title']);
        self::assertSame('Pallet deposit, Rush handling', $segment['title']->render());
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
     * A real Total, not a mock that records intentions: the amounts are read back out of it, and
     * `parent::collect()`'s zeroing of our segment has to really happen for these tests to mean
     * anything.
     *
     * Called ONCE PER COLLECT PASS, never shared between passes — TotalsCollector::collectAddressTotals()
     * creates a new one from the total factory every time it collects, and a test that reuses a single
     * Total across passes is testing a lifecycle the framework does not have.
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
     *
     * The assignment CARRIES AN ITEM, and that is not decoration. TotalsCollector runs every collector
     * over every address of the quote, and the billing address of a physical quote has an empty
     * assignment; a collector that ignores the assignment's items writes the fee there too and the
     * customer is charged it twice (testTheBillingAddressOfAPhysicalQuoteIsChargedNothing). An
     * assignment with no items is not the normal case — it is the second address.
     *
     * @param array<int, mixed> $items
     */
    private function shippingAssignment(array $items = ['an item']): ShippingAssignmentInterface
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
        $assignment->method('getItems')->willReturn($items);

        return $assignment;
    }
}
