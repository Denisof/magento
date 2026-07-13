<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;
use Vendor\SalesProposalHyva\Model\CartLockStatus;

/**
 * The single read-side projection of the lock mirrors the guard's rule exactly: locked iff the
 * session quote is linked to a proposal in the activated status. Anything else — no quote in the
 * session, no linkage, an ordered proposal whose transaction completed — is an unlocked cart, and
 * the derived answer is resolved once per request.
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
    public function testAnActivatedLinkedProposalLocksTheCart(): void
    {
        $proposal = $this->proposalInStatus(ProposalInterface::STATUS_ACTIVATED);
        $this->primeSessionQuote(self::QUOTE_ID, $proposal);

        self::assertTrue($this->cartLockStatus->isLocked());
        self::assertSame($proposal, $this->cartLockStatus->getLockingProposal());
    }

    /**
     * @return void
     */
    public function testNoQuoteInTheSessionIsUnlockedWithoutALookup(): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn(null);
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
    public function testAnOrderedProposalNoLongerLocksTheCart(): void
    {
        $this->primeSessionQuote(self::QUOTE_ID, $this->proposalInStatus(ProposalInterface::STATUS_ORDERED));

        self::assertFalse($this->cartLockStatus->isLocked());
        self::assertNull($this->cartLockStatus->getLockingProposal());
    }

    /**
     * @return void
     */
    public function testTheAnswerIsDerivedOncePerRequest(): void
    {
        $proposal = $this->proposalInStatus(ProposalInterface::STATUS_ACTIVATED);
        $this->checkoutSession->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $this->proposalRepository->expects(self::once())
            ->method('getByQuoteId')
            ->with(self::QUOTE_ID)
            ->willReturn($proposal);

        self::assertTrue($this->cartLockStatus->isLocked());
        self::assertSame($proposal, $this->cartLockStatus->getLockingProposal());
        self::assertTrue($this->cartLockStatus->isLocked());
    }

    /**
     * @param int $quoteId
     * @param ProposalInterface|null $proposal
     * @return void
     */
    private function primeSessionQuote(int $quoteId, ?ProposalInterface $proposal): void
    {
        $this->checkoutSession->method('getQuoteId')->willReturn($quoteId);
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
