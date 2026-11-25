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
    /**
     * Set by the bridge itself, never taken from the page. luster_category_ids is
     * the joined embed's category for an old Fanatically category link, and
     * luster_fanatically_source the Fanatically site a "latest" box picks from.
     */
    private const BRIDGE_OWN = [
        'luster_fanlisting_id', 'luster_return', 'luster_attribution', 'luster_category_ids', 'luster_fanatically_source',
    ];

    /**
     * Set by a wrapper itself (CompatBridge::FILES), so the page's value never counts.
     * The KIM list's link parameter is the bridge's kim_id, and the sign-up form's
     * preselect is the listing the page names (unit 6-6).
     */
    private const WRAPPER_FIXED = ['luster_kim_id_param', 'luster_kim_preselect_id', 'luster_kim_subject_id', 'luster_latest_by'];

    /** How each set's wrapper files are named: <prefix><key>.php. CompatBridgeZipTest reads it too. */
    public const PREFIXES = [
        'fanatically'   => 'show-fanatically-',
        'listing-admin' => 'show-',
        'enthusiast'    => 'show_',
        'codesort'      => 'show-',
    ];

    /**
     * Files that don't go through CompatBridge: Fanatically's whatis, which
     * prints TFL's own text and needs no listing, Fanatically's Pro extended
     * stats and Listing Admin's lyrics and quotes, which Luster doesn't have,
     * and Enthusiast's credits, whose line Luster's embeds already have. All but
     * whatis only leave a comment. CompatBridgeZipTest and tests/OldPhp/run.php
     * know about them too.
     */
    public const WITHOUT_BRIDGE = [
        'fanatically'   => ['whatis', 'stats-extended'],
        'listing-admin' => ['lyrics', 'quotes'],
        'enthusiast'    => ['credits'],
    ];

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
                if (in_array($key, self::WITHOUT_BRIDGE[$set] ?? [], true)) {
                    continue;
                }
                $name   = $set . '/' . basename($path);
                $source = (string) file_get_contents($path);

                self::assertSame(1, preg_match_all("/CompatBridge::(show|run)\\('([a-z-]+)', '([a-z_-]+)'/", $source, $m), "{$name} calls CompatBridge once");
                self::assertSame([$set, $key], [$m[2][0], $m[3][0]], "{$name} draws another file");
                self::assertStringContainsString("require __DIR__ . '/luster-bridge.php';", $source, $name);
                self::assertArrayHasKey($key, $files, "{$name} has no entry in CompatBridge::FILES");

                if (CompatBridge::exportsFor($set, $key) !== []) {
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

    /** A step for one case only (a listing, or the collective) only makes sense where a file can show either. */
    public function testOnlyListingOrCollectiveFilesHaveStepsForOneCase(): void
    {
        foreach (CompatBridge::FILES as $set => $files) {
            foreach ($files as $file => [$needs, $steps]) {
                foreach ($steps as $step) {
                    if (isset($step[2])) {
                        self::assertContains($step[2], ['when-listing', 'when-collective'], "{$set}/{$file}");
                        self::assertSame('listing-or-collective', $needs, "{$set}/{$file} has a step for one case only");
                    }
                }
            }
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

    /**
     * A quick early warning, not proof: the bridge files go into old fanlisting
     * folders that may run PHP as old as 5.6, so every piece of syntax in them
     * has to be on this short list of things PHP 5.6 reads the same way. The
     * proof is GitHub's old-php job (tests/OldPhp/run.php), which lints and runs
     * every file on a real PHP 5.6.
     */
    public function testTheBridgeFilesOnlyUseSyntaxOldPhpReads(): void
    {
        $allowed = [
            T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE,
            T_IF, T_ELSEIF, T_ELSE, T_ECHO, T_ISSET, T_UNSET, T_REQUIRE, T_REQUIRE_ONCE, T_DIR,
            T_STRING, T_CONSTANT_ENCAPSED_STRING, T_VARIABLE, T_LNUMBER,
            T_BOOLEAN_OR, T_BOOLEAN_AND, T_DOUBLE_COLON,
            // \Luster\Support\CompatBridge, which PHP 5.6 reads as names and backslashes.
            T_NAME_FULLY_QUALIFIED,
        ];
        $allowedCharacters = ['(', ')', '{', '}', '[', ']', ';', ',', '.', '=', '!', '<'];

        $files = glob(dirname(__DIR__, 2) . '/public/compat/*/*.php') ?: [];
        self::assertGreaterThan(50, count($files));

        foreach ($files as $path) {
            $name = basename(dirname($path)) . '/' . basename($path);
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_string($token)) {
                    self::assertContains($token, $allowedCharacters, "{$name} uses '{$token}', which isn't on the list PHP 5.6 is known to read");
                    continue;
                }
                self::assertContains(
                    $token[0],
                    $allowed,
                    "{$name} line {$token[2]} uses " . token_name($token[0]) . " ('{$token[1]}'), which isn't on the list PHP 5.6 is known to read. "
                    . "If it really does, add it here; GitHub's old-php job is what proves it."
                );
            }
        }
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
