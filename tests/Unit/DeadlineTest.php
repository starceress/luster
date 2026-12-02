<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\Deadline;
use PHPUnit\Framework\TestCase;

final class DeadlineTest extends TestCase
{
    private float $now = 1000.0;

    public function testRemainingCountsDownWithTheClock(): void
    {
        $deadline = new Deadline(20.0, $this->clock());

        self::assertEqualsWithDelta(20.0, $deadline->remaining(), 0.0001);

        $this->now += 7.5;
        self::assertEqualsWithDelta(12.5, $deadline->remaining(), 0.0001);
    }

    public function testRemainingNeverGoesBelowZero(): void
    {
        $deadline = new Deadline(5.0, $this->clock());

        $this->now += 30.0;

        self::assertSame(0.0, $deadline->remaining());
        self::assertFalse($deadline->allows(0.001));
    }

    public function testAllowsIsTrueUpToExactlyWhatIsLeft(): void
    {
        $deadline = new Deadline(10.0, $this->clock());
        $this->now += 8.0;

        self::assertTrue($deadline->allows(2.0), 'exactly two seconds left still allows two');
        self::assertFalse($deadline->allows(2.001));
    }

    public function testZeroOrNegativeSecondsHaveAlreadyPassed(): void
    {
        self::assertSame(0.0, (new Deadline(0.0, $this->clock()))->remaining());
        self::assertSame(0.0, (new Deadline(-4.0, $this->clock()))->remaining());
        self::assertTrue((new Deadline(-4.0, $this->clock()))->allows(0.0));
        self::assertFalse((new Deadline(-4.0, $this->clock()))->allows(0.5));
    }

    public function testTheRealClockMovesForward(): void
    {
        $deadline = new Deadline(60.0);

        $first = $deadline->remaining();
        usleep(20_000);
        $second = $deadline->remaining();

        self::assertLessThanOrEqual(60.0, $first);
        self::assertLessThan($first, $second);
        self::assertGreaterThan(55.0, $second);
    }

    /** @return \Closure(): float */
    private function clock(): \Closure
    {
        return fn(): float => $this->now;
    }
}
