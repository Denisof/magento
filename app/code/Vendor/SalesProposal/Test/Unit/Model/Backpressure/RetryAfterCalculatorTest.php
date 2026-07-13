<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Test\Unit\Model\Backpressure;

use PHPUnit\Framework\TestCase;
use Vendor\SalesProposal\Model\Backpressure\RetryAfterCalculator;

/**
 * The wait a throttled client is told to observe is the distance to the end of the current window slot
 * — the same boundary core keys its counter on. Asserted at the boundary and mid-slot.
 */
class RetryAfterCalculatorTest extends TestCase
{
    private RetryAfterCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new RetryAfterCalculator();
    }

    /**
     * Mid-slot, the wait is period minus how far into the slot we are.
     */
    public function testMidSlotReturnsSecondsToSlotEnd(): void
    {
        // now % 60 == 25, so 35s remain in the slot.
        self::assertSame(35, $this->calculator->secondsUntilSlotEnd(60, 25));
    }

    /**
     * On a slot boundary the wait is a full period, never 0 or negative — a client must not be told to
     * retry immediately into a window that is already spent.
     */
    public function testSlotBoundaryReturnsAFullPeriod(): void
    {
        // 3600 is an exact multiple of the period, remainder 0.
        self::assertSame(3600, $this->calculator->secondsUntilSlotEnd(3600, 3600));
    }

    /**
     * The last second of a slot yields 1, the smallest positive wait.
     */
    public function testLastSecondOfSlotReturnsOne(): void
    {
        self::assertSame(1, $this->calculator->secondsUntilSlotEnd(60, 59));
    }

    /**
     * A non-positive period is a misconfiguration the caller must be able to skip, not divide by.
     */
    public function testNonPositivePeriodYieldsZeroInsteadOfDividingByZero(): void
    {
        self::assertSame(0, $this->calculator->secondsUntilSlotEnd(0, 12345));
        self::assertSame(0, $this->calculator->secondsUntilSlotEnd(-1, 12345));
    }
}
