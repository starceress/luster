<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The stats embed's variables for the host page: a $luster_ twin for every stats token,
 * already escaped, holding exactly what the token prints. The site and listing ones are
 * only blanked when the page doesn't have them yet, so a stats box that shows nothing
 * leaves the page's own alone; the stats ones are blanked on every run, so a box that
 * shows nothing never leaves an earlier box's numbers. {stat_total} and
 * {stat_affiliates} are new with them.
 */
final class StatsEmbedVariablesTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const MEMBERS = [
        ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A', 'country' => 'Canada'],
        ['listing' => 1, 'email' => 'b@x.test', 'name' => 'Fan B', 'country' => 'Japan'],
        ['listing' => 1, 'email' => 'c@x.test', 'name' => 'Fan C', 'country' => 'Canada', 'status' => 'pending'],
        ['listing' => 2, 'email' => 's@x.test', 'name' => 'Sun Fan', 'country' => 'Peru'],
    ];

    /** Moon's own: two that count, one waiting, one switched off. Plus a site-wide one and Sun's. */
    private const AFFILIATES = "INSERT INTO lstr_affiliates (fanlisting_id, name, active, pending) VALUES
        (1, 'One', 1, 0), (1, 'Two', 1, 0), (1, 'Waiting', 1, 1), (1, 'Off', 0, 0), (NULL, 'Everywhere', 1, 0), (2, 'Sun''s', 1, 0)";

    private const SITE_AND_LISTING = [
        'luster_site_name', 'luster_site_url', 'luster_owner_name', 'luster_listing_title', 'luster_page_title',
        'luster_listing_subject', 'luster_listing_subject_or_title', 'luster_listing_url', 'luster_listing_description',
        'luster_description', 'luster_meta_description', 'luster_stat_opened',
    ];

    private const STATS = [
        'luster_stat_approved', 'luster_stat_pending', 'luster_stat_total', 'luster_stat_countries', 'luster_stat_affiliates',
        'luster_stat_updated', 'luster_stat_newmembers', 'luster_stat_growth', 'luster_stat_growth_rate', 'luster_approved_by',
        'luster_approved_by_link', 'luster_network_name', 'luster_approval_url', 'luster_tfl_url', 'luster_tafl_url',
    ];

    /** Every stats token whose twin is $luster_ + its name. */
    private const TOKENS = [
        'stat_opened', 'stat_updated', 'stat_approved', 'stat_pending', 'stat_total', 'stat_countries', 'stat_affiliates',
        'stat_newmembers', 'stat_growth', 'stat_growth_rate', 'listing_title', 'listing_subject', 'listing_subject_or_title',
        'listing_url', 'listing_description', 'approved_by', 'approved_by_link', 'network_name', 'tfl_url', 'tafl_url',
        'approval_url', 'site_name', 'site_url', 'owner_name',
    ];

    /** @return list<array<string, mixed>> The steps that give Moon a description and TFL approval. */
    private static function moonSettings(): array
    {
        return [
            ['do' => 'sql', 'sql' => "ALTER TABLE lstr_fanlisting_settings ADD COLUMN approved_by TEXT NOT NULL DEFAULT ''"],
            ['do' => 'sql', 'sql' => 'ALTER TABLE lstr_fanlisting_settings ADD COLUMN approval_url TEXT NULL'],
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET description = 'About & \"the moon\"', approved_by = 'tfl',
                approval_url = 'https://tfl.test/?a=1&b=2' WHERE fanlisting_id = 1"],
            ['do' => 'sql', 'sql' => self::AFFILIATES],
        ];
    }

    /** @return array<string, mixed> One stats embed's result (html, printed, vars). */
    private function stats(string $layout, array $before, array $embed): array
    {
        $r = $this->runOne([
            'layout'  => $layout,
            'members' => self::MEMBERS,
            'steps'   => array_merge($before, [['do' => 'embed', 'embed' => 'stats'] + $embed]),
        ]);
        self::assertNull($r['error'], $layout);

        return $r['embeds'][0];
    }

    public function testANormalRunSetsEveryVariable(): void
    {
        foreach (['owned', 'enth'] as $layout) {
            $vars = $this->stats($layout, self::moonSettings(), ['listing' => 1])['vars'];

            self::assertSame('Moon FL', $vars['luster_listing_title'], $layout);
            self::assertSame('Moon FL', $vars['luster_page_title'], $layout);
            self::assertSame('The Moon FL', $vars['luster_listing_subject'], $layout);
            self::assertSame('The Moon FL', $vars['luster_listing_subject_or_title'], $layout);
            self::assertSame('https://fans.test/fl_moon/', $vars['luster_listing_url'], $layout);
            self::assertSame('About &amp; &quot;the moon&quot;', $vars['luster_listing_description'], $layout);
            self::assertSame($vars['luster_listing_description'], $vars['luster_description'], $layout);
            self::assertSame($vars['luster_listing_description'], $vars['luster_meta_description'], $layout);
            self::assertSame('Unknown', $vars['luster_stat_opened'], "{$layout}: no opening date");
            self::assertSame('Test Collective', $vars['luster_site_name'], $layout);
            self::assertSame('https://fans.test', $vars['luster_site_url'], $layout);
            self::assertSame('Owner', $vars['luster_owner_name'], $layout);

            // Counts are whole numbers. Countries are the approved members' only.
            self::assertSame(2, $vars['luster_stat_approved'], $layout);
            self::assertSame(1, $vars['luster_stat_pending'], $layout);
            self::assertSame(3, $vars['luster_stat_total'], $layout);
            self::assertSame(2, $vars['luster_stat_countries'], $layout);
            self::assertSame(2, $vars['luster_stat_affiliates'], "{$layout}: Moon's own active ones only");

            self::assertNotSame('N/A', $vars['luster_stat_updated'], "{$layout}: the newest member's date");
            self::assertStringContainsString('Fan A', $vars['luster_stat_newmembers'], $layout);
            self::assertSame('0.00 members/day', $vars['luster_stat_growth'], $layout);
            self::assertSame('0.00', $vars['luster_stat_growth_rate'], $layout);
            self::assertSame('TFL', $vars['luster_approved_by'], $layout);
            self::assertSame('https://tfl.test/?a=1&amp;b=2', $vars['luster_approval_url'], $layout);
            self::assertSame('https://tfl.test/?a=1&amp;b=2', $vars['luster_tfl_url'], $layout);
            self::assertSame('https://www.animefanlistings.com/', $vars['luster_tafl_url'], $layout);
            self::assertSame('', $vars['luster_network_name'], "{$layout}: no network category");
            self::assertStringContainsString('<a href="https://tfl.test/?a=1&amp;b=2"', $vars['luster_approved_by_link'], $layout);
        }
    }

    public function testEveryTwinHoldsExactlyWhatItsTokenPrints(): void
    {
        $template = '[[' . implode('|', array_map(static fn(string $t): string => '{' . $t . '}', self::TOKENS)) . ']]';

        foreach (['owned', 'enth'] as $layout) {
            $embed = $this->stats($layout, self::moonSettings(), ['listing' => 1, 'vars' => ['luster_stats_template' => $template]]);

            self::assertSame(1, preg_match('/\[\[(.*)\]\]/s', $embed['html'], $m), $layout);
            $printed = explode('|', $m[1]);
            self::assertCount(count(self::TOKENS), $printed, $layout);
            foreach (self::TOKENS as $i => $token) {
                self::assertSame($printed[$i], (string) $embed['vars']['luster_' . $token], "{$layout}: {{$token}}");
            }
        }
    }

    public function testTheTotalAndTheAffiliateCondition(): void
    {
        $template = '[T:{stat_total}][A:{stat_affiliates}{if_stat_affiliates} has some{/if_stat_affiliates}]';

        $moon = $this->stats('owned', self::moonSettings(), ['listing' => 1, 'vars' => ['luster_stats_template' => $template]]);
        self::assertStringContainsString('[T:3][A:2 has some]', $moon['html']);

        // Sun has one affiliate of its own, until it's switched off.
        $sun = $this->stats('owned', array_merge(self::moonSettings(), [
            ['do' => 'sql', 'sql' => "UPDATE lstr_affiliates SET active = 0 WHERE fanlisting_id = 2"],
        ]), ['listing' => 2, 'vars' => ['luster_stats_template' => $template]]);
        self::assertStringContainsString('[T:1][A:0]', $sun['html'], 'No affiliates: the condition hides its text');
        self::assertSame(0, $sun['vars']['luster_stat_affiliates']);
    }

    public function testAStatsBoxThatShowsNothingLeavesThePagesListingAloneAndBlanksTheNumbers(): void
    {
        // What the page has before the box: its header's listing (page-data.php, say) and
        // an earlier stats box's numbers.
        $page = array_fill_keys(self::SITE_AND_LISTING, 'from the page') + array_fill_keys(self::STATS, 'from an earlier box');

        $exits = [
            'no ID'        => ['owned', [], 0],
            'not found'    => ['owned', [], 9],
            'upcoming'     => ['owned', [['do' => 'sql', 'sql' => 'UPDATE owned SET status = 1 WHERE listingid = 2']], 2],
            'inactive'     => ['owned', [['do' => 'sql', 'sql' => 'UPDATE owned SET status = 0 WHERE listingid = 2']], 2],
            'enth upcoming' => ['enth', [['do' => 'sql', 'sql' => 'UPDATE enth_fanlistings SET upcoming = 1 WHERE id = 2']], 2],
            'enth inactive' => ['enth', [['do' => 'sql', 'sql' => 'UPDATE enth_fanlistings SET trouble = 1 WHERE id = 2']], 2],
        ];
        foreach ($exits as $name => [$layout, $before, $listing]) {
            $vars = $this->stats($layout, $before, ['listing' => $listing, 'vars' => $page])['vars'];

            foreach (self::SITE_AND_LISTING as $var) {
                self::assertSame('from the page', $vars[$var] ?? null, "{$name}: \${$var} left alone");
            }
            foreach (self::STATS as $var) {
                self::assertSame('', $vars[$var] ?? null, "{$name}: \${$var} blank");
            }
        }
    }

    public function testAPageWithoutVariablesGetsThemAllBlankWhenTheBoxShowsNothing(): void
    {
        // No "Undefined variable" for a page that prints them after a box that stopped early.
        $vars = $this->stats('owned', [], ['listing' => 9])['vars'];

        foreach (array_merge(self::SITE_AND_LISTING, self::STATS) as $var) {
            self::assertSame('', $vars[$var] ?? null, "\${$var} is set, and blank");
        }
    }

    public function testNoMemberTableFillsTheListingAndBlanksTheNumbers(): void
    {
        $page = array_fill_keys(self::SITE_AND_LISTING, 'from the page') + array_fill_keys(self::STATS, 'from an earlier box');

        foreach (['owned', 'enth'] as $layout) {
            $vars = $this->stats($layout, [['do' => 'drop_member_table']], ['listing' => 1, 'vars' => $page])['vars'];

            self::assertSame('Moon FL', $vars['luster_listing_title'], "{$layout}: the listing it found");
            self::assertSame('Test Collective', $vars['luster_site_name'], $layout);
            self::assertSame('Unknown', $vars['luster_stat_opened'], $layout);
            foreach (self::STATS as $var) {
                self::assertSame('', $vars[$var], "{$layout}: \${$var} blank");
            }
        }
    }

    public function testABoxForAnotherListingFillsTheListingVariablesWithThatListing(): void
    {
        // Option A: the box changes the page's listing variables to the listing it shows.
        $sunPage = ['luster_listing_title' => 'Sun FL', 'luster_listing_url' => 'https://fans.test/fl_sun/', 'luster_stat_approved' => 1];
        $vars    = $this->stats('owned', [], ['listing' => 1, 'vars' => $sunPage])['vars'];

        self::assertSame('Moon FL', $vars['luster_listing_title']);
        self::assertSame('https://fans.test/fl_moon/', $vars['luster_listing_url']);
        self::assertSame(2, $vars['luster_stat_approved']);
    }

    public function testTextIsEscapedOnceAndTokenLookingTextStaysText(): void
    {
        // The newest approved member joined 2025-07-09, after the Last Updated date (2020-01-01),
        // so that's the update date.
        $rename = [
            'owned' => [
                "UPDATE owned SET title = 'Tom & \"Jerry\" {stat_approved}', opened = '2024-03-05' WHERE listingid = 1",
                "UPDATE fl_moon SET added = '2025-07-09'",
            ],
            'enth'  => [
                "UPDATE enth_fanlistings SET name = 'Tom & \"Jerry\" {stat_approved}', opened = '2024-03-05' WHERE id = 1",
                "UPDATE fl_moon_members SET added = '2025-07-09'",
            ],
        ];
        foreach ($rename as $layout => $sqls) {
            $before = array_map(static fn(string $sql): array => ['do' => 'sql', 'sql' => $sql], $sqls);
            $embed  = $this->stats($layout, $before, ['listing' => 1, 'vars' => [
                'luster_stats_template' => '[{listing_title}][{stat_opened}][{stat_updated}]',
                'luster_date_format'    => 'Y & m',
            ]]);

            $escaped = 'Tom &amp; &quot;Jerry&quot; {stat_approved}';
            self::assertSame($escaped, $embed['vars']['luster_listing_title'], $layout);
            self::assertSame('2024 &amp; 03', $embed['vars']['luster_stat_opened'], "{$layout}: a date format with &");
            self::assertSame('2025 &amp; 07', $embed['vars']['luster_stat_updated'], "{$layout}: the update date too");
            self::assertStringContainsString('[' . $escaped . '][2024 &amp; 03][2025 &amp; 07]', $embed['html'], "{$layout}: the token isn't filled twice");
        }
    }

    public function testNotInstalledStillSetsEveryVariable(): void
    {
        // A copy of the embed with no vendor/ or config/ beside it stops at "not installed",
        // before Luster starts, so it runs right here.
        $tree = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_stats_vars_' . uniqid('', true);
        mkdir($tree . '/public/embed', 0777, true);
        copy(dirname(__DIR__, 2) . '/public/embed/stats.php', $tree . '/public/embed/stats.php');

        try {
            $vars = (static function (string $lusterTestFile): array {
                $luster_fanlisting_id = 1;
                $luster_listing_title = 'from the page';
                $luster_stat_approved = 7;
                $luster_return        = true;
                $html                 = (string) require $lusterTestFile;
                return ['html' => $html] + get_defined_vars();
            })($tree . '/public/embed/stats.php');
        } finally {
            unlink($tree . '/public/embed/stats.php');
            rmdir($tree . '/public/embed');
            rmdir($tree . '/public');
            rmdir($tree);
        }

        self::assertStringContainsString('not installed correctly', $vars['html']);
        self::assertSame('from the page', $vars['luster_listing_title']);
        self::assertSame('', $vars['luster_stat_approved']);
        foreach (array_merge(self::SITE_AND_LISTING, self::STATS) as $var) {
            self::assertArrayHasKey($var, $vars, "\${$var} is set");
        }
    }
}
