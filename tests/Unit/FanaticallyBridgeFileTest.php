<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/fanatically/ wrappers from a stand-in host page
 * and checks what each include draws (Luster\Support\CompatBridge).
 *
 * Each case runs in its own PHP process, since the bridge defines constants.
 * LUSTER_PATH points at a temporary folder with:
 *  - a bootstrap.php that hands the bridge a SQLite database holding these
 *    records (or, with TEST_BROKEN_DB defined, a database with no table):
 *      Fanatically listing 7: 'fanatically:site-a' → 12, 'fanatically:site-b' → 40
 *      Fanatically listing 8: 'fanatically:site-a' → 15
 *  - stand-in embeds that print EMBED[name] and every $luster_* variable they can
 *    see, so a test sees exactly what reached the embed. The stats stand-in sets
 *    its page values except for listing 40 (as the real one does for a listing
 *    with no stats); members throws for listing 66.
 */
final class FanaticallyBridgeFileTest extends TestCase
{
    private const ERROR_LINE = '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';

    private const EMBEDS = [
        'stats', 'join', 'members', 'update', 'reset', 'rules-gate', 'kim-list', 'kim-signup', 'affiliates',
        'codes', 'owned', 'joined', 'wishlist', 'adopt', 'collective-stats', 'latest-listing',
        'latest-joined-listing', 'random-listing', 'random-joined-listing',
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/luster_fn_bridge_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/public/embed', 0777, true);
        mkdir($this->dir . '/vendor');

        $db = new PDO('sqlite:' . $this->dir . '/refs.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec(
            'CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
                source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
            )'
        );
        $db->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
            (12, 'fanatically:site-a', '7'), (40, 'fanatically:site-b', '7'), (15, 'fanatically:site-a', '8')");
        $db = null;

        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        file_put_contents($this->dir . '/vendor/autoload.php', "<?php\nrequire_once {$autoload};\n");

        $dbFile = var_export($this->dir . '/refs.sqlite', true);
        file_put_contents($this->dir . '/bootstrap.php', <<<PHP
            <?php
            \$pdo = defined('TEST_BROKEN_DB') ? new PDO('sqlite::memory:') : new PDO('sqlite:' . {$dbFile});
            \$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // Stands in for Luster\Core\Application: the bridge only calls getDatabase()->pdo().
            return new class (\$pdo) {
                public function __construct(private PDO \$pdo) {}
                public function getDatabase(): object
                {
                    return new class (\$this->pdo) {
                        public function __construct(private PDO \$pdo) {}
                        public function pdo(): PDO { return \$this->pdo; }
                    };
                }
            };
            PHP);

        foreach (self::EMBEDS as $embed) {
            file_put_contents($this->dir . '/public/embed/' . $embed . '.php', $this->stubEmbed($embed));
        }
    }

    protected function tearDown(): void
    {
        $this->removeFolder($this->dir);
    }

    // -----------------------------------------------------------------------
    // Which listing
    // -----------------------------------------------------------------------

    public function testOneSitesListingIsFoundWithoutTheSetting(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', $this->inc('join')])));
    }

    public function testAListingNumberTwoSitesShareIsAnErrorWithoutTheSetting(): void
    {
        $out = $this->page(['$fanatically_listing_id = 7;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'belongs to more than one imported Fanatically site');
    }

    public function testTheSettingPicksThatSitesListing(): void
    {
        self::assertSame([['join', 12]], $this->drawn($this->page(['$fanatically_listing_id = 7;', $this->inc('join')], 'site-a')));
        self::assertSame([['join', 40]], $this->drawn($this->page(['$fanatically_listing_id = 7;', $this->inc('join')], 'site-b')));
    }

    public function testTheSettingNeverFallsBackToAnotherSite(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join')], 'site-b');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'Fanatically listing 8 has no link in Luster for Source ID site-b');
    }

    public function testAListingIdSetByHandWins(): void
    {
        self::assertSame([['join', 30]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_listing_id = 30;', $this->inc('join')])));
        self::assertSame([['join', 30]], $this->drawn($this->page(['$fanatically_listing_id = 7;', '$luster_listing_id = 30;', $this->inc('join')], 'site-a')));
        self::assertSame([['join', 55]], $this->drawn($this->page(['$luster_listing_id = 30;', '$luster_fanlisting_id = 55;', $this->inc('join')])));
    }

    public function testAZeroSetByHandIsIgnored(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_listing_id = 0;', $this->inc('join')])));
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_fanlisting_id = 0;', $this->inc('join')])));
    }

    public function testOnlyWholeNumbersCount(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(["\$fanatically_listing_id = '8';", $this->inc('join')])));

        foreach (["'8abc'", "'8.0'", "' 8'", "''", '-8', '[8]', '8.0', 'true', "'99999999999999999999'"] as $value) {
            $out = $this->page(["\$fanatically_listing_id = {$value};", $this->inc('join')]);
            self::assertSame([], $this->drawn($out), "{$value} drew something");
            $this->assertError($out, "isn't a whole number");
        }

        $out = $this->page(['$fanatically_listing_id = 8;', "\$luster_listing_id = 'abc';", $this->inc('join')]);
        self::assertSame([], $this->drawn($out), 'A bad hand-picked number never falls through to the page variable');
        $this->assertError($out, "\$luster_listing_id isn't a whole number");
    }

    public function testAFailedReadIsAnErrorNotAFallback(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('affiliates')], null, ["define('TEST_BROKEN_DB', true);"]);

        self::assertSame([], $this->drawn($out), 'Never the collective affiliates instead');
        $this->assertError($out, "couldn't read its listing links");
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    public function testASourceIdThatIsntValidIsAnError(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join')], 'Site A');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID");
    }

    // -----------------------------------------------------------------------
    // One include at a time
    // -----------------------------------------------------------------------

    public function testTwoIncludesOnOnePageEachShowTheirOwnListing(): void
    {
        $out = $this->page([
            '$fanatically_listing_id = 7;', $this->inc('join'),
            '$fanatically_listing_id = 8;', $this->inc('join'),
        ], 'site-a');

        self::assertSame([['join', 12], ['join', 15]], $this->drawn($out));
    }

    public function testAListingPickedByHandDoesntStickToTheNextInclude(): void
    {
        $out = $this->page([
            '$luster_listing_id = 30;', $this->inc('join'),
            'unset($luster_listing_id);',
            '$fanatically_listing_id = 8;', $this->inc('members'),
            "echo isset(\$luster_fanlisting_id) ? 'LEFT-BEHIND' : 'NOTHING-LEFT';",
        ]);

        self::assertSame([['join', 30], ['members', 15]], $this->drawn($out));
        self::assertStringContainsString('NOTHING-LEFT', $out);
    }

    public function testCollectiveThenListingAndListingThenCollective(): void
    {
        $collectiveFirst = $this->page([
            '$fanatically_listing_id = 0;', $this->inc('affiliates'),
            '$fanatically_listing_id = 8;', $this->inc('affiliates'),
        ]);
        $listingFirst = $this->page([
            '$fanatically_listing_id = 8;', $this->inc('codes'),
            '$fanatically_listing_id = 0;', $this->inc('codes'),
        ]);

        self::assertSame([['affiliates', 0], ['affiliates', 15]], $this->drawn($collectiveFirst));
        self::assertSame([['codes', 15], ['codes', 0]], $this->drawn($listingFirst));
    }

    public function testNoNumberAtAllIsTheCollectiveOnAffiliatesAndCodes(): void
    {
        $out = $this->page([$this->inc('affiliates'), $this->inc('codes')]);

        self::assertSame([['affiliates', 0], ['codes', 0]], $this->drawn($out));
        self::assertTrue($this->seen($out, 'codes')['luster_append_submit'], 'Codes always draws the donation form after the codes');
    }

    public function testANumberWithNoLinkIsAnErrorNotTheCollective(): void
    {
        foreach (['affiliates', 'codes'] as $file) {
            $out = $this->page(['$fanatically_listing_id = 9;', $this->inc($file)]);
            self::assertSame([], $this->drawn($out), "{$file} showed the collective's for a listing it couldn't find");
            $this->assertError($out, 'listing not found: Fanatically listing 9 has no link in Luster.');
        }
    }

    public function testAListingOnlyFileWithoutAListingIsAnError(): void
    {
        foreach ([[], ['$fanatically_listing_id = 0;']] as $lines) {
            $out = $this->page(array_merge($lines, [$this->inc('join')]));
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, 'this include shows one listing, and the page names none');
        }
    }

    public function testCollectiveFilesLookNothingUp(): void
    {
        $files = ['owned', 'joined', 'wishlist', 'adopt', 'latest-owned', 'latest-joined', 'random-owned', 'random-joined'];
        $lines = ['$fanatically_listing_id = 7;'];
        foreach ($files as $file) {
            $lines[] = $this->inc($file);
        }
        $out = $this->page($lines);

        self::assertCount(8, $this->drawn($out), 'A shared number is no problem where no listing is needed');
        self::assertStringNotContainsString(self::ERROR_LINE, $out);
        self::assertArrayNotHasKey('luster_fanlisting_id', $this->seen($out, 'owned'));
    }

    public function testKimShowsThatListingsListThenTheSignUpForm(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', '$luster_kim_subject_id = 99;', $this->inc('kim')]);

        self::assertSame(['kim-list', 'kim-signup'], array_column($this->drawn($out), 0));
        self::assertSame(15, $this->seen($out, 'kim-list')['luster_kim_subject_id'], "The wrapper's own listing beats the page's");
    }

    // -----------------------------------------------------------------------
    // What reaches the embed, and what comes back
    // -----------------------------------------------------------------------

    public function testOnlyTheOptionsAnEmbedTakesReachIt(): void
    {
        $out = $this->page([
            '$fanatically_listing_id = 8;',
            '$luster_per_page = 5;',
            "\$luster_sort_by = 'name';",
            "\$luster_redirect_url = '/thanks';",
            "\$luster_bogus = 'x';",
            '$luster_return = false;',
            "\$fan_title = 'not for the embed';",
            $this->inc('members'),
        ]);

        self::assertSame(
            ['luster_fanlisting_id' => 15, 'luster_per_page' => 5, 'luster_return' => true, 'luster_sort_by' => 'name'],
            $this->seen($out, 'members'),
        );
    }

    public function testStatsHandsItsValuesBackAndClearsThemWhenNothingIsFound(): void
    {
        $out = $this->page([
            "\$luster_page_title = 'left over';",
            '$luster_listing_id = 12;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, '] DESC=[', \$luster_description, \"]\\n\";",
            '$luster_listing_id = 40;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            'unset($luster_listing_id);',
            '$fanatically_listing_id = 9;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, '] META=[', \$luster_meta_description, \"]\\n\";",
        ]);

        self::assertStringContainsString('TITLE=[Listing 12] DESC=[About 12]', $out);
        self::assertStringContainsString("TITLE=[]\n", $out, "Listing 40's stats stopped early, so listing 12's title can't stay");
        self::assertStringContainsString('TITLE=[] META=[]', $out, 'Not found clears them too');
    }

    public function testCollectiveStatsHandsBackItsCounts(): void
    {
        $out = $this->page([$this->inc('collective-stats'), "echo 'OWNED=', \$owned, ' LUSTER_OWNED=', \$luster_owned, ' CATS=', count(\$luster_categories);"]);

        self::assertStringContainsString('OWNED=5 LUSTER_OWNED=5 CATS=2', $out);
    }

    public function testAnEmbedThatStopsShowsTheErrorLineAndIsLogged(): void
    {
        $out = $this->page(['$luster_listing_id = 66;', $this->inc('members'), "echo 'PAGE-CARRIED-ON';"]);

        $this->assertError($out, 'the fanatically members include stopped with an error');
        self::assertStringContainsString('PAGE-CARRIED-ON', $out);
        self::assertStringNotContainsString('secret', $out, "The exception's message never reaches the page");
        self::assertStringContainsString('stub failure at C:\\secret\\path', $this->phpLog());
    }

    public function testErrorDetailsCantEndTheComment(): void
    {
        $out = $this->page(["\$fanatically_listing_id = '--><script>x</script><!--';", $this->inc('join')]);

        self::assertStringNotContainsString('<script>', $out);
        self::assertSame(1, substr_count($out, '-->'), 'Only the comment itself ends with -->');
        self::assertSame(1, substr_count($out, '<!--'));
    }

    public function testTheBridgeSaysSoWhenLusterIsntThere(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join'), "echo 'PAGE-CARRIED-ON';"], null, [], $this->dir . '/nowhere');

        self::assertStringContainsString(self::ERROR_LINE, $out);
        self::assertStringContainsString('LUSTER_PATH in luster-bridge.php does not point at a Luster folder', $out);
        self::assertStringContainsString('PAGE-CARRIED-ON', $out);
        self::assertStringNotContainsString($this->dir, $out, 'No server path on the page');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return 'require ' . var_export(dirname(__DIR__, 2) . '/public/compat/fanatically/show-fanatically-' . $file . '.php', true) . ';';
    }

    /**
     * Runs a stand-in host page and returns everything it printed. Fails on any
     * PHP warning or notice.
     *
     * @param list<string> $lines PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, ?string $fnSource = null, array $before = [], ?string $lusterPath = null): string
    {
        $script = "<?php\n"
            . implode("\n", $before) . "\n"
            . "define('LUSTER_PATH', " . var_export($lusterPath ?? $this->dir, true) . ");\n"
            . ($fnSource !== null ? "define('LUSTER_FN_SOURCE', " . var_export($fnSource, true) . ");\n" : '')
            . implode("\n", $lines) . "\n";

        $file = $this->dir . '/page.php';
        file_put_contents($file, $script);

        $command = escapeshellarg(PHP_BINARY)
            . ' -d display_errors=1 -d error_reporting=-1 -d log_errors=1 -d error_log=' . escapeshellarg($this->dir . '/php.log')
            . ' ' . escapeshellarg($file) . ' 2>&1';
        $out = (string) shell_exec($command);

        self::assertDoesNotMatchRegularExpression('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $out, "The page had PHP errors:\n{$out}");

        return $out;
    }

    /**
     * Every embed that drew, in order, with the listing it got (null: none given).
     *
     * @return list<array{0: string, 1: int|null}>
     */
    private function drawn(string $out): array
    {
        preg_match_all('/^EMBED\[([a-z-]+)\](\{.*\})$/m', $out, $m, PREG_SET_ORDER);

        return array_map(static function (array $hit): array {
            $vars = json_decode($hit[2], true);

            return [$hit[1], $vars['luster_fanlisting_id'] ?? null];
        }, $m);
    }

    /** @return array<string, mixed> The $luster_* variables the first draw of $embed could see. */
    private function seen(string $out, string $embed): array
    {
        self::assertMatchesRegularExpression('/^EMBED\[' . preg_quote($embed, '/') . '\](\{.*\})$/m', $out, "{$embed} never drew:\n{$out}");
        preg_match('/^EMBED\[' . preg_quote($embed, '/') . '\](\{.*\})$/m', $out, $m);

        return json_decode($m[1], true);
    }

    private function assertError(string $out, string $detail): void
    {
        self::assertStringContainsString(self::ERROR_LINE, $out);
        self::assertStringContainsString(htmlspecialchars($detail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $out);
    }

    private function phpLog(): string
    {
        return is_file($this->dir . '/php.log') ? (string) file_get_contents($this->dir . '/php.log') : '';
    }

    /** A stand-in embed: prints what it can see, the way a real one is included. */
    private function stubEmbed(string $embed): string
    {
        $name  = var_export($embed, true);
        $extra = match ($embed) {
            'stats' => "if (\$luster_fanlisting_id !== 40) {\n"
                . "    \$luster_page_title = 'Listing ' . \$luster_fanlisting_id;\n"
                . "    \$luster_listing_title = \$luster_page_title;\n"
                . "    \$luster_description = 'About ' . \$luster_fanlisting_id;\n"
                . "    \$luster_meta_description = \$luster_description;\n"
                . "}\n",
            'collective-stats' => "\$luster_owned = 5;\n\$owned = 5;\n\$luster_categories = ['a', 'b'];\n",
            'members' => "if (\$luster_fanlisting_id === 66) {\n    throw new RuntimeException('stub failure at C:\\\\secret\\\\path');\n}\n",
            default => '',
        };

        return "<?php\n"
            . "\$stubSeen = [];\n"
            . "foreach (get_defined_vars() as \$stubName => \$stubValue) {\n"
            . "    if (strncmp(\$stubName, 'luster_', 7) === 0) {\n"
            . "        \$stubSeen[\$stubName] = \$stubValue;\n"
            . "    }\n"
            . "}\n"
            . "ksort(\$stubSeen);\n"
            . $extra
            . "return 'EMBED[' . {$name} . ']' . json_encode(\$stubSeen) . \"\\n\";\n";
    }

    private function removeFolder(string $folder): void
    {
        foreach (glob($folder . '/{,.}*', GLOB_BRACE) ?: [] as $item) {
            if (in_array(basename($item), ['.', '..'], true)) {
                continue;
            }
            is_dir($item) ? $this->removeFolder($item) : unlink($item);
        }
        rmdir($folder);
    }
}
