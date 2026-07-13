<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\ViewModel;

use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalHyva\Model\CartLockStatus;
use Vendor\SalesProposalHyva\ViewModel\IsCartLocked;

/**
 * The banner ViewModel is a thin delegate over CartLockStatus: it decides nothing, projects the
 * locking proposal into template-ready values, and answers safe empty values for a regular cart so
 * the banner template renders nothing at all.
 */
class IsCartLockedTest extends TestCase
{
    private const PROPOSAL_ID = 7;

    private CartLockStatus&MockObject $cartLockStatus;

    private UrlInterface&MockObject $url;

    private IsCartLocked $viewModel;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->cartLockStatus = $this->createMock(CartLockStatus::class);
        $this->url = $this->createMock(UrlInterface::class);

        $this->viewModel = new IsCartLocked($this->cartLockStatus, $this->url);
    }

    /**
     * @return void
     */
    public function testProjectsTheLockingProposalForTheBanner(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);
        $proposal->method('getName')->willReturn('Q3 volume deal');

        $this->cartLockStatus->method('isLocked')->willReturn(true);
        $this->cartLockStatus->method('getLockingProposal')->willReturn($proposal);
        $this->url->method('getUrl')
            ->with('salesproposal/proposal/view', ['proposal_id' => self::PROPOSAL_ID])
            ->willReturn('https://example.test/salesproposal/proposal/view/proposal_id/7/');

        self::assertTrue($this->viewModel->isLocked());
        self::assertSame(self::PROPOSAL_ID, $this->viewModel->getProposalId());
        self::assertSame('Q3 volume deal', $this->viewModel->getProposalName());
        self::assertSame(
            'https://example.test/salesproposal/proposal/view/proposal_id/7/',
            $this->viewModel->getProposalUrl()
        );
    }

    /**
     * @return void
     */
    public function testAnUnlockedCartAnswersSafeEmptyValues(): void
    {
        $this->cartLockStatus->method('isLocked')->willReturn(false);
        $this->cartLockStatus->method('getLockingProposal')->willReturn(null);
        $this->url->expects(self::never())->method('getUrl');

        self::assertFalse($this->viewModel->isLocked());
        self::assertNull($this->viewModel->getProposalId());
        self::assertSame('', $this->viewModel->getProposalName());
        self::assertSame('', $this->viewModel->getProposalUrl());
    }
}
