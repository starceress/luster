<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

/**
 * How long a speed test allows. GitHub's runners keep a steady speed, so there each test
 * keeps its own limit and a small slowdown fails it. Other computers can run several
 * times slower for a while (a throttled processor, a virus scanner, a full run beside
 * it), so there a test allows ten seconds: still far under the minutes a check takes
 * when its work grows out of hand, which is what these tests are there to catch.
 */
final class SpeedLimit
{
    public const ELSEWHERE = 10.0;

    public static function seconds(float $onGitHub): float
    {
        return getenv('GITHUB_ACTIONS') === 'true' ? $onGitHub : max($onGitHub, self::ELSEWHERE);
    }
}
