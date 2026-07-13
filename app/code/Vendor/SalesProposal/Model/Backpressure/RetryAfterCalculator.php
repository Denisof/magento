<?php

declare(strict_types=1);

namespace Vendor\SalesProposal\Model\Backpressure;

/**
 * The seconds a throttled client should wait — computed from the clock and the window alone, no Redis.
 *
 * The value is the distance to the end of the current window slot, which is exactly the slot boundary
 * core keys the counter on: core computes remainder = t % period and timeSlot = t − remainder, so the
 * slot ends at t + (period − remainder). Under sliding-window smoothing capacity may free slightly
 * earlier, so this upper bound never under-promises. Pure arithmetic; the caller supplies the clock,
 * which keeps the math a table-test.
 */
class RetryAfterCalculator
{
    /**
     * Seconds from now until the current window slot ends.
     *
     * At a slot boundary (now % period == 0) the result is a full period, never 0 or negative. A
     * non-positive period is a misconfiguration the caller must not divide by; it yields 0 so the
     * caller can skip the header rather than crash.
     *
     * @param int $period Window length in seconds.
     * @param int $now Current GMT timestamp.
     * @return int
     */
    public function secondsUntilSlotEnd(int $period, int $now): int
    {
        if ($period <= 0) {
            return 0;
        }

        return $period - ($now % $period);
    }
}
