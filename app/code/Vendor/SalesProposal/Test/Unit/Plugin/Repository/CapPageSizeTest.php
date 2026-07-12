<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Repository;

use Magento\Framework\Api\SearchCriteriaInterface;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Repository\CapPageSize;
use Vendor\SalesProposalApi\Api\ProposalRepositoryInterface;

/**
 * No caller names the size of the page they get.
 *
 * The cap sits on the repository rather than on the query service because the sales-plane list route
 * binds straight to the repository and would sail past a check anywhere else — the same mistake the
 * expiry projection made, and the same fix. A rate limiter counts requests; it says nothing about the
 * cost of one enormous one.
 */
class CapPageSizeTest extends TestCase
{
    private CapPageSize $plugin;

    /**
     * @var ProposalRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private ProposalRepositoryInterface $repository;

    protected function setUp(): void
    {
        $this->plugin = new CapPageSize();
        $this->repository = $this->createMock(ProposalRepositoryInterface::class);
    }

    /**
     * A million rows is not a page, and asking for one must not be answered with a million rows.
     */
    public function testAnOutrageousPageIsClampedToTheMaximum(): void
    {
        $criteria = $this->createMock(SearchCriteriaInterface::class);
        $criteria->method('getPageSize')->willReturn(1000000);
        $criteria->expects(self::once())
            ->method('setPageSize')
            ->with(CapPageSize::MAX_PAGE_SIZE);

        $this->plugin->beforeGetList($this->repository, $criteria);
    }

    /**
     * Clamped, never refused: a client asking for too much wants data, not an error it has no idea how
     * to handle. A page a real client would ask for is passed through untouched.
     */
    public function testAPageARealClientWouldAskForIsLeftAlone(): void
    {
        $criteria = $this->createMock(SearchCriteriaInterface::class);
        $criteria->method('getPageSize')->willReturn(50);
        $criteria->expects(self::never())->method('setPageSize');

        [$returned] = $this->plugin->beforeGetList($this->repository, $criteria);

        self::assertSame($criteria, $returned);
    }

    /**
     * An unset page size keeps Magento's own default, which is already bounded — the plugin does not
     * invent a page for a caller who did not ask for one.
     */
    public function testAnUnsetPageSizeIsNotInvented(): void
    {
        $criteria = $this->createMock(SearchCriteriaInterface::class);
        $criteria->method('getPageSize')->willReturn(null);
        $criteria->expects(self::never())->method('setPageSize');

        $this->plugin->beforeGetList($this->repository, $criteria);
    }

    /**
     * The boundary itself is allowed through: the cap is a maximum, not a forbidden value.
     */
    public function testTheMaximumItselfIsAllowed(): void
    {
        $criteria = $this->createMock(SearchCriteriaInterface::class);
        $criteria->method('getPageSize')->willReturn(CapPageSize::MAX_PAGE_SIZE);
        $criteria->expects(self::never())->method('setPageSize');

        $this->plugin->beforeGetList($this->repository, $criteria);
    }
}
