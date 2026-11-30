<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every admin button looks different while it's disabled (the dashboard's bulk "Update
 * Selected", the scan buttons while they run, any form's submit Luster turns off): one
 * rule for every .btn, faded with a not-allowed cursor.
 */
final class AdminDisabledButtonTest extends TestCase
{
    private static function css(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/admin.css');
    }

    public function testEveryDisabledButtonIsFaded(): void
    {
        self::assertSame(1, preg_match('/^\.btn:disabled\s*\{([^}]*)\}/m', self::css(), $m), 'a rule for every disabled .btn');
        self::assertMatchesRegularExpression('/opacity:\s*0?\.[1-6]\d*\s*;/', $m[1]);
        self::assertStringContainsString('cursor: not-allowed', $m[1]);
    }

    /**
     * Skins give some buttons a glow with selectors stronger than .btn:disabled (The
     * Force's Primary, and its Secondary on hover), so the shadow goes with !important.
     */
    public function testNoSkinGlowSurvivesOnADisabledButton(): void
    {
        preg_match('/^\.btn:disabled\s*\{([^}]*)\}/m', self::css(), $m);
        self::assertMatchesRegularExpression('/box-shadow:\s*none\s*!important/', $m[1] ?? '');

        $skins = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/skins.css');
        self::assertDoesNotMatchRegularExpression('/\.btn[^{}]*\{[^}]*box-shadow[^};]*!important/', $skins, 'a skin glow that would win anyway');
        self::assertDoesNotMatchRegularExpression('/:disabled[^{}]*\{[^}]*opacity/', $skins, 'a skin that sets a disabled button\'s opacity');
    }

    public function testNothingAfterItTurnsADisabledButtonBackToNormal(): void
    {
        $css   = self::css();
        $after = substr($css, (int) strpos($css, '.btn:disabled {'));

        preg_match_all('/([^{}]*:disabled[^{}]*)\{([^}]*)\}/', $after, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selector, $body]) {
            if (str_contains($selector, '.btn')) {
                self::assertDoesNotMatchRegularExpression('/opacity:\s*1\b/', $body, trim($selector));
            }
        }
    }
}
