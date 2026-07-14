<?php

declare(strict_types=1);

namespace Vendor\SalesProposalUi\Test\Unit\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;
use Vendor\SalesProposalUi\Model\CartLockStatus;

/**
 * The single read-side projection of the lock mirrors the guard's rule exactly: locked iff the
 * session quote is linked to a proposal in the enabled status. Anything else — no quote in the
 * session, no linkage, an ordered proposal whose transaction completed — is an unlocked cart, and
 * the derived answer is resolved once per request.
 *
 * Mocks getQuote() (returning a quote mock), never getQuoteId() directly: the real bug this guards
 * against was exactly a class that read getQuoteId() without resolving the quote first, which a
 * getQuoteId()-stubbing test cannot catch since it mocks at the wrong boundary.
 */
class CartLockStatusTest extends TestCase
{
    private const QUOTE_ID = 11;

    private CheckoutSession&MockObject $checkoutSession;

    private ProposalRepositoryInterface&MockObject $proposalRepository;

    private CartLockStatus $cartLockStatus;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->proposalRepository = $this->createMock(ProposalRepositoryInterface::class);

        $this->cartLockStatus = new CartLockStatus($this->checkoutSession, $this->proposalRepository);
    }

    /**
     * @return void
     */
    public function testAnEnabledLinkedProposalLocksTheCart(): void
    {
        $proposal = $this->proposalInStatus(ProposalInterface::STATUS_ENABLED);
        $this->primeSessionQuote(self::QUOTE_ID, $proposal);

        self::assertTrue($this->cartLockStatus->isLocked());
        self::assertSame($proposal, $this->cartLockStatus->getLockingProposal());
    }

    /**
     * @return void
     */
    public function testNoQuoteInTheSessionIsUnlockedWithoutALookup(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn(null);
        $this->checkoutSession->method('getQuote')->willReturn($quote);
        $this->proposalRepository->expects(self::never())->method('getByQuoteId');

        self::assertFalse($this->cartLockStatus->isLocked());
        self::assertNull($this->cartLockStatus->getLockingProposal());
    }

    /**
     * @return void
     */
    public function testAQuoteWithoutAProposalLinkageIsUnlocked(): void
    {
        $this->primeSessionQuote(self::QUOTE_ID, null);

        self::assertFalse($this->cartLockStatus->isLocked());
    }

    /**
     * @return void
     */
    public function testAnOrderedProposalLocksTheRestoredCart(): void
    {
        // INVERTED by bolt 024 (defect B-1): an ordered proposal's quote in the SESSION means core
        // restoreQuote()d it after a failed payment — the retry window — and the read side must
        // report locked exactly as the guard now enforces (one shared LOCKED_STATUSES list).
        $this->primeSessionQuote(self::QUOTE_ID, $this->proposalInStatus(ProposalInterface::STATUS_ORDERED));

        self::assertTrue($this->cartLockStatus->isLocked());
        self::assertNotNull($this->cartLockStatus->getLockingProposal());
    }

    /**
     * @return void
     */
    public function testTheAnswerIsDerivedOncePerRequest(): void
    {
        $proposal = $this->proposalInStatus(ProposalInterface::STATUS_ENABLED);
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $this->checkoutSession->expects(self::once())->method('getQuote')->willReturn($quote);
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn($proposal);

        self::assertTrue($this->cartLockStatus->isLocked());
        self::assertSame($proposal, $this->cartLockStatus->getLockingProposal());
        self::assertTrue($this->cartLockStatus->isLocked());
    }

    /**
     * @return void
     */
    public function testResolvesViaGetQuoteNotGetQuoteIdSoTheAnswerNeverDependsOnRequestOrdering(): void
    {
        $proposal = $this->proposalInStatus(ProposalInterface::STATUS_ENABLED);
        $this->primeSessionQuote(self::QUOTE_ID, $proposal);

        $this->checkoutSession->expects(self::never())->method('getQuoteId');

        self::assertTrue($this->cartLockStatus->isLocked());
    }

    /**
     * @param int $quoteId
     * @param ProposalInterface|null $proposal
     * @return void
     */
    private function primeSessionQuote(int $quoteId, ?ProposalInterface $proposal): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($quoteId);
        $this->checkoutSession->method('getQuote')->willReturn($quote);
        $this->proposalRepository->method('getByQuoteId')->with($quoteId)->willReturn($proposal);
    }

    /**
     * @param string $status
     * @return ProposalInterface&MockObject
     */
    private function proposalInStatus(string $status): ProposalInterface&MockObject
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getStatus')->willReturn($status);

        return $proposal;
    }
}
