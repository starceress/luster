<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The embeds' form buttons (Submit, Clear and the rest: .fl-submit, .fl-btn,
 * .fl-btn-secondary) look like the affiliate and code donation toggle buttons: the
 * same border, corners and padding in the default embed stylesheet.
 */
final class EmbedFormButtonStyleTest extends TestCase
{
    /** @return array<string, string> property => value, for the rule whose selector list holds $selector */
    private static function rule(string $selector): array
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/default/style.css');
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selectors, $body]) {
            if (in_array($selector, array_map('trim', explode(',', $selectors)), true)) {
                $props = [];
                foreach (array_filter(array_map('trim', explode(';', $body))) as $decl) {
                    [$prop, $value] = array_map('trim', explode(':', $decl, 2)) + [1 => ''];
                    $props[$prop] = $value;
                }
                return $props;
            }
        }
        self::fail("No rule for {$selector}");
    }

    /** @return array<string, array{0: string}> */
    public static function formButtons(): array
    {
        return ['submit' => ['.fl-submit'], 'button' => ['.fl-btn'], 'clear' => ['.fl-btn-secondary']];
    }

    /** @dataProvider formButtons */
    public function testAFormButtonLooksLikeTheToggleButton(string $selector): void
    {
        $toggle = self::rule('.fl-affiliate-apply-toggle--button');
        $button = self::rule($selector);

        foreach (['border', 'border-radius', 'padding'] as $prop) {
            self::assertArrayHasKey($prop, $button, "{$selector} has a {$prop}");
            self::assertSame($toggle[$prop], $button[$prop], "{$selector}'s {$prop}");
        }
        self::assertSame('none', $button['background'] ?? null);
        self::assertSame('inherit', $button['color'] ?? null);
        self::assertSame('pointer', $button['cursor'] ?? null);
    }
}
