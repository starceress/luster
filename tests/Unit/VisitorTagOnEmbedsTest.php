<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * When an email check is due, a visitor's page carries VisitorChecks' script tag, and
 * the embeds are what put it there: at the end of their finished HTML, once a page.
 * It never changes what else an embed draws, never shows on a form being sent, and
 * never turns the rules gate's empty answer ("show the join form") into something.
 *
 * Runs the real embeds through member-auth-harness.php, whose installs have nothing
 * due till 2100 unless a scenario says otherwise. The embeds the harness can't draw
 * (the joined lists and collective-stats need MySQL or tables it doesn't make) are
 * opened over HTTP in the real-database check's ScheduledChecksCheck instead.
 *
 * affiliates.php and codes.php draw another embed's form inside their own, and their
 * template may leave that form out (only the toggle): the page still carries its tag.
 */
final class VisitorTagOnEmbedsTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** What only the tag has in it. */
    private const TAG = 'luster-checks.js';

    private const DUE = ['do' => 'sql', 'sql' => "UPDATE lstr_site_settings SET setting_value = '1 1' WHERE setting_key = 'scheduled_checks_next_due'"];

    /** @param list<array<string, mixed>> $steps */
    private static function scenario(array $steps): array
    {
        return ['layout' => 'owned', 'steps' => [['do' => 'admin_user'], ...$steps]];
    }

    /**
     * News, a wish, rules for listing 1, and listing 1 opened: what the add-on lists,
     * the rules gate and latest-listing need before they draw their page.
     *
     * @return list<array<string, mixed>>
     */
    private static function somethingToShow(): array
    {
        return [
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_newsfeed (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, title TEXT NOT NULL,
                body TEXT NOT NULL, category TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '', posted_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (1, 'Moon News', 'News.', '2026-11-01 10:00:00')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (NULL, 'Collective News', 'News.', '2026-11-02 10:00:00')"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL, added_at TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_wishlist (subject, type) VALUES ('A Wished Subject', 'wanted')"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL UNIQUE, body TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1, list_style TEXT NOT NULL DEFAULT 'numbered', gate_type TEXT NOT NULL DEFAULT 'checkbox',
                gate_label TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', version INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_rules (fanlisting_id, body) VALUES (1, 'Be kind to the moon.')"],
            ['do' => 'sql', 'sql' => "UPDATE owned SET opened = '2026-01-01' WHERE listingid = 1"],
            ...self::codeTables(),
        ];
    }

    /** @return list<array<string, mixed>> The code tables the harness doesn't make, for codes.php. */
    private static function codeTables(): array
    {
        return [
            ['do' => 'sql', 'sql' => 'CREATE TABLE lstr_code_donors (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL, email TEXT NULL, url TEXT NULL)'],
            ['do' => 'sql', 'sql' => 'CREATE TABLE lstr_code_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL, parent_id INTEGER NULL, sort_order INTEGER NOT NULL DEFAULT 0)'],
            ['do' => 'sql', 'sql' => 'CREATE TABLE lstr_code_category_map (code_id INTEGER NOT NULL, category_id INTEGER NOT NULL, PRIMARY KEY (code_id, category_id))'],
        ];
    }

    /**
     * Every embed the harness can draw. page-data.php isn't one: it draws nothing and
     * never carries the tag, so a later embed on the page does (PageDataEmbedTest).
     *
     * @return array<string, array{0: string}>
     */
    public static function embeds(): array
    {
        $drawn = [];
        foreach (glob(dirname(__DIR__, 2) . '/public/embed/*.php') ?: [] as $file) {
            $embed = basename($file, '.php');
            if (!in_array($embed, ['joined', 'latest-joined-listing', 'random-joined-listing', 'collective-stats', 'page-data'], true)) {
                $drawn[$embed] = [$embed];
            }
        }

        return $drawn;
    }

    public function testTheHarnessDrawsAllButTheFourTheRealDatabaseCheckOpens(): void
    {
        // page-data.php is left out too: it draws nothing. kim-list.php and kim-signup.php
        // forward to kim.php and kim-join.php, and are drawn under both names.
        self::assertCount(28, self::embeds(), 'A new embed gets a line in the provider, or in the real-database check');
    }

    /**
     * The embeds that draw another embed's form within their own: a template that only
     * uses the toggle leaves that form out, and the page still carries its one tag.
     *
     * @return array<string, array{0: string, 1: string, 2: string}> embed, its global template's setting, the template
     */
    public static function formsInside(): array
    {
        return [
            'affiliates' => ['affiliates', 'listing_default_affiliates_section_template', '<div class="only-the-toggle">{affiliate_apply_toggle}</div>'],
            // A codes template is used only with a loop of codes in it (CodesTemplateRenderer).
            'codes'      => ['codes', 'listing_default_codes_template', '<div class="only-the-toggle">{each_code}{/each_code}{codes_submit_toggle}</div>'],
        ];
    }

    /** @dataProvider formsInside */
    public function testAPageWhoseTemplateLeavesTheFormInsideOutStillCarriesItsTag(string $embed, string $setting, string $template): void
    {
        $r = $this->runOne(self::scenario([
            ...self::codeTables(),
            ['do' => 'site_setting', 'key' => $setting, 'value' => $template],
            self::DUE,
            ['do' => 'embed', 'embed' => $embed],
            ['do' => 'embed', 'embed' => 'members', 'same_page' => true],
        ]));

        self::assertNull($r['error']);
        [$outer, $next] = array_column($r['embeds'], 'html');
        self::assertStringContainsString('only-the-toggle', $outer, 'The template with only the toggle was used');
        self::assertSame(1, substr_count($outer, self::TAG), 'The page carries the tag: the form inside, left out, didn\'t take it');
        self::assertStringNotContainsString(self::TAG, $next, 'and only once');
    }

    /** @dataProvider embeds */
    public function testAnEmbedCarriesTheTagOnlyWhileSomethingIsDue(string $embed): void
    {
        $r = $this->runOne(self::scenario([
            ...self::somethingToShow(),
            ['do' => 'embed', 'embed' => $embed],
            self::DUE,
            ['do' => 'embed', 'embed' => $embed],
            ['do' => 'embed', 'embed' => $embed, 'echo' => true],
        ]));

        self::assertNull($r['error']);
        [$notDue, $returned, $printed] = $r['embeds'];
        self::assertNotSame('', trim($notDue['html']), "{$embed} draws its page");
        self::assertStringNotContainsString(self::TAG, $notDue['html'], 'Nothing due: no tag');
        // Once, given back with the HTML: at its end, or inside it where an embed draws
        // another embed's form within its own (affiliates, codes), since the first
        // embed on a page is the one that carries it.
        self::assertSame(1, substr_count($returned['html'], self::TAG), 'Due: the tag, once, given back with the HTML');
        self::assertSame('', $returned['printed'], 'and nothing printed besides');
        self::assertSame(1, substr_count($printed['printed'], self::TAG), 'Printed with the HTML on a page that lets it echo');
    }

    public function testAnEmbedsHtmlIsTheSameApartFromTheTag(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'embed', 'embed' => 'members'],
            self::DUE,
            ['do' => 'embed', 'embed' => 'members'],
        ]));

        self::assertNull($r['error']);
        // "Powered by Luster" shows once a page, and a PHP constant remembers that for the
        // whole harness run, so only the first draw has it.
        $before = (string) preg_replace('#\n<p class="fl-powered-by">.*?</p>#s', '', $r['embeds'][0]['html']);
        $after  = $r['embeds'][1]['html'];
        self::assertStringStartsWith($before, $after);
        $tag = substr($after, strlen($before));
        self::assertMatchesRegularExpression('#^<script src="[^"]*/assets/js/luster-checks\.js(\?v=\d+)?" data-url="[^"]*/cron/visit\.php" async></script>$#', $tag);
    }

    public function testTwoEmbedsOnOnePageCarryOneTag(): void
    {
        $r = $this->runOne(self::scenario([
            self::DUE,
            ['do' => 'embed', 'embed' => 'members'],
            ['do' => 'embed', 'embed' => 'stats', 'same_page' => true],
            ['do' => 'embed', 'embed' => 'stats'],
        ]));

        self::assertNull($r['error']);
        self::assertSame(1, substr_count($r['embeds'][0]['html'], self::TAG), 'The first embed on the page');
        self::assertStringNotContainsString(self::TAG, $r['embeds'][1]['html'], 'and not the second');
        self::assertSame(1, substr_count($r['embeds'][2]['html'], self::TAG), 'The next page has its own');
    }

    public function testAFormBeingSentGetsNoTagAndDoesntUseUpThePagesOne(): void
    {
        $r = $this->runOne(self::scenario([
            self::DUE,
            ['do' => 'embed', 'embed' => 'members', 'posted' => true],
            ['do' => 'embed', 'embed' => 'members', 'same_page' => true],
        ]));

        self::assertNull($r['error']);
        self::assertNotSame('', trim($r['embeds'][0]['html']), 'The members list draws as usual');
        self::assertStringNotContainsString(self::TAG, $r['embeds'][0]['html'], 'but a POST gets no tag');
        self::assertSame(1, substr_count($r['embeds'][1]['html'], self::TAG), 'and the page view after it still does');
    }

    public function testTheRulesGatesEmptyAnswerStaysEmptyWhileSomethingIsDue(): void
    {
        $r = $this->runOne(self::scenario([
            self::DUE,
            ['do' => 'embed', 'embed' => 'rules-gate'],
            ['do' => 'embed', 'embed' => 'rules-gate', 'echo' => true],
            ['do' => 'embed', 'embed' => 'members', 'same_page' => true],
        ]));

        self::assertNull($r['error']);
        self::assertSame('', $r['embeds'][0]['html'], 'No rules: exactly nothing, so the join form shows');
        self::assertSame('', $r['embeds'][1]['printed']);
        self::assertSame(1, substr_count($r['embeds'][2]['html'], self::TAG), 'and the empty gate didn\'t use up the page\'s tag');
    }

    public function testTheSwitchInSettingsTurnsTheTagOff(): void
    {
        $r = $this->runOne(self::scenario([
            self::DUE,
            ['do' => 'site_setting', 'key' => 'scheduled_visitor_trigger', 'value' => '0'],
            ['do' => 'embed', 'embed' => 'members'],
        ]));

        self::assertNull($r['error']);
        self::assertStringNotContainsString(self::TAG, $r['embeds'][0]['html']);
    }

    public function testAnInstallUpdatedFromBeforeTheseChecksGetsTheTagOnItsFirstVisit(): void
    {
        $r = $this->runOne(self::scenario([
            ['do' => 'sql', 'sql' => "DELETE FROM lstr_site_settings WHERE setting_key = 'scheduled_checks_next_due'"],
            ['do' => 'embed', 'embed' => 'members'],
        ]));

        self::assertNull($r['error']);
        self::assertSame(1, substr_count($r['embeds'][0]['html'], self::TAG), 'No next-due row yet counts as due, so the first visit starts the checks');
    }
}
