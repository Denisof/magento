<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Plugin\Quote;

use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Plugin\Quote\GuardCartMerge;
use Vendor\SalesProposalApi\Api\CartLockGuardInterface;
use Vendor\SalesProposalApi\Api\CartLockOperation;
use Vendor\SalesProposalApi\Api\Exception\ProposalLockedException;

/**
 * The merge plugin is delegation and nothing else — and the fact under test is WHICH quote it guards:
 * the TARGET ($subject, whose composition a merge would rewrite), never the source, which core only
 * reads. The lock decision itself is proven against the guard.
 */
class GuardCartMergeTest extends TestCase
{
    private const TARGET_ID = 91;

    /**
     * @var CartLockGuardInterface&MockObject
     */
    private CartLockGuardInterface $guard;

    private GuardCartMerge $plugin;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->guard = $this->createMock(CartLockGuardInterface::class);
        $this->plugin = new GuardCartMerge($this->guard);
    }

    /**
     * beforeMerge asks the guard about the TARGET quote under cart_merge and passes the source through.
     */
    public function testBeforeMergeGuardsTheTargetAndReturnsTheSourceUnchanged(): void
    {
        $target = $this->quote(self::TARGET_ID);
        $source = $this->quote(12345);

        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(self::TARGET_ID, CartLockOperation::CART_MERGE);

        self::assertSame([$source], $this->plugin->beforeMerge($target, $source));
    }

    /**
     * An unsaved target quote hands the guard a zero id — the guard's own no-lookup short circuit.
     */
    public function testAnUnsavedTargetPassesZeroToTheGuard(): void
    {
        $this->guard->expects(self::once())
            ->method('assertMutable')
            ->with(0, CartLockOperation::CART_MERGE);

        $this->plugin->beforeMerge($this->quote(null), $this->quote(7));
    }

    /**
     * A locked target's refusal propagates straight out of the seam — the plugin adds no handling.
     */
    public function testBeforeMergePropagatesTheLock(): void
    {
        $this->guard->method('assertMutable')->willThrowException(new ProposalLockedException(__('locked')));

        $this->expectException(ProposalLockedException::class);

        $this->plugin->beforeMerge($this->quote(self::TARGET_ID), $this->quote(7));
    }

    /**
     * A quote mock answering getId() only — all the plugin is allowed to read.
     *
     * @return Quote&MockObject
     */
    private function quote(?int $id): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $quote->method('getId')->willReturn($id);

        return $quote;
    }
}
