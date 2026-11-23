<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\View;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The "Powered by Luster" line (View::attribution()): one per page, from the
 * first embed that asks. HTML drawn only to be thrown away (the compatibility
 * bridge's counts-only draw) mustn't use it up.
 *
 * Each test runs in a process of its own, because the line is remembered with a
 * constant (FL_ATTRIBUTION_LOADED), which can't be undone once it's set.
 */
final class ViewAttributionTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testThePageGetsTheLineOnce(): void
    {
        self::assertStringContainsString('<p class="fl-powered-by">Powered by', View::attribution());
        self::assertSame('', View::attribution());
    }

    #[RunInSeparateProcess]
    public function testADrawInsideWithoutAttributionLeavesTheLineForTheNextEmbed(): void
    {
        $held = View::withoutAttribution(static fn(): array => [
            View::attribution(),
            View::withoutAttribution(static fn(): string => View::attribution()),
            View::attribution(),
        ]);

        self::assertSame(['', '', ''], $held);
        self::assertFalse(defined('FL_ATTRIBUTION_LOADED'), 'Nothing was used up while held back');
        self::assertStringContainsString('class="fl-powered-by"', View::attribution());
        self::assertSame('', View::attribution());
    }

    #[RunInSeparateProcess]
    public function testWithoutAttributionStopsHoldingBackWhenTheDrawThrows(): void
    {
        try {
            View::withoutAttribution(static function (): never {
                throw new \RuntimeException('the draw failed');
            });
            self::fail('The exception should reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('the draw failed', $e->getMessage());
        }

        self::assertStringContainsString('class="fl-powered-by"', View::attribution());
    }
}
