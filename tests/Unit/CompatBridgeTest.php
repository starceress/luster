<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\CompatBridge;
use PHPUnit\Framework\TestCase;

/**
 * The parts of Luster\Support\CompatBridge that don't need a host page. The
 * wrappers themselves are run in FanaticallyBridgeFileTest.
 */
final class CompatBridgeTest extends TestCase
{
    /** Set by the bridge itself, never taken from the page. */
    private const BRIDGE_OWN = ['luster_fanlisting_id', 'luster_return', 'luster_attribution'];

    /** Set by a wrapper itself (CompatBridge::FILES), so the page's value never counts. */
    private const WRAPPER_FIXED = ['luster_kim_subject_id'];

    /**
     * Every $luster_* variable an embed reads has to be passed through, set by the
     * bridge, or one the embed hands back. Otherwise a page option that works on
     * a normal Luster page would silently stop working through the bridge.
     */
    public function testEveryOptionAnEmbedReadsIsPassedThrough(): void
    {
        foreach (CompatBridge::OPTIONS as $embed => $options) {
            $read    = $this->lusterVariables($embed);
            $handled = array_merge($options, self::BRIDGE_OWN, self::WRAPPER_FIXED, array_keys(CompatBridge::EXPORTS[$embed] ?? []));

            self::assertSame([], array_values(array_diff($read, $handled)), "{$embed}.php reads options the bridge doesn't pass");
            self::assertSame([], array_values(array_diff($options, $read)), "CompatBridge::OPTIONS lists options {$embed}.php never reads");
        }
    }

    public function testEveryExportIsSetByItsEmbed(): void
    {
        foreach (CompatBridge::EXPORTS as $embed => $exports) {
            $source = (string) file_get_contents($this->embedFile($embed));
            foreach (array_keys($exports) as $name) {
                self::assertMatchesRegularExpression('/^\$' . $name . '\s+=/m', $source, "{$embed}.php never sets \${$name}");
            }
        }
    }

    public function testACommentCantBeEndedFromInside(): void
    {
        foreach (['-->', '--!>', '<!-- -->', '---->', "a\n-->\nb", '<script>alert(1)</script>'] as $text) {
            $comment = CompatBridge::comment($text);
            $inside  = substr($comment, 4, -3);

            self::assertStringStartsWith('<!--', $comment);
            self::assertStringEndsWith('-->', $comment);
            self::assertStringNotContainsString('--', $inside, "'{$text}' left a -- inside the comment");
            self::assertStringNotContainsString('>', $inside);
            self::assertStringNotContainsString('<', $inside);
        }
    }

    public function testAnUnknownFileIsAnErrorNotAFatal(): void
    {
        $html = CompatBridge::show('fanatically', 'nothing-here', []);

        self::assertStringContainsString('<p class="fl-errors">', $html);
        self::assertStringContainsString('no fanatically file called nothing-here', $html);
    }

    /** @return list<string> */
    private function lusterVariables(string $embed): array
    {
        preg_match_all('/\$(luster_[a-z_]+)/', (string) file_get_contents($this->embedFile($embed)), $m);

        // '$luster_kim_*_url' in a comment reads as '$luster_kim_'.
        $names = array_filter(array_unique($m[1]), static fn(string $n): bool => !str_ends_with($n, '_'));
        sort($names);

        return array_values($names);
    }

    private function embedFile(string $embed): string
    {
        return dirname(__DIR__, 2) . '/public/embed/' . $embed . '.php';
    }
}
