<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\CompatBridge;
use PHPUnit\Framework\TestCase;

/**
 * The parts of Luster\Support\CompatBridge that don't need a host page, and the
 * wrapper files' own shape. The wrappers themselves are run in the
 * *BridgeFileTest classes and CompatBridgeMixedFamiliesTest.
 */
final class CompatBridgeTest extends TestCase
{
    /** Set by the bridge itself, never taken from the page. */
    private const BRIDGE_OWN = ['luster_fanlisting_id', 'luster_return', 'luster_attribution'];

    /** Set by a wrapper itself (CompatBridge::FILES), so the page's value never counts. */
    private const WRAPPER_FIXED = ['luster_kim_subject_id'];

    /** How each set's wrapper files are named: <prefix><key>.php. */
    private const PREFIXES = [
        'fanatically'   => 'show-fanatically-',
        'listing-admin' => 'show-',
        'enthusiast'    => 'show_',
        'codesort'      => 'show-',
    ];

    /** Wrappers that don't go through CompatBridge yet (unit 6-5 moves them). */
    private const NOT_YET = ['fanatically' => ['head', 'whatis']];

    public function testEveryEmbedAWrapperDrawsHasItsOptionsListed(): void
    {
        foreach (CompatBridge::FILES as $set => $files) {
            foreach ($files as $file => [, $steps]) {
                foreach ($steps as [$embed]) {
                    self::assertArrayHasKey($embed, CompatBridge::OPTIONS, "{$set}/{$file} draws {$embed}, which OPTIONS doesn't list");
                }
            }
        }
    }

    /**
     * Each wrapper loads its bridge and draws its own file, and each file in
     * FILES has a wrapper. A wrapper whose embed hands values back uses run()
     * and sets them; the rest use show().
     */
    public function testEveryWrapperDrawsItsOwnFileAndEveryFileHasAWrapper(): void
    {
        self::assertSame(array_keys(self::PREFIXES), array_keys(CompatBridge::FILES));

        foreach (CompatBridge::FILES as $set => $files) {
            $found = [];
            foreach (glob(dirname(__DIR__, 2) . '/public/compat/' . $set . '/' . self::PREFIXES[$set] . '*.php') ?: [] as $path) {
                $key = substr(basename($path, '.php'), strlen(self::PREFIXES[$set]));
                if (in_array($key, self::NOT_YET[$set] ?? [], true)) {
                    continue;
                }
                $name   = $set . '/' . basename($path);
                $source = (string) file_get_contents($path);

                self::assertSame(1, preg_match_all("/CompatBridge::(show|run)\\('([a-z-]+)', '([a-z_-]+)'/", $source, $m), "{$name} calls CompatBridge once");
                self::assertSame([$set, $key], [$m[2][0], $m[3][0]], "{$name} draws another file");
                self::assertStringContainsString("require __DIR__ . '/luster-bridge.php';", $source, $name);
                self::assertArrayHasKey($key, $files, "{$name} has no entry in CompatBridge::FILES");

                $exports = false;
                foreach ($files[$key][1] as [$embed]) {
                    $exports = $exports || isset(CompatBridge::EXPORTS[$embed]);
                }
                if ($exports) {
                    self::assertSame('run', $m[1][0], "{$name} hands values back, so it has to use run()");
                    self::assertStringContainsString("extract(\$luster_bridge_result['exports']);", $source, $name);
                } else {
                    self::assertSame('show', $m[1][0], $name);
                }
                $found[] = $key;
            }

            $expected = array_keys($files);
            sort($expected);
            sort($found);
            self::assertSame($expected, $found, "public/compat/{$set} and CompatBridge::FILES don't match");
        }
    }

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
