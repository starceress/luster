<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\ExtendedStatsRepo;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Extended Stats, unit E1: the numbers behind the Statistics page, on SQLite for both
 * layouts (TracingPdo, so a read can be made to fail). Today is fixed at 2026-12-02.
 */
final class ExtendedStatsRepoTest extends TestCase
{
    private const TODAY = '2026-12-02';

    /** Noon on TODAY, UTC (the fixture's site zone). */
    private const NOW = 1_796_212_800;

    private TracingPdo $pdo;

    private Database $db;

    private Config $config;

    private bool $enth = false;

    private function fixture(bool $enth = false, bool $junction = true): void
    {
        $this->enth = $enth;
        $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_stats_' . uniqid('', true) . '.php';
        file_put_contents($cfg, '<?php return ' . var_export(['enth_table_prefix' => $enth ? 'enth_' : '', 'timezone' => 'UTC'], true) . ';');
        $this->config = new Config($cfg);
        unlink($cfg);

        $this->pdo = TracingPdo::memory();
        $this->db  = new Database($this->config);
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($this->db, $this->pdo);

        $this->pdo->quiet("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, dbtable TEXT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
        $this->pdo->quiet("CREATE TABLE enth_fanlistings (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, upcoming INTEGER NOT NULL DEFAULT 0,
            trouble INTEGER NOT NULL DEFAULT 0, additional_info TEXT NOT NULL DEFAULT '')");
        $this->pdo->quiet('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, approved_by TEXT NULL)');
        $this->pdo->quiet('CREATE TABLE lstr_listing_lifecycle (fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL)');
        $this->pdo->quiet("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'custom')");
        if ($junction) {
            $this->pdo->quiet('CREATE TABLE lstr_listing_categories (fanlisting_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        }
    }

    private function stats(): ExtendedStatsRepo
    {
        return new ExtendedStatsRepo($this->db, $this->config, static fn(): int => self::NOW);
    }

    /** A listing and, unless $table is false, its member table. Returns its id. */
    private function listing(string $prefix, string $title = 'Moon', bool|string $table = true, int $status = 2, string $countryType = 'TEXT'): int
    {
        if ($this->enth) {
            $this->pdo->prepare('INSERT INTO enth_fanlistings (name, subject, dbprefix, upcoming, trouble) VALUES (?, ?, ?, ?, ?)')
                ->execute([$title, $title, $prefix, $status === 1 ? 1 : 0, $status === 0 ? 1 : 0]);
        } else {
            $this->pdo->prepare('INSERT INTO owned (title, subject, dbtable, status) VALUES (?, ?, ?, ?)')->execute([$title, $title, $prefix, $status]);
        }
        $id = (int) $this->pdo->lastInsertId();
        if ($table !== false) {
            $name = is_string($table) ? $table : ($this->enth ? $prefix . 'members' : $prefix);
            $this->pdo->quiet("CREATE TABLE IF NOT EXISTS `{$name}` (email TEXT, country {$countryType} NULL, added TEXT NULL, pending INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 1)");
        }

        return $id;
    }

    /** One membership: approved unless $pending. */
    private function member(string $table, ?string $added, ?string $country = 'Canada', bool $pending = false): void
    {
        $this->pdo->prepare("INSERT INTO `{$table}` (email, country, added, pending, approved) VALUES ('f@x.test', ?, ?, ?, ?)")
            ->execute([$country, $added, $pending ? 1 : 0, $pending ? 0 : 1]);
    }

    // -----------------------------------------------------------------------
    // Growth
    // -----------------------------------------------------------------------

    public function testGrowthCountsTwelveMonthsWithABaselineAndEverythingAddsUp(): void
    {
        $this->fixture();
        $this->listing('moon');
        foreach (['2025-01-15', '2024-02-29', '2026-03-01', '2026-03-31', '2026-12-01', '2026-12-02'] as $day) {
            $this->member('moon', $day);
        }
        foreach ([null, '', '0000-00-00', '2009-05-00', '2024-02-30', '2023-02-29', '2026-12-03', 'soon'] as $day) {
            $this->member('moon', $day);
        }
        $this->member('moon', '2026-06-10', 'Canada', true);

        $g = $this->stats()->growth(null, 12);

        self::assertSame(['2026-01', '2026-12'], [$g['first'], $g['last']]);
        self::assertCount(12, $g['months'], 'every month, 0 included');
        self::assertSame(2, $g['months']['2026-03']);
        self::assertSame(2, $g['months']['2026-12'], 'this month so far');
        self::assertSame(0, $g['months']['2026-06'], 'a pending member never counts');
        self::assertSame(2, $g['baseline'], '2025-01-15 and 2024-02-29 (a real leap day)');
        self::assertSame(8, $g['undated'], 'NULL, blank, zero, day 00, Feb 30, 2023-02-29, tomorrow, not a date');
        self::assertSame(14, $g['approved']);
        self::assertSame($g['approved'], $g['baseline'] + array_sum($g['months']) + $g['undated']);
    }

    public function testAllTimeStartsAtTheOldestUsableMonthAndTwentyFourGoBack(): void
    {
        $this->fixture();
        $this->listing('moon');
        $this->member('moon', '2024-02-29');
        $this->member('moon', '2026-11-30');
        $this->member('moon', '0000-00-00');

        $all = $this->stats()->growth(null, null);
        self::assertSame('2024-02', $all['first']);
        self::assertCount(35, $all['months']);
        self::assertSame(0, $all['baseline']);

        $two = $this->stats()->growth(null, 24);
        self::assertSame('2025-01', $two['first']);
        self::assertSame(1, $two['baseline']);
        self::assertSame($two['approved'], $two['baseline'] + array_sum($two['months']) + $two['undated']);
    }

    /**
     * The same moment is a different day, and month, in the site's zone than on a UTC
     * server: 23:30 UTC on Nov 30 is already Dec 1 at UTC+14.
     */
    public function testTodayAndTheWindowAreTheSitesOwn(): void
    {
        $instant = gmmktime(23, 30, 0, 11, 30, 2026);
        $results = [];
        foreach (['Pacific/Kiritimati', 'UTC'] as $zone) {
            $this->fixture();
            $cfg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_stats_tz_' . uniqid('', true) . '.php';
            file_put_contents($cfg, '<?php return ' . var_export(['enth_table_prefix' => '', 'timezone' => $zone], true) . ';');
            $config = new Config($cfg);
            unlink($cfg);
            $this->listing('moon');
            $this->member('moon', '2026-12-01');
            $this->member('moon', '2025-12-15');

            $results[$zone] = (new ExtendedStatsRepo($this->db, $config, static fn(): int => $instant))->growth(null, 12);
        }

        self::assertSame(['2026-01', '2026-12'], [$results['Pacific/Kiritimati']['first'], $results['Pacific/Kiritimati']['last']]);
        self::assertSame(1, $results['Pacific/Kiritimati']['months']['2026-12'], 'Dec 1 is today there');
        self::assertSame(1, $results['Pacific/Kiritimati']['baseline'], 'Dec 15 last year is before the window');
        self::assertSame(['2025-12', '2026-11'], [$results['UTC']['first'], $results['UTC']['last']]);
        self::assertSame(1, $results['UTC']['undated'], 'Dec 1 is still tomorrow');
        self::assertSame(1, $results['UTC']['months']['2025-12'], 'and last December is inside its window');
    }

    public function testAnEntirelyUndatedSetStillAddsUp(): void
    {
        $this->fixture();
        $this->listing('moon');
        foreach ([null, null, '0000-00-00'] as $day) {
            $this->member('moon', $day);
        }

        $g = $this->stats()->growth(null, 12);

        self::assertSame(0, array_sum($g['months']));
        self::assertSame(0, $g['baseline']);
        self::assertSame(3, $g['undated']);
        self::assertSame(3, $g['approved']);
        self::assertSame(['2026-12', '2026-12'], [($all = $this->stats()->growth(null, null))['first'], $all['last']], 'all time with no usable date: this month');
    }

    // -----------------------------------------------------------------------
    // Countries
    // -----------------------------------------------------------------------

    public function testCountriesMergeSpellingsAndTheBucketsAddUp(): void
    {
        $this->fixture();
        $this->listing('moon');
        foreach (['France', 'France', 'france', ' FRANCE ', 'Japan', 'canada', 'Canada', '', '   ', null, 'Peru'] as $country) {
            $this->member('moon', '2026-01-01', $country);
        }

        $c = $this->stats()->countries(null, 2);

        self::assertSame([['country' => 'France', 'count' => 4], ['country' => 'Canada', 'count' => 2]], $c['rows'], 'the most common spelling; a tie goes alphabetically');
        self::assertSame(2, $c['elsewhere'], 'Japan and Peru');
        self::assertSame(3, $c['none']);
        self::assertSame(11, $c['approved']);
        self::assertSame(4, $c['distinct'], 'France, Canada, Japan and Peru: the ones in "Everywhere else" count too, "No country given" never');
        self::assertSame($c['approved'], array_sum(array_column($c['rows'], 'count')) + $c['elsewhere'] + $c['none']);
    }

    public function testACaseInsensitiveCountryColumnIsGroupedByItsExactSpelling(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon', true, 2, 'TEXT COLLATE NOCASE');
        foreach (['france', 'France', 'France', 'France'] as $country) {
            $this->member('moon', '2026-01-01', $country);
        }

        self::assertSame([['country' => 'France', 'count' => 4]], $this->stats()->countries(null)['rows']);
    }

    public function testTablesInSeveralChunksAreMergedBeforeTheTopIsChosen(): void
    {
        $this->fixture();
        for ($i = 1; $i <= ExtendedStatsRepo::CHUNK + 5; $i++) {
            $this->listing('fl' . $i, 'Listing ' . $i);
            $this->member('fl' . $i, '2026-01-01', $i % 2 === 0 ? 'Peru' : 'peru');
        }
        $this->member('fl1', '2026-01-01', 'Chile');
        $this->member('fl105', '2026-01-01', 'Chile');

        $c = $this->stats()->countries(null, 1);

        self::assertSame([['country' => 'peru', 'count' => ExtendedStatsRepo::CHUNK + 5]], $c['rows'], '53 "peru" against 52 "Peru" across both chunks');
        self::assertSame(2, $c['elsewhere']);
        self::assertSame(2, $c['distinct'], 'Peru and Chile, each once across both chunks');
    }

    // -----------------------------------------------------------------------
    // Listings, and what can't be counted
    // -----------------------------------------------------------------------

    public function testEachListingAndTheThingsThatKeepOneFromBeingCounted(): void
    {
        $this->fixture();
        $moon   = $this->listing('moon', 'Moon');
        $sun    = $this->listing('MOON', 'Sun', false);
        $blank  = $this->listing('', 'Blank', false);
        $gone   = $this->listing('gone', 'Gone', false);
        $broken = $this->listing('broken', 'Broken', false);
        $comet  = $this->listing('comet', 'Comet');
        $this->pdo->quiet('CREATE TABLE broken (email TEXT, country TEXT, pending INTEGER NOT NULL DEFAULT 0)');
        $this->member('moon', '2026-01-05', 'Canada');
        $this->member('moon', '2026-05-05', 'Japan');
        $this->member('moon', '2026-06-01', 'Japan', true);
        $this->member('comet', '2025-01-01', 'Peru');

        $l = $this->stats()->listings(null);
        $rows = array_column($l['rows'], null, 'id');

        self::assertSame([2, 1, '2026-05-05', 2], [$rows[$moon]['approved'], $rows[$moon]['pending'], $rows[$moon]['newest'], $rows[$moon]['countries']]);
        self::assertSame([$sun], $rows[$moon]['shared_with'], 'MOON is the same table, ignoring case');
        self::assertSame(ExtendedStatsRepo::COUNTED, $rows[$sun]['state'], 'on SQLite, MOON is moon');
        self::assertSame([$moon], $rows[$sun]['shared_with']);
        self::assertSame(2, $rows[$sun]['approved'], 'a shared table counts for each listing');
        self::assertSame(ExtendedStatsRepo::NO_STORAGE, $rows[$blank]['state']);
        self::assertSame(ExtendedStatsRepo::NO_STORAGE, $rows[$gone]['state']);
        self::assertSame(ExtendedStatsRepo::UNREADABLE, $rows[$broken]['state'], 'no added column');
        self::assertStringStartsWith('database error', $rows[$broken]['reason']);
        self::assertNull($rows[$broken]['approved'], 'never 0');
        self::assertSame(1, $rows[$comet]['approved'], 'the healthy table in the failing chunk still counts');
        self::assertSame([ExtendedStatsRepo::NO_STORAGE => [$blank, $gone], ExtendedStatsRepo::UNREADABLE => [$broken]], $l['not_counted']);

        $g = $this->stats()->growth(null, 12);
        self::assertSame(5, $g['approved'], 'moon twice (Moon and Sun) and comet; broken left out');
    }

    public function testATableWhoseExistenceCantBeCheckedIsUnreadable(): void
    {
        $this->fixture();
        $moon = $this->listing('moon');
        $this->member('moon', '2026-01-01');
        $this->pdo->failWhen = static fn(string $sql): bool => str_starts_with($sql, 'SELECT 1 FROM `moon`');

        $l = $this->stats()->listings(null);

        self::assertSame(ExtendedStatsRepo::UNREADABLE, $l['rows'][0]['state']);
        self::assertSame([ExtendedStatsRepo::NO_STORAGE => [], ExtendedStatsRepo::UNREADABLE => [$moon]], $l['not_counted']);
    }

    public function testStatusesNetworksAndCategories(): void
    {
        $this->fixture();
        $current  = $this->listing('a', 'Current');
        $upcoming = $this->listing('b', 'Upcoming', true, 1);
        $trouble  = $this->listing('c', 'Troubled', true, 0);
        $closed   = $this->listing('d', 'Closed', true, 0);
        $this->pdo->quiet("INSERT INTO lstr_listing_lifecycle VALUES ({$closed}, 'closed')");
        $this->pdo->quiet("INSERT INTO lstr_fanlisting_settings VALUES ({$current}, 'tfl'), ({$closed}, 'tafl'), ({$upcoming}, '')");
        $this->pdo->quiet("INSERT INTO lstr_categories VALUES (10, 'Movies', 'tfl'), (20, 'Music', 'tfl')");
        $this->pdo->quiet("INSERT INTO lstr_listing_categories VALUES ({$current}, 10), ({$current}, 20), ({$closed}, 20)");

        $l = $this->stats()->listings(null);

        self::assertSame(['past' => 1, 'upcoming' => 1, 'troubled' => 1, 'current' => 1], $l['status'], 'Closed is past, not troubled');
        self::assertSame(['TFL' => 1, 'TAFL' => 1, 'none' => 2], $l['network']);
        self::assertSame([
            ['network' => 'TFL', 'name' => 'Movies', 'count' => 1],
            ['network' => 'TFL', 'name' => 'Music', 'count' => 2],
        ], $l['categories'], 'two categories count twice');
        self::assertSame(2, $l['no_category']);
        self::assertSame(['Movies', 'Music'], array_column(array_column($l['rows'], 'categories', 'id')[$current], 'name'));
        self::assertSame('troubled', array_column($l['rows'], 'status', 'id')[$trouble]);
    }

    public function testWithoutTheJunctionTableTheOldCategoryListsCount(): void
    {
        $this->fixture(false, false);
        $legacy = $this->listing('a', 'Legacy');
        $single = $this->listing('b', 'Single');
        $this->pdo->quiet("INSERT INTO lstr_categories VALUES (10, 'Movies', 'tfl'), (20, 'Music', 'tfl'), (30, 'Books', 'tfl')");
        $this->pdo->quiet("UPDATE owned SET catid = '|10|20|', category_id = 30 WHERE listingid = {$legacy}");
        $this->pdo->quiet("UPDATE owned SET category_id = 30 WHERE listingid = {$single}");

        $l = $this->stats()->listings(null);

        self::assertSame(['Movies', 'Music'], array_column(array_column($l['rows'], 'categories', 'id')[$legacy], 'name'), 'the list first');
        self::assertSame(['Books'], array_column(array_column($l['rows'], 'categories', 'id')[$single], 'name'), 'category_id when there is no list');
    }

    /** Two networks can each have a category of the same name; and "No category" can be a real one. */
    public function testCategoriesAreTheirNetworkAndNameTogether(): void
    {
        $this->fixture();
        $both  = $this->listing('a', 'Both');
        $named = $this->listing('b', 'Named');
        $other = $this->listing('c', 'Other');
        $this->listing('d', 'Bare');
        $this->pdo->quiet("INSERT INTO lstr_categories VALUES (10, 'Overlap', 'fan_one'), (20, 'Overlap', 'fan_two'), (30, 'No category', 'tfl')");
        $this->pdo->quiet("INSERT INTO lstr_listing_categories VALUES ({$both}, 10), ({$both}, 20), ({$named}, 30), ({$other}, 30)");

        $l = $this->stats()->listings(null);

        self::assertCount(2, array_column($l['rows'], 'categories', 'id')[$both], 'two categories, one name');
        self::assertSame([['No category', 2], ['Overlap', 1], ['Overlap', 1]], array_map(static fn(array $c): array => [$c['name'], $c['count']], $l['categories']));
        self::assertNotSame($l['categories'][1]['network'], $l['categories'][2]['network']);
        self::assertSame(1, $l['no_category'], 'Bare, counted apart from the category called "No category"');
    }

    /** One statement reads each chunk, so a member approved while it's read can't split the totals. */
    public function testEveryNumberComesFromOneReadOfTheMembers(): void
    {
        $this->fixture();
        $this->listing('moon');
        $this->member('moon', '2026-12-01');
        $this->member('moon', '2026-12-01', 'Canada', true);
        // Approve the pending member just before the members are read a second time, if
        // they ever are: the totals must still agree with each other.
        $reads = 0;
        $this->pdo->beforeStatement = function (string $sql) use (&$reads): void {
            if (str_contains($sql, 'FROM `moon` GROUP BY') || preg_match('/FROM `moon`(?! LIMIT 0)/', $sql) === 1) {
                $reads++;
                if ($reads === 2) {
                    $this->pdo->quiet('UPDATE moon SET pending = 0, approved = 1');
                }
            }
        };

        $stats = $this->stats();
        $g = $stats->growth(null, 12);
        $c = $stats->countries(null);

        self::assertSame(1, $reads, 'one read');
        self::assertSame($g['approved'], $g['baseline'] + array_sum($g['months']) + $g['undated']);
        self::assertSame(0, $g['undated']);
        self::assertSame($c['approved'], array_sum(array_column($c['rows'], 'count')) + $c['elsewhere'] + $c['none']);
        self::assertSame($g['approved'], $c['approved']);
    }

    public function testAPrefixIsTakenAsStoredLikeTheDashboard(): void
    {
        $this->fixture();
        $spaced = $this->listing(' moon ', 'Spaced', 'moon');
        $this->member('moon', '2026-01-01');

        $row = $this->stats()->listings(null)['rows'][0];

        self::assertSame([$spaced, ExtendedStatsRepo::NO_STORAGE], [$row['id'], $row['state']], '" moon " is not the table moon');
    }

    public function testOneListingPickedNarrowsEveryCard(): void
    {
        $this->fixture();
        $moon = $this->listing('moon', 'Moon');
        $this->listing('sun', 'Sun');
        $this->member('moon', '2026-01-01', 'Canada');
        $this->member('sun', '2026-01-01', 'Japan');
        $this->member('sun', '2026-02-01', 'Japan');

        $stats = $this->stats();

        self::assertSame(1, $stats->growth($moon, 12)['approved']);
        self::assertSame([['country' => 'Canada', 'count' => 1]], $stats->countries($moon)['rows']);
        self::assertSame([$moon], array_column($stats->listings($moon)['rows'], 'id'));
        self::assertSame(3, $stats->growth(null, 12)['approved'], 'and all of them, separately');
        self::assertSame([], $stats->listings(999)['rows'], 'a listing that isn\'t there: nothing');
    }

    public function testTheEnthLayoutReadsPrefixedTablesAndItsApprovedColumn(): void
    {
        $this->fixture(true);
        $id = $this->listing('fl_', 'Moon');
        $this->member('fl_members', '2026-03-03', 'Canada');
        $this->member('fl_members', '2026-04-03', 'Canada');
        $this->member('fl_members', '2026-03-04', 'Canada', true);

        $row = $this->stats()->listings(null)['rows'][0];

        self::assertSame([$id, 'fl_members', 2, 1], [$row['id'], $row['table'], $row['approved'], $row['pending']]);
        self::assertSame(1, $this->stats()->growth(null, 12)['months']['2026-03'], 'the pending one never counts');
    }
}
