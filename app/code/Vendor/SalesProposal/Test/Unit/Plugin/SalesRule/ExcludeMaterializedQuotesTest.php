<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\SalesRule;

use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Item;
use Magento\SalesRule\Model\Quote\Discount;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\SalesRule\ExcludeMaterializedQuotes;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * FR-8: an automatic cart rule must not discount a price the sales side already negotiated down.
 *
 * The failure this prevents is not "the customer saved 10%". It is that the collected total no longer
 * matches the proposal, FR-6's post-flight check aborts the activation (ADR-012), and the customer
 * cannot accept their own offer at all.
 *
 * The other half of the contract is just as important: an ORDINARY cart must come out of this plugin
 * completely untouched — the shop's cart rules are the shop's business.
 */
class ExcludeMaterializedQuotesTest extends TestCase
{
    private const QUOTE_ID = 77;

    /**
     * @var ProposalRepositoryInterface&MockObject
     */
    private ProposalRepositoryInterface $proposalRepository;

    /**
     * @var Discount&MockObject
     */
    private Discount $discount;

    private ExcludeMaterializedQuotes $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);
        $this->discount = $this->createMock(Discount::class);

        $this->plugin = new ExcludeMaterializedQuotes($this->proposalRepository);
    }

    /**
     * EVERY item of a materialized quote is marked not discountable — the flag core's
     * Discount::collect() and SalesRule\Model\Validator both honor. One item left unmarked is one
     * negotiated line discounted twice.
     */
    public function testEveryItemOfAMaterializedQuoteIsMarkedNotDiscountable(): void
    {
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn($this->createMock(ProposalInterface::class));

        $items = [$this->item(), $this->item(), $this->item()];
        foreach ($items as $item) {
            $item->expects(self::once())->method('setNoDiscount')->with(true);
        }

        $this->plugin->beforeCollect(
            $this->discount,
            $this->quote(self::QUOTE_ID, $items),
            $this->shippingAssignment(),
            $this->total()
        );
    }

    /**
     * The ordinary cart — nearly every cart in the shop — is not touched at all. Not "marked false":
     * not touched. Its 10%-off rule is the shop's business, and this module has no opinion about it.
     */
    public function testAnOrdinaryCartHasNoItemTouched(): void
    {
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn(null);

        $item = $this->item();
        $item->expects(self::never())->method('setNoDiscount');

        $this->plugin->beforeCollect(
            $this->discount,
            $this->quote(self::QUOTE_ID, [$item]),
            $this->shippingAssignment(),
            $this->total()
        );
    }

    /**
     * The plugin returns null in both cases: the arguments are unchanged and CORE proceeds. All the
     * resetting, the rule matching and the aggregation stay where they are — we re-implement none of it.
     *
     * What core then does with the flag is core's business, and it is wider than FR-8 asked for: a
     * no_discount item receives NO cart-rule benefit, free shipping included (ADR-012, corrected;
     * proved in Test\Integration\Plugin\SalesRule\ExcludeMaterializedQuotesTest).
     */
    public function testThePluginAlwaysLetsCoreProceed(): void
    {
        $this->proposalRepository->method('getByQuoteId')
            ->willReturnOnConsecutiveCalls($this->createMock(ProposalInterface::class), null);

        $materialized = $this->plugin->beforeCollect(
            $this->discount,
            $this->quote(self::QUOTE_ID, [$this->item()]),
            $this->shippingAssignment(),
            $this->total()
        );
        $ordinary = $this->plugin->beforeCollect(
            $this->discount,
            $this->quote(self::QUOTE_ID, [$this->item()]),
            $this->shippingAssignment(),
            $this->total()
        );

        self::assertNull($materialized, 'A materialized quote must still be collected by core.');
        self::assertNull($ordinary, 'An ordinary cart must still be collected by core.');
    }

    /**
     * A cart that has never been saved has no id to ask about, so nothing is asked.
     */
    public function testAQuoteWithNoIdAsksTheRepositoryNothing(): void
    {
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');

        $item = $this->item();
        $item->expects(self::never())->method('setNoDiscount');

        self::assertNull(
            $this->plugin->beforeCollect(
                $this->discount,
                $this->quote(null, [$item]),
                $this->shippingAssignment(),
                $this->total()
            )
        );
    }

    /**
     * setNoDiscount() is a DataObject magic method, so it has to be added to the double explicitly —
     * and it is the method under test, so it is asserted on, not stubbed away.
     *
     * @return Item&MockObject
     */
    private function item(): Item
    {
        return $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->addMethods(['setNoDiscount'])
            ->getMock();
    }

    /**
     * @param Item[] $items
     * @return Quote&MockObject
     */
    private function quote(?int $quoteId, array $items): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('getAllItems')->willReturn($items);

        return $quote;
    }

    /**
     * @return ShippingAssignmentInterface&MockObject
     */
    private function shippingAssignment(): ShippingAssignmentInterface
    {
        return $this->createMock(ShippingAssignmentInterface::class);
    }

    /**
     * @return Total&MockObject
     */
    private function total(): Total
    {
        return $this->createMock(Total::class);
    }
}
