<?php

declare(strict_types=1);

namespace Vendor\SalesProposalHyva\Test\Unit\CustomerData;

use Magento\Framework\UrlInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposalApi\Api\Data\ProposalInterface;
use Vendor\SalesProposalHyva\CustomerData\ProposalLock;
use Vendor\SalesProposalHyva\Model\CartLockStatus;

/**
 * The section source feeds the FPC-safe minicart badge: a locked cart yields the flag plus the
 * proposal's id and detail URL, an unlocked cart an explicit all-clear payload — the badge never
 * needs server-rendered state in the cached header.
 */
class ProposalLockTest extends TestCase
{
    private const PROPOSAL_ID = 7;

    private CartLockStatus&MockObject $cartLockStatus;

    private UrlInterface&MockObject $url;

    private ProposalLock $sectionSource;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->cartLockStatus = $this->createMock(CartLockStatus::class);
        $this->url = $this->createMock(UrlInterface::class);

        $this->sectionSource = new ProposalLock($this->cartLockStatus, $this->url);
    }

    /**
     * @return void
     */
    public function testALockedCartYieldsTheBadgePayload(): void
    {
        $proposal = $this->createMock(ProposalInterface::class);
        $proposal->method('getEntityId')->willReturn(self::PROPOSAL_ID);

        $this->cartLockStatus->method('getLockingProposal')->willReturn($proposal);
        $this->url->method('getUrl')
            ->with('salesproposal/proposal/view', ['proposal_id' => self::PROPOSAL_ID])
            ->willReturn('https://example.test/salesproposal/proposal/view/proposal_id/7/');

        self::assertSame(
            [
                'is_locked' => true,
                'proposal_id' => self::PROPOSAL_ID,
                'proposal_url' => 'https://example.test/salesproposal/proposal/view/proposal_id/7/',
            ],
            $this->sectionSource->getSectionData()
        );
    }

    /**
     * @return void
     */
    public function testAnUnlockedCartYieldsAnExplicitAllClear(): void
    {
        $this->cartLockStatus->method('getLockingProposal')->willReturn(null);
        $this->url->expects(self::never())->method('getUrl');

        self::assertSame(
            ['is_locked' => false, 'proposal_id' => null, 'proposal_url' => null],
            $this->sectionSource->getSectionData()
        );
    }
}
