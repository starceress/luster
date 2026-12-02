<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 A point in time that some work has to be finished by. Unlike a budget, which
 only stops new work from starting, a deadline is handed down to every step,
 so each one can see how much time is left and fit itself into it.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * An end time on a clock that only goes forward.
 *
 * The default clock is hrtime(), the same one the scheduled-checks runner uses
 * for its budget: unlike time() or microtime(), it never jumps when the server's
 * clock is corrected, so a deadline can't suddenly pass early or late.
 *
 * Tests pass their own clock (a closure returning seconds as a float) and move it
 * on by hand.
 */
final class Deadline
{
    /** @var \Closure(): float seconds on a clock that only goes forward */
    private readonly \Closure $clock;

    private readonly float $endsAt;

    /**
     * @param float                  $seconds  How long from now. Zero or less means it has already passed.
     * @param (\Closure(): float)|null $clock  Defaults to hrtime().
     */
    public function __construct(float $seconds, ?\Closure $clock = null)
    {
        $this->clock  = $clock ?? static fn(): float => hrtime(true) / 1e9;
        $this->endsAt = ($this->clock)() + max(0.0, $seconds);
    }

    /** Seconds left before the deadline; never below zero. */
    public function remaining(): float
    {
        return max(0.0, $this->endsAt - ($this->clock)());
    }

    /** Whether at least $seconds are left, so something that needs that long may start. */
    public function allows(float $seconds): bool
    {
        return $this->remaining() >= $seconds;
    }
}
