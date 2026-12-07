<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Kim\KimFormLinks;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ListingWordingUpgrade;
use Luster\Support\RulesBodyRenderer;
use Luster\Support\SuccessRenderer;
use Luster\Tests\Unit\Support\KimTemplatesV6;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Migration 124 (listing wording plan, L2): a saved word-for-word copy of an old built-in
 * text gets the new words ("listing", not "fanlisting"), keeping its own line endings,
 * updated_at and Rules version. Anything else stays exactly as it is.
 */
final class ListingWordingUpgradeTest extends TestCase
{
    /** "fanlisting(s)" as a word of its own, not in a name, a {token} or a URL. */
    private const WORD = '/(?<![A-Za-z0-9_\-\{\/\.$])fanlistings?(?![A-Za-z0-9_\-\}]|\.[A-Za-z])/i';

    private const DDL = <<<SQL
CREATE TABLE lstr_site_settings (
    setting_key   TEXT PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at    TEXT NOT NULL DEFAULT '2025-01-01 00:00:00'
);
CREATE TABLE lstr_fanlisting_settings (
    fanlisting_id    INTEGER PRIMARY KEY,
    success_template TEXT NULL,
    updated_at       TEXT NOT NULL DEFAULT '2025-01-01 00:00:00'
)
SQL;

    private const RULES_DDL = <<<SQL
CREATE TABLE lstr_rules (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    fanlisting_id INTEGER NOT NULL,
    body          TEXT    NOT NULL,
    version       INTEGER NOT NULL DEFAULT 1,
    updated_at    TEXT    NOT NULL DEFAULT '2025-01-01 00:00:00'
)
SQL;

    /**
     * Today's built-in text, with "\n" line breaks and the heading levels it had when
     * Migration 124 came in. Since Dec 7 an embed's own heading is an h1 and its
     * sub-headings h2; 124 only changes words, so the copies it upgrades keep h2 and h3.
     */
    private static function today(string $text): string
    {
        return self::withHeadingLevelsBeforeH1(str_replace("\r\n", "\n", match ($text) {
            'collective_adoption_form' => SiteSettingsRepo::defaultCollectiveAdoptionFormTemplate(),
            'collective_update_form'   => SiteSettingsRepo::defaultCollectiveUpdateFormTemplate(),
            'kim_overview'             => SiteSettingsRepo::defaultCollectiveKimListOverviewTemplate(),
            'kim_subject'              => SiteSettingsRepo::defaultCollectiveKimListSubjectTemplate(),
            'listing_success'          => SuccessRenderer::defaultListingTemplate(),
            'collective_success'       => SuccessRenderer::defaultCollectiveTemplate(),
            'rules_body'               => RulesBodyRenderer::defaultBody(),
        }));
    }

    /** Sub-headings back to h3, then the page heading back to h2. */
    private static function withHeadingLevelsBeforeH1(string $text): string
    {
        $text = (string) preg_replace('#<h2( class="fl-[a-z-]+")>(.*?)</h2>#', '<h3$1>$2</h3>', $text);

        return (string) preg_replace('#<h1( class="fl-heading[^"]*")>(.*?)</h1>#', '<h2$1>$2</h2>', $text);
    }

    /** @return array<string, array{0: string}> */
    public static function texts(): array
    {
        $texts = [];
        foreach (ListingWordingUpgrade::SITE_SETTINGS as $text) {
            $texts[$text] = [$text];
        }

        return $texts;
    }

    private static function oldest(string $text): string
    {
        return ListingWordingUpgrade::oldTexts($text)[0];
    }

    // -------------------------------------------------------------------------
    // rewrite()
    // -------------------------------------------------------------------------

    /** @dataProvider texts */
    public function testTodaysBuiltInIsTheLastOldBuiltInWithTheNewWords(string $text): void
    {
        $today = self::today($text);

        self::assertDoesNotMatchRegularExpression(self::WORD, $today);
        self::assertContains(
            $today,
            array_map(static fn(string $old): ?string => ListingWordingUpgrade::rewrite($text, $old), ListingWordingUpgrade::oldTexts($text)),
            'A copy saved untouched just before the change comes out as today\'s built-in'
        );
    }

    /** @dataProvider texts */
    public function testEveryOldTextGetsOnlyTheNewWordsAndASecondRunChangesNothing(string $text): void
    {
        $old = ListingWordingUpgrade::oldTexts($text);
        self::assertNotSame([], $old);

        foreach ($old as $i => $saved) {
            $new = ListingWordingUpgrade::rewrite($text, $saved);

            self::assertSame(strtr($saved, ListingWordingUpgrade::SWAPS), $new, "old text {$i}: only the words change");
            self::assertNotSame($saved, $new, "old text {$i} said fanlisting");
            self::assertDoesNotMatchRegularExpression(self::WORD, (string) $new, "old text {$i}");
            self::assertNull(ListingWordingUpgrade::rewrite($text, (string) $new), "old text {$i}: a second run changes nothing");
        }
    }

    public function testAnOlderLayoutKeepsItsLayout(): void
    {
        // v1.0.0-6's Success Message covers fewer moments than today's.
        $v6  = self::oldest('listing_success');
        $new = ListingWordingUpgrade::rewrite('listing_success', $v6);

        self::assertNotSame(self::today('listing_success'), $new);
        self::assertSame(substr_count($v6, '{if_'), substr_count((string) $new, '{if_'));
    }

    public function testACrlfCopyKeepsCrlf(): void
    {
        $old  = self::oldest('rules_body');
        $crlf = str_replace("\n", "\r\n", $old);

        self::assertSame(
            str_replace("\n", "\r\n", strtr($old, ListingWordingUpgrade::SWAPS)),
            ListingWordingUpgrade::rewrite('rules_body', $crlf)
        );
    }

    public function testEachLineKeepsItsOwnLineEnding(): void
    {
        $lines = explode("\n", self::oldest('collective_update_form'));
        self::assertGreaterThan(2, count($lines));

        $saved = '';
        $want  = '';
        foreach ($lines as $i => $line) {
            $eol    = $i === count($lines) - 1 ? '' : ($i % 2 === 0 ? "\r\n" : "\n");
            $saved .= $line . $eol;
            $want  .= strtr($line, ListingWordingUpgrade::SWAPS) . $eol;
        }

        self::assertSame($want, ListingWordingUpgrade::rewrite('collective_update_form', $saved));
    }

    public function testAnythingButAWordForWordCopyStaysAsItIs(): void
    {
        $old = self::oldest('rules_body');

        foreach ([
            'a capital'          => str_replace('Join Rules', 'Join rules', $old),
            'a space at the end' => $old . ' ',
            'a line at the end'  => $old . "\n",
            'a space in front'   => ' ' . $old,
            'an owner\'s edit'   => str_replace('genuine fan', 'true fan', $old),
            'old CR line breaks' => str_replace("\n", "\r", $old),
        ] as $why => $saved) {
            self::assertNotSame($old, $saved, $why);
            self::assertNull(ListingWordingUpgrade::rewrite('rules_body', $saved), $why);
        }

        self::assertNull(ListingWordingUpgrade::rewrite('rules_body', ''));
        self::assertNull(ListingWordingUpgrade::rewrite('rules_body', self::oldest('collective_update_form')), 'Another box\'s text');
        self::assertNull(ListingWordingUpgrade::rewrite('no_such_text', $old));
    }

    public function testTheKimListsMatchWithAndWithoutMigration123(): void
    {
        $keys = [
            'kim_overview' => 'collective_kim_list_overview_template',
            'kim_subject'  => 'collective_kim_list_subject_template',
        ];
        foreach ($keys as $text => $key) {
            $saved = KimTemplatesV6::saved()[$key];
            $menu  = KimTemplatesV6::withMenu()[$key];

            $before = ListingWordingUpgrade::rewrite($text, $saved);
            $after  = ListingWordingUpgrade::rewrite($text, $menu);

            self::assertSame(strtr($saved, ListingWordingUpgrade::SWAPS), $before, "{$key}: 123 hasn't run");
            self::assertSame(strtr($menu, ListingWordingUpgrade::SWAPS), $after, "{$key}: 123 ran first");
            self::assertSame($after, KimFormLinks::withMenu($key, (string) $before), "{$key}: either order ends up the same");
        }
    }

    // -------------------------------------------------------------------------
    // run()
    // -------------------------------------------------------------------------

    private static function pdo(bool $withRules = true): PDO
    {
        return SqliteDatabase::make(self::DDL . ($withRules ? ";\n" . self::RULES_DDL : ''))->pdo();
    }

    private static function crlf(string $text): string
    {
        return str_replace("\n", "\r\n", $text);
    }

    /** @return array<string, string> setting_key => [value, updated_at] */
    private static function settings(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT setting_key, setting_value, updated_at FROM lstr_site_settings')->fetchAll(PDO::FETCH_ASSOC);
        $out  = [];
        foreach ($rows as $row) {
            $out[(string) $row['setting_key']] = [$row['setting_value'], $row['updated_at']];
        }

        return $out;
    }

    public function testRunRewritesEveryStoreAndLeavesTheRest(): void
    {
        $pdo    = self::pdo();
        $insert = $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
        foreach (ListingWordingUpgrade::SITE_SETTINGS as $key => $text) {
            $insert->execute([$key, self::crlf(self::oldest($text)), '2026-01-02 03:04:05']);
        }
        $insert->execute(['rules_global_version', '3', '2026-01-02 03:04:05']);
        $insert->execute(['collective_codes_template', 'Want to adopt a fanlisting?', '2026-01-02 03:04:05']);

        $listings = $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, success_template, updated_at) VALUES (?, ?, ?)');
        $listings->execute([1, self::oldest('listing_success'), '2026-02-03 04:05:06']);
        $listings->execute([2, 'My own message about my fanlisting.', '2026-02-03 04:05:06']);
        $listings->execute([3, null, '2026-02-03 04:05:06']);

        $rules = $pdo->prepare('INSERT INTO lstr_rules (fanlisting_id, body, version, updated_at) VALUES (?, ?, ?, ?)');
        $rules->execute([1, self::crlf(self::oldest('rules_body')), 4, '2026-03-04 05:06:07']);
        $rules->execute([2, str_replace('genuine fan', 'true fan', self::oldest('rules_body')), 2, '2026-03-04 05:06:07']);

        $changed = ListingWordingUpgrade::run($pdo, static fn(string $table): bool => true);

        self::assertSame(count(ListingWordingUpgrade::SITE_SETTINGS) + 2, $changed);

        $settings = self::settings($pdo);
        foreach (ListingWordingUpgrade::SITE_SETTINGS as $key => $text) {
            self::assertSame(
                [self::crlf(strtr(self::oldest($text), ListingWordingUpgrade::SWAPS)), '2026-01-02 03:04:05'],
                $settings[$key],
                "{$key}: new words, CRLF and updated_at kept"
            );
        }
        self::assertSame(['3', '2026-01-02 03:04:05'], $settings['rules_global_version'], 'The global Rules version stays');
        self::assertSame('Want to adopt a fanlisting?', $settings['collective_codes_template'][0], 'Other settings are never looked at');

        $listing = $pdo->query('SELECT fanlisting_id, success_template, updated_at FROM lstr_fanlisting_settings ORDER BY fanlisting_id')->fetchAll(PDO::FETCH_NUM);
        self::assertSame(
            [
                [1, strtr(self::oldest('listing_success'), ListingWordingUpgrade::SWAPS), '2026-02-03 04:05:06'],
                [2, 'My own message about my fanlisting.', '2026-02-03 04:05:06'],
                [3, null, '2026-02-03 04:05:06'],
            ],
            $listing,
            'A pinned built-in stays pinned (never NULL, so a different Global message can\'t show through)'
        );

        $rows = $pdo->query('SELECT fanlisting_id, body, version, updated_at FROM lstr_rules ORDER BY fanlisting_id')->fetchAll(PDO::FETCH_NUM);
        self::assertSame(
            [
                [1, self::crlf(strtr(self::oldest('rules_body'), ListingWordingUpgrade::SWAPS)), 4, '2026-03-04 05:06:07'],
                [2, str_replace('genuine fan', 'true fan', self::oldest('rules_body')), 2, '2026-03-04 05:06:07'],
            ],
            $rows,
            'Rules keep their version, so fans who agreed don\'t have to agree again'
        );

        self::assertSame(0, ListingWordingUpgrade::run($pdo, static fn(string $table): bool => true), 'A second run changes nothing');
    }

    public function testRunSkipsJoinRulesWhenItsTableIsMissing(): void
    {
        $pdo = self::pdo(false);
        $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)')
            ->execute(['rules_global_body', self::oldest('rules_body')]);
        $asked = [];

        $changed = ListingWordingUpgrade::run($pdo, static function (string $table) use (&$asked): bool {
            $asked[] = $table;

            return false;
        });

        self::assertSame(1, $changed, 'The global rules are a setting, so they still change');
        self::assertSame(['lstr_rules'], $asked);
    }

    public function testRunLeavesAnInstallWithNothingSavedAlone(): void
    {
        self::assertSame(0, ListingWordingUpgrade::run(self::pdo(), static fn(string $table): bool => true));
    }

    // -------------------------------------------------------------------------
    // The runner block
    // -------------------------------------------------------------------------

    public function testTheRunnerRunsItOnceInATransactionAfter123(): void
    {
        $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/public/migrate/index.php');
        $start  = strpos($runner, '// --- Migration 124:');
        self::assertNotFalse($start);
        self::assertGreaterThan((int) strpos($runner, '// --- Migration 123:'), $start, '123 puts the KIM menu in first');

        $end   = strpos($runner, '// --- Migration 125:') ?: strpos($runner, '// Build results HTML');
        $block = substr($runner, $start, (int) $end - $start);

        self::assertStringContainsString('WHERE migration_number = 124', $block);
        self::assertStringContainsString('beginTransaction()', $block);
        self::assertStringContainsString('ListingWordingUpgrade::run($pdo,', $block);
        self::assertStringContainsString('INFORMATION_SCHEMA.TABLES', $block);
        self::assertStringContainsString('VALUES (124)', $block);
        self::assertStringContainsString("require_once __DIR__ . '/../../src/Support/ListingWordingUpgrade.php';", $runner, 'Loaded even without the autoloader');
    }
}
