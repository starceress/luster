<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\CompatBridge;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * public/embed/page-data.php: a listing's and the site's details as $luster_ variables
 * for a page's own header, printed by nothing. The same values stats.php gives, for
 * any listing status. It never prints, never stops the page, and leaves the page's
 * error handler, buffers, "Powered by Luster" line and visitor check alone. It blanks
 * a stats box's numbers when they belong to another listing, including through the
 * old-script bridges.
 *
 * Every embed in this harness is drawn inside a function, so every test here also
 * shows it works there.
 */
final class PageDataEmbedTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const LISTING = [
        'luster_listing_title', 'luster_page_title', 'luster_listing_subject', 'luster_listing_subject_or_title',
        'luster_listing_url', 'luster_listing_description', 'luster_description', 'luster_meta_description',
        'luster_stat_opened', 'luster_listing_image_url', 'luster_listing_status',
    ];

    private const SITE = ['luster_site_name', 'luster_site_url', 'luster_owner_name'];

    private const STATS = [
        'luster_stat_approved', 'luster_stat_pending', 'luster_stat_total', 'luster_stat_countries', 'luster_stat_affiliates',
        'luster_stat_updated', 'luster_stat_newmembers', 'luster_stat_growth', 'luster_stat_growth_rate', 'luster_approved_by',
        'luster_approved_by_link', 'luster_network_name', 'luster_approval_url', 'luster_tfl_url', 'luster_tafl_url',
    ];

    private const MEMBERS = [
        ['listing' => 1, 'email' => 'a@x.test', 'name' => 'Fan A'],
        ['listing' => 2, 'email' => 's@x.test', 'name' => 'Sun Fan'],
    ];

    /** The harness's settings table has no picture column; a real install does. */
    private const PICTURE_COLUMN = ['do' => 'sql', 'sql' => 'ALTER TABLE lstr_fanlisting_settings ADD COLUMN image TEXT NULL'];

    /** @param list<array<string, mixed>> $steps */
    private function page(string $layout, array $steps): array
    {
        $r = $this->runOne(['layout' => $layout, 'members' => self::MEMBERS, 'steps' => [self::PICTURE_COLUMN, ...$steps]]);
        self::assertNull($r['error'], $layout);

        return $r;
    }

    private static function pageData(int $listing, array $more = []): array
    {
        return ['do' => 'embed', 'embed' => 'page-data', 'listing' => $listing] + $more;
    }

    public function testItSetsTheListingAndTheSiteAndPrintsNothing(): void
    {
        foreach (['owned', 'enth'] as $layout) {
            $drawn = $this->page($layout, [self::pageData(1, ['display_errors' => true])])['embeds'][0];
            $vars  = $drawn['vars'];

            self::assertSame('', $drawn['printed'], "{$layout}: nothing printed");
            self::assertSame('Moon FL', $vars['luster_listing_title'], $layout);
            self::assertSame('Moon FL', $vars['luster_page_title'], $layout);
            self::assertSame('The Moon FL', $vars['luster_listing_subject'], $layout);
            self::assertSame('The Moon FL', $vars['luster_listing_subject_or_title'], $layout);
            self::assertSame('https://fans.test/fl_moon/', $vars['luster_listing_url'], $layout);
            self::assertSame('', $vars['luster_listing_description'], $layout);
            self::assertSame('A fanlisting for The Moon FL', $vars['luster_meta_description'], $layout);
            self::assertSame('Unknown', $vars['luster_stat_opened'], "{$layout}: no opening date, as {stat_opened} shows it");
            self::assertSame('', $vars['luster_listing_image_url'], "{$layout}: no picture");
            self::assertSame('current', $vars['luster_listing_status'], $layout);
            self::assertSame('Test Collective', $vars['luster_site_name'], $layout);
            self::assertSame('https://fans.test', $vars['luster_site_url'], $layout);
            self::assertSame('Owner', $vars['luster_owner_name'], $layout);
            self::assertTrue($drawn['handler_kept'], "{$layout}: the page's error handler is back");
            self::assertTrue($drawn['buffer_level_kept'], "{$layout}: and its buffers");
        }
    }

    public function testItGivesTheSameListingValuesAsTheStatsBox(): void
    {
        // A description and title that need escaping, a picture, an opening date in a format with &.
        $setUp = [
            'owned' => "UPDATE owned SET title = 'Tom & \"Jerry\"', opened = '2024-03-05' WHERE listingid = 1",
            'enth'  => "UPDATE enth_fanlistings SET name = 'Tom & \"Jerry\"', opened = '2024-03-05' WHERE id = 1",
        ];
        foreach ($setUp as $layout => $sql) {
            $format = ['luster_date_format' => 'Y & m'];
            $r = $this->page($layout, [
                ['do' => 'sql', 'sql' => $sql],
                ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET description = 'About <the> moon', image = 'moon&sun.png' WHERE fanlisting_id = 1"],
                self::pageData(1, ['vars' => $format]),
                ['do' => 'embed', 'embed' => 'stats', 'listing' => 1, 'vars' => $format],
            ]);
            [$pageData, $stats] = $r['embeds'];

            foreach (array_merge(self::LISTING, self::SITE) as $var) {
                self::assertSame($stats['vars'][$var] ?? null, $pageData['vars'][$var] ?? null, "{$layout}: \${$var}");
            }
            self::assertSame('Tom &amp; &quot;Jerry&quot;', $pageData['vars']['luster_listing_title'], $layout);
            self::assertSame('About &lt;the&gt; moon', $pageData['vars']['luster_listing_description'], $layout);
            self::assertSame('2024 &amp; 03', $pageData['vars']['luster_stat_opened'], $layout);
            self::assertSame('?luster_img=listings/moon&amp;sun.png', $pageData['vars']['luster_listing_image_url'], $layout);
        }
    }

    public function testEveryStatusIsFound(): void
    {
        $statuses = [
            'upcoming'    => ['UPDATE owned SET status = 1 WHERE listingid = 2'],
            'pending'     => ['UPDATE owned SET status = 0 WHERE listingid = 2'],
            'closed'      => ['UPDATE owned SET status = 0 WHERE listingid = 2', "INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES (2, 'closed')"],
            'adopted_out' => ['UPDATE owned SET status = 0 WHERE listingid = 2', "INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES (2, 'adopted_out')"],
        ];
        foreach ($statuses as $status => $sqls) {
            $steps = array_map(static fn(string $sql): array => ['do' => 'sql', 'sql' => $sql], $sqls);
            $vars  = $this->page('owned', [...$steps, self::pageData(2)])['embeds'][0]['vars'];

            self::assertSame($status, $vars['luster_listing_status']);
            self::assertSame('Sun FL', $vars['luster_listing_title'], "{$status}: the details are there too");
        }
    }

    public function testWithoutAnIdOnlyTheSiteLoadsAndTheDatabaseIsLeftAlone(): void
    {
        $r = $this->page('owned', [['do' => 'trace_from_here'], self::pageData(0)]);
        $vars = $r['embeds'][0]['vars'];

        self::assertSame('Test Collective', $vars['luster_site_name']);
        foreach (self::LISTING as $var) {
            self::assertSame('', $vars[$var], "\${$var} blank");
        }
        self::assertSame([], $r['statements'], 'No query at all');
    }

    public function testAWrongIdBlanksTheListingAndLogsNothing(): void
    {
        $r = $this->page('owned', [self::pageData(9)]);

        foreach (self::LISTING as $var) {
            self::assertSame('', $r['embeds'][0]['vars'][$var], "\${$var} blank");
        }
        self::assertSame('Test Collective', $r['embeds'][0]['vars']['luster_site_name']);
        self::assertStringNotContainsString('page-data.php', (string) $r['log']);
    }

    public function testComingBackToTheListingBlanksAnotherListingsNumbers(): void
    {
        $back = [
            'the same listing' => 1,
            'no listing'       => 0,
            'a wrong ID'       => 9,
        ];
        foreach ($back as $name => $listing) {
            $r = $this->page('owned', [
                self::pageData(1),
                ['do' => 'embed', 'embed' => 'stats', 'listing' => 2, 'carry' => true],
                self::pageData($listing, ['carry' => true]),
            ]);
            [, $sun, $after] = $r['embeds'];

            self::assertSame(1, $sun['vars']['luster_stat_approved'], 'Sun\'s box counted Sun\'s one fan');
            self::assertSame(2, $sun['vars']['_lusterStatsListingId']);
            foreach (self::STATS as $var) {
                self::assertSame('', $after['vars'][$var], "{$name}: \${$var} blank, not Sun's");
            }
            self::assertSame(0, $after['vars']['_lusterStatsListingId'], $name);
        }

        // Back to the same listing: Moon's title, not Sun's.
        $r = $this->page('owned', [
            self::pageData(1),
            ['do' => 'embed', 'embed' => 'stats', 'listing' => 2, 'carry' => true],
            self::pageData(1, ['carry' => true]),
        ]);
        self::assertSame('Sun FL', $r['embeds'][1]['vars']['luster_listing_title'], 'The box changed it (option A)');
        self::assertSame('Moon FL', $r['embeds'][2]['vars']['luster_listing_title'], 'and page-data switched it back');
    }

    public function testAStatsBoxForTheSameListingKeepsItsNumbers(): void
    {
        // The older "stats first, header after" layout.
        $r = $this->page('owned', [
            ['do' => 'embed', 'embed' => 'stats', 'listing' => 1],
            self::pageData(1, ['carry' => true]),
        ]);
        $after = $r['embeds'][1]['vars'];

        self::assertSame(1, $after['luster_stat_approved']);
        self::assertSame(1, $after['_lusterStatsListingId']);
    }

    public function testTheSameHoldsThroughABridge(): void
    {
        // A native box for Moon, then a bridge's box for Sun, then back to Moon.
        $r = $this->page('owned', [
            ['do' => 'embed', 'embed' => 'stats', 'listing' => 1],
            ['do' => 'bridge', 'set' => 'fanatically', 'file' => 'stats', 'page' => ['luster_fanlisting_id' => 2], 'carry' => true],
            self::pageData(1, ['carry' => true]),
        ]);
        [, $bridge, $after] = $r['embeds'];
        self::assertSame(2, $bridge['vars']['_lusterStatsListingId'], 'The bridge handed the marker back');
        self::assertSame('', $after['vars']['luster_stat_approved'], 'Sun\'s numbers blanked');

        // A bridge's box for Moon, then page-data for Moon: kept.
        $r = $this->page('owned', [
            ['do' => 'bridge', 'set' => 'fanatically', 'file' => 'stats', 'page' => ['luster_fanlisting_id' => 1]],
            self::pageData(1, ['carry' => true]),
        ]);
        self::assertSame(1, $r['embeds'][1]['vars']['luster_stat_approved']);

        // A bridge's box that stops early hands back marker 0.
        $r = $this->page('owned', [
            ['do' => 'sql', 'sql' => 'UPDATE owned SET status = 1 WHERE listingid = 2'],
            ['do' => 'bridge', 'set' => 'fanatically', 'file' => 'stats', 'page' => ['luster_fanlisting_id' => 2]],
        ]);
        self::assertSame(0, $r['embeds'][0]['vars']['_lusterStatsListingId']);
        self::assertArrayHasKey('_lusterStatsListingId', CompatBridge::EXPORTS['stats']);
        self::assertSame(0, CompatBridge::EXPORTS['stats']['_lusterStatsListingId']);
    }

    public function testABrokenConfigBlanksEverythingAndThePageCarriesOn(): void
    {
        $r = $this->page('owned', [
            ['do' => 'tree_bootstrap', 'php' => "<?php\nthrow new RuntimeException('the config is broken');\n"],
            self::pageData(1, ['display_errors' => true]),
            ['do' => 'tree_bootstrap'],
            ['do' => 'embed', 'embed' => 'members', 'listing' => 1],
        ]);
        [$pageData, $members] = $r['embeds'];

        self::assertSame('', $pageData['printed']);
        foreach (array_merge(self::LISTING, self::SITE) as $var) {
            self::assertSame('', $pageData['vars'][$var], "\${$var} blank");
        }
        self::assertTrue($pageData['handler_kept']);
        self::assertTrue($pageData['buffer_level_kept']);
        self::assertStringContainsString('the config is broken', (string) $r['log']);
        self::assertStringContainsString('fl-embed--members', $members['html'], 'The page went on: the members list draws');
    }

    public function testAWarningIsLoggedNotPrintedAndTheValuesStillLoad(): void
    {
        $r = $this->page('owned', [
            ['do' => 'tree_bootstrap', 'php' => "<?php\n\$lusterTestUnset = \$aVariableThatIsNotSet;\nreturn \$GLOBALS['lusterHarnessApp'];\n"],
            self::pageData(1, ['display_errors' => true]),
        ]);
        $drawn = $r['embeds'][0];

        self::assertSame('', $drawn['printed'], 'Not printed, though display_errors is on');
        self::assertSame('Moon FL', $drawn['vars']['luster_listing_title'], 'The values still load');
        self::assertTrue($drawn['handler_kept']);
        self::assertTrue($drawn['buffer_level_kept']);
        self::assertStringContainsString('aVariableThatIsNotSet', (string) $r['log']);
    }

    public function testTheMetaDescriptionSaysTheListingsOwnType(): void
    {
        // The harness saves 'fanlisting', the word an older Luster saved; it counts as 'listing'.
        $types = [
            'owned' => [
                'fanlisting' => 'A fanlisting for The Moon FL',
                'listing'    => 'A fanlisting for The Moon FL',
                'clique'     => 'A clique for The Moon FL',
                'collective' => 'A collective for The Moon FL',
                'shrine'     => 'A shrine for The Moon FL',
                'webring'    => 'A webring for The Moon FL',
                'other'      => 'A listing for The Moon FL',
            ],
            'enth' => [
                'clique' => 'A clique for The Moon FL',
                'other'  => 'A listing for The Moon FL',
            ],
        ];
        foreach ($types as $layout => $cases) {
            foreach ($cases as $type => $expected) {
                $vars = $this->page($layout, [
                    ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET listing_type = '{$type}' WHERE fanlisting_id = 1"],
                    self::pageData(1),
                ])['embeds'][0]['vars'];

                self::assertSame($expected, $vars['luster_meta_description'], "{$layout}: {$type}");
            }
        }
    }

    public function testWithNoTypeSavedTheRegistrysTypeIsUsed(): void
    {
        $nothingSaved = [
            'NULL'   => 'UPDATE lstr_fanlisting_settings SET listing_type = NULL WHERE fanlisting_id = 1',
            'blank'  => "UPDATE lstr_fanlisting_settings SET listing_type = '' WHERE fanlisting_id = 1",
            'no row' => 'DELETE FROM lstr_fanlisting_settings WHERE fanlisting_id = 1',
        ];
        foreach ($nothingSaved as $case => $sql) {
            $vars = $this->page('owned', [
                ['do' => 'sql', 'sql' => 'ALTER TABLE owned ADD COLUMN listingtype TEXT NULL'],
                ['do' => 'sql', 'sql' => "UPDATE owned SET listingtype = 'Clique' WHERE listingid = 1"],
                ['do' => 'sql', 'sql' => $sql],
                self::pageData(1),
            ])['embeds'][0]['vars'];

            self::assertSame('A clique for The Moon FL', $vars['luster_meta_description'], $case);
        }
    }

    public function testASavedTypeBeatsTheRegistrysAndTheSubjectIsEscaped(): void
    {
        $vars = $this->page('owned', [
            ['do' => 'sql', 'sql' => 'ALTER TABLE owned ADD COLUMN listingtype TEXT NULL'],
            ['do' => 'sql', 'sql' => "UPDATE owned SET listingtype = 'clique', subject = 'Moon & <Sun>' WHERE listingid = 1"],
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET listing_type = 'listing' WHERE fanlisting_id = 1"],
            self::pageData(1),
        ])['embeds'][0]['vars'];

        self::assertSame('A fanlisting for Moon &amp; &lt;Sun&gt;', $vars['luster_meta_description']);
    }

    public function testAnOwnersDescriptionIsTheMetaDescriptionWhateverTheType(): void
    {
        $vars = $this->page('owned', [
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET listing_type = 'clique', description = 'All about the moon' WHERE fanlisting_id = 1"],
            self::pageData(1),
        ])['embeds'][0]['vars'];

        self::assertSame('All about the moon', $vars['luster_meta_description']);
    }

    public function testAFailedTypeReadFallsBackToTheRegistryAndBlanksNothing(): void
    {
        $r = $this->page('owned', [
            ['do' => 'sql', 'sql' => 'ALTER TABLE owned ADD COLUMN listingtype TEXT NULL'],
            ['do' => 'sql', 'sql' => "UPDATE owned SET listingtype = 'shrine' WHERE listingid = 1"],
            ['do' => 'sql', 'sql' => "UPDATE lstr_fanlisting_settings SET listing_type = 'clique' WHERE fanlisting_id = 1"],
            ['do' => 'fail_on', 'regex' => '/SELECT listing_type FROM lstr_fanlisting_settings/'],
            self::pageData(1, ['display_errors' => true]),
        ]);
        $drawn = $r['embeds'][0];

        self::assertSame('', $drawn['printed']);
        self::assertSame('A shrine for The Moon FL', $drawn['vars']['luster_meta_description'], "The registry's type");
        self::assertSame('Moon FL', $drawn['vars']['luster_listing_title'], 'The rest still loads');
        self::assertSame('current', $drawn['vars']['luster_listing_status']);
    }

    public function testAFailedReadBlanksTheListingButKeepsTheSite(): void
    {
        $reads = [
            'the listing'     => '/FROM owned WHERE/',
            'the description' => '/SELECT description FROM lstr_fanlisting_settings/',
            'the picture'     => '/SELECT image FROM lstr_fanlisting_settings/',
            'the lifecycle'   => '/FROM lstr_listing_lifecycle/',
        ];
        foreach ($reads as $name => $regex) {
            $r = $this->page('owned', [
                ['do' => 'fail_on', 'regex' => $regex],
                self::pageData(1, ['display_errors' => true]),
            ]);
            $drawn = $r['embeds'][0];

            self::assertSame('', $drawn['printed'], $name);
            foreach (self::LISTING as $var) {
                self::assertSame('', $drawn['vars'][$var], "{$name}: \${$var} blank");
            }
            self::assertSame('Test Collective', $drawn['vars']['luster_site_name'], "{$name}: the site stays");
            self::assertStringContainsString('page-data.php', (string) $r['log'], "{$name}: logged");
        }
    }

    public function testTheCreditLineAndTheVisitorCheckGoToTheNextEmbed(): void
    {
        $r = $this->page('owned', [
            ['do' => 'admin_user'],
            ['do' => 'sql', 'sql' => "UPDATE lstr_site_settings SET setting_value = '1 1' WHERE setting_key = 'scheduled_checks_next_due'"],
            self::pageData(1),
            ['do' => 'embed', 'embed' => 'members', 'listing' => 1, 'same_page' => true],
        ]);
        [$pageData, $members] = $r['embeds'];

        self::assertStringNotContainsString('luster-checks.js', $pageData['html'] . $pageData['printed']);
        self::assertSame(1, substr_count($members['html'], 'luster-checks.js'), 'The visitor check went to the members list');
        self::assertStringContainsString('fl-powered-by', $members['html'], 'and so did "Powered by Luster"');
    }

    public function testTheFileChecksAreInsideTheProtectedBlock(): void
    {
        // is_file() can warn (an open_basedir limit), so it has to run with the block's
        // own error handler and buffer in place.
        $source  = (string) file_get_contents(dirname(__DIR__, 2) . '/public/embed/page-data.php');
        $handler = strpos($source, 'set_error_handler(');
        $buffer  = strpos($source, 'ob_start();');
        $check   = strpos($source, 'is_file(');

        self::assertNotFalse($handler);
        self::assertNotFalse($check);
        self::assertLessThan($check, $handler);
        self::assertLessThan($check, $buffer);
    }
}
