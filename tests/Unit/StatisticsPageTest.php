<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\StatisticsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Extended Stats, unit E2: the Statistics page, drawn whole (admin layout included)
 * by its real controller on SQLite, for both database layouts. Join dates are this
 * month and last, worked out from today, so the 12-month window always holds them.
 *
 * Each test runs in its own process: the admin layout needs LUSTER_BASE.
 */
final class StatisticsPageTest extends TestCase
{
    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private Application $app;

    private TracingPdo $pdo;

    private bool $enth = false;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    private function fixture(bool $enth = false): void
    {
        $this->enth = $enth;
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_statspage_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export([
            'enth_table_prefix' => $enth ? 'enth_' : '', 'app_url' => 'https://luster.test', 'db_name' => 'luster_test', 'timezone' => 'UTC',
        ], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        $this->pdo->quiet("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, dbtable TEXT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', opened TEXT NULL)");
        $this->pdo->quiet("CREATE TABLE enth_fanlistings (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '', category_id INTEGER NULL,
            upcoming INTEGER NOT NULL DEFAULT 0, trouble INTEGER NOT NULL DEFAULT 0, additional_info TEXT NOT NULL DEFAULT '', opened TEXT NULL)");
        $this->pdo->quiet('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY, approved_by TEXT NULL, last_updated TEXT NULL)');
        $this->pdo->quiet('CREATE TABLE lstr_listing_lifecycle (fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL)');
        $this->pdo->quiet("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'custom')");
        $this->pdo->quiet('CREATE TABLE lstr_listing_categories (fanlisting_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $this->pdo->quiet('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->pdo->quiet("CREATE TABLE lstr_error_log (id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL DEFAULT 'error',
            message TEXT NOT NULL, source TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
    }

    /** A listing and, unless $table is false, its member table. Returns its id. */
    private function listing(string $prefix, string $name, bool $table = true, string $approvedBy = '', int $status = 2): int
    {
        if ($this->enth) {
            $this->pdo->prepare('INSERT INTO enth_fanlistings (name, subject, dbprefix, upcoming) VALUES (?, ?, ?, ?)')->execute([$name, $name, $prefix, $status === 1 ? 1 : 0]);
        } else {
            $this->pdo->prepare('INSERT INTO owned (title, subject, dbtable, status) VALUES (?, ?, ?, ?)')->execute([$name . ' Fanlisting', $name, $prefix, $status]);
        }
        $id = (int) $this->pdo->lastInsertId();
        if ($approvedBy !== '') {
            $this->pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, approved_by) VALUES (?, ?)')->execute([$id, $approvedBy]);
        }
        if ($table) {
            $name = $this->enth ? $prefix . 'members' : $prefix;
            $this->pdo->quiet("CREATE TABLE IF NOT EXISTS `{$name}` (email TEXT, name TEXT NOT NULL DEFAULT '', country TEXT NULL, added TEXT NULL,
                pending INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 1)");
        }

        return $id;
    }

    private function member(string $prefix, ?string $added, ?string $country = 'Canada', bool $pending = false): void
    {
        $table = $this->enth ? $prefix . 'members' : $prefix;
        $this->pdo->prepare("INSERT INTO `{$table}` (email, country, added, pending, approved) VALUES ('f@x.test', ?, ?, ?, ?)")
            ->execute([$country, $added, $pending ? 1 : 0, $pending ? 0 : 1]);
    }

    private static function thisMonth(): string
    {
        return gmdate('Y-m-01');
    }

    private static function lastMonth(): string
    {
        $year  = (int) gmdate('Y');
        $month = (int) gmdate('n') - 1;

        return $month === 0 ? sprintf('%04d-12-01', $year - 1) : sprintf('%04d-%02d-01', $year, $month);
    }

    /** @param array<string, string> $query */
    private function page(array $query = []): string
    {
        $response = (new StatisticsController($this->app))->index(new Request($query, [], ['REQUEST_METHOD' => 'GET'], [], []), []);
        self::assertSame(200, $response->getStatus());

        return $response->getBody();
    }

    /** The table whose caption starts with $caption, as plain text rows of cells joined by " | ". */
    private static function rows(string $html, string $caption): array
    {
        $at = strpos($html, '<caption class="sr-only">' . $caption);
        self::assertNotFalse($at, "a table captioned \"{$caption}\"");
        $end   = strpos($html, '</table>', $at);
        $table = substr($html, $at, $end - $at);
        preg_match('#<tbody>(.*)</tbody>#s', $table, $body);
        preg_match_all('#<tr>(.*?)</tr>#s', $body[1] ?? '', $trs);

        return array_map(static function (string $tr): string {
            preg_match_all('#<td[^>]*>(.*?)</td>#s', $tr, $cells);

            return implode(' | ', array_map(static fn(string $c): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $cells[1]));
        }, $trs[1]);
    }

    // -----------------------------------------------------------------------
    // The whole page
    // -----------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testThePageShowsGrowthCountriesAndEachListingForEveryListing(): void
    {
        $this->fixture();
        $moon = $this->listing('moon', 'Moon', approvedBy: 'tfl');
        $sun  = $this->listing('sun', 'Sun');
        $this->member('moon', self::lastMonth(), 'France');
        $this->member('moon', self::thisMonth(), 'france');
        $this->member('moon', '2001-01-01', 'Canada');
        $this->member('moon', null, '');
        $this->member('moon', self::thisMonth(), 'Peru', pending: true);
        $this->member('sun', self::thisMonth(), 'Canada');

        $html = $this->page();

        self::assertStringContainsString('Counts are memberships, not people', $html);
        self::assertMatchesRegularExpression('#<a href="https://luster.test/admin/statistics" class="nav-item active">#', $html, 'the sidebar entry, current');
        self::assertStringContainsString('<option value="" selected>All listings</option>', $html);
        self::assertStringContainsString('<option value="' . $moon . '">Moon</option>', $html);
        self::assertStringContainsString('<option value="' . $sun . '">Sun</option>', $html);

        $growth = self::rows($html, 'Members who joined each month');
        self::assertCount(12, $growth);
        self::assertSame(date('M Y', (int) strtotime(self::lastMonth())) . ' | 1 | 2', $growth[10], 'the total starts from the member who joined before');
        self::assertSame(date('M Y', (int) strtotime(self::thisMonth())) . ' (so far) | 2 | 4', $growth[11], 'this month is marked as not over');
        self::assertStringContainsString('1 joined before', $html);
        self::assertStringContainsString('1 member has no join date Luster can use', $html);
        self::assertStringContainsString('Growth counts today\'s members by the day they joined.', $html);

        self::assertSame(['Canada | 2 | 40%', 'France | 2 | 40%', 'No country given | 1 | 20%'], self::rows($html, 'Approved members by country'), 'a tie goes alphabetically');

        self::assertSame([
            'Moon | Current | TFL | 4 | 1 | 2 | ' . date('j M Y', (int) strtotime(self::thisMonth())),
            'Sun | Current | No network | 1 | 0 | 1 | ' . date('j M Y', (int) strtotime(self::thisMonth())),
        ], self::rows($html, 'Each listing'));
        self::assertStringContainsString('href="https://luster.test/admin/members?listing_id=' . $moon . '&amp;status=all"', $html);
        self::assertSame(['Current | 2', 'Upcoming | 0', 'Troubled | 0', 'Past | 0'], self::rows($html, 'Listings by status'));
        self::assertSame(['TFL | 1', 'TAFL | 0', 'No network | 1'], self::rows($html, 'Listings by network'));
        self::assertSame(['No category | 2'], self::rows($html, 'Listings by category'));
        self::assertStringNotContainsString('Not counted here', $html);
    }

    /** @runInSeparateProcess */
    public function testOneListingPickedNarrowsEveryCardAndTheFormKeepsBothChoices(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $sun = $this->listing('sun', 'Sun');
        $this->member('moon', self::thisMonth(), 'France');
        $this->member('moon', self::thisMonth(), 'France');
        $this->member('sun', self::thisMonth(), 'Chile');

        $html = $this->page(['listing_id' => (string) $sun]);

        self::assertStringContainsString('<option value="' . $sun . '" selected>Sun</option>', $html);
        $growth = self::rows($html, 'Members who joined each month');
        self::assertSame(date('M Y', (int) strtotime(self::thisMonth())) . ' (so far) | 1 | 1', end($growth), "growth too: Sun's one, not Moon's two");
        self::assertSame(['Chile | 1 | 100%'], self::rows($html, 'Approved members by country'));
        self::assertCount(1, self::rows($html, 'Each listing'));
        self::assertStringContainsString('<option value="12" selected>Growth: 12 months</option>', $html, 'one form holds both choices');
        self::assertStringContainsString('href="https://luster.test/admin/statistics" class="btn btn-quaternary btn-sm">All listings</a>', $html);
    }

    /** @runInSeparateProcess */
    public function testAnythingTheAddressDoesntKnowIsAllListingsAndTwelveMonths(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth());

        foreach ([['listing_id' => '999'], ['listing_id' => 'moon'], ['listing_id' => '-1'], ['months' => '7'], ['months' => 'ALL'], ['months' => ['12']], ['listing_id' => ['1']]] as $query) {
            // Not even a warning ("Array to string conversion" for ?months[]=12).
            set_error_handler(static function (int $level, string $message): never {
                throw new \ErrorException($message, 0, $level);
            });
            try {
                $html = $this->page($query);
            } finally {
                restore_error_handler();
            }
            self::assertStringContainsString('<option value="" selected>All listings</option>', $html, json_encode($query));
            self::assertStringContainsString('<option value="12" selected>Growth: 12 months</option>', $html, json_encode($query));
            self::assertCount(12, self::rows($html, 'Members who joined each month'));
        }
    }

    /** @runInSeparateProcess */
    public function testTwentyFourMonthsAndAllTime(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth());
        $this->member('moon', '2001-03-09');

        $two = $this->page(['months' => '24']);
        self::assertStringContainsString('<option value="24" selected>Growth: 24 months</option>', $two);
        self::assertCount(24, self::rows($two, 'Members who joined each month'));

        $all   = $this->page(['months' => 'all']);
        $rows  = self::rows($all, 'Members who joined each month');
        self::assertStringContainsString('<option value="all" selected>Growth: All time</option>', $all);
        self::assertSame('Mar 2001 | 1 | 1', $rows[0], 'all time starts at the oldest join');
        self::assertStringEndsWith(' | 1 | 2', end($rows));
        self::assertStringNotContainsString('joined before', $all);
        self::assertStringContainsString('<select name="months" id="stats-months" class="form">', $all, 'a plain select in the GET form: no JavaScript, every width');
    }

    // -----------------------------------------------------------------------
    // What isn't counted
    // -----------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testListingsThatCantBeCountedShowADashAndAreNamed(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth());
        $this->listing('gone', 'Gone', table: false);
        $this->listing('', 'Blank', table: false);
        $broken = $this->listing('broken', 'Broken', table: false);
        $this->pdo->quiet('CREATE TABLE broken (email TEXT, country TEXT NULL, pending INTEGER NOT NULL DEFAULT 0)');

        $html = $this->page();

        self::assertStringContainsString('Not counted here:', $html);
        self::assertStringContainsString('<li>Gone: it has no member table.</li>', $html);
        self::assertStringContainsString('<li>Blank: it has no member table.</li>', $html);
        self::assertMatchesRegularExpression("#<li>Broken: its member table couldn't be read \\(database error[^)]*\\)\\.</li>#", $html);
        $rows = self::rows($html, 'Each listing');
        self::assertContains('Gone | Current | No network | —Not counted | —Not counted | —Not counted | No member table', $rows);
        self::assertContains("Broken | Current | No network | —Not counted | —Not counted | —Not counted | Couldn't be read", $rows);
        self::assertContains('Moon | Current | No network | 1 | 0 | 1 | ' . date('j M Y', (int) strtotime(self::thisMonth())), $rows, 'the healthy table still counts');
        self::assertNotNull($broken);
    }

    /** @runInSeparateProcess */
    public function testASharedTableIsMarkedOnEachListing(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->listing('moon', 'Sun');
        $this->member('moon', self::thisMonth());

        $rows = self::rows($this->page(), 'Each listing');

        self::assertStringStartsWith('Moon Shares its member table with Sun, so those members count for each. | Current', $rows[0]);
        self::assertStringStartsWith('Sun Shares its member table with Moon, so those members count for each. | Current', $rows[1]);
    }

    /** @runInSeparateProcess */
    public function testNoListingsYetSaysSoAndDrawsNoCards(): void
    {
        $this->fixture();

        $html = $this->page();

        self::assertStringContainsString("There are no listings yet, so there's nothing to count.", $html);
        self::assertStringNotContainsString('<caption', $html);
    }

    /** @runInSeparateProcess */
    public function testAFailedReadShowsABoxAndNothingHalfRead(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth());
        // The page's own read of the listings; the sidebar's count reads them again after.
        $this->pdo->failOn    = '/^SELECT \* FROM owned/';
        $this->pdo->failTimes = 1;

        $html = $this->page();

        self::assertStringContainsString("Luster couldn't read your listings and members just now.", html_entity_decode($html, ENT_QUOTES));
        self::assertStringNotContainsString('<caption', $html);
        self::assertStringNotContainsString('<option', $html, 'no picker either');
        $logged = $this->pdo->query("SELECT message FROM lstr_error_log")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $logged);
        self::assertStringStartsWith('Statistics could not be read: ', (string) $logged[0]);
    }

    /**
     * The names are read, then the numbers fail: the page shows neither.
     *
     * @runInSeparateProcess
     */
    public function testAReadThatFailsPartwayShowsNothingItHadRead(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth());
        // The second read of the listings is the numbers' own (the first gave the names).
        $seen = 0;
        $this->pdo->failWhen = static function (string $sql) use (&$seen): bool {
            return str_starts_with($sql, 'SELECT * FROM owned') && ++$seen === 2;
        };

        $html = $this->page();

        self::assertSame(3, $seen, 'the names, the numbers (failed), then the sidebar\'s own count');
        self::assertStringContainsString("Luster couldn't read your listings and members just now.", html_entity_decode($html, ENT_QUOTES));
        self::assertStringNotContainsString('<option', $html, 'not even the names it had');
        self::assertStringNotContainsString('<caption', $html);
    }

    /**
     * A member table missing its pending column can't be read: the numbers name it, and
     * the sidebar's own pending count, which reads every table again, skips it too.
     *
     * @runInSeparateProcess
     */
    public function testATableTheSidebarCantCountEitherStillLeavesThePageStanding(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->member('moon', self::thisMonth(), 'Peru');
        $this->member('moon', self::thisMonth(), 'Chile', pending: true);
        $this->listing('broken', 'Broken', table: false);
        $this->pdo->quiet('CREATE TABLE broken (email TEXT, country TEXT NULL, added TEXT NULL)');

        $html = $this->page();

        self::assertMatchesRegularExpression("#<li>Broken: its member table couldn't be read \(database error[^)]*\)\.</li>#", $html);
        self::assertSame(['Peru | 1 | 100%'], self::rows($html, 'Approved members by country'), 'the healthy table still counts');
        self::assertMatchesRegularExpression('#/admin/members" class="nav-item">.*?Members\s*<span class="badge badge-pending ml-auto">1</span>#s', $html, "the sidebar still counts Moon's pending member, after Broken");
    }

    /** @runInSeparateProcess */
    public function testARegistryThatCantBeReadAtAllStillGetsThePage(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->pdo->failOn = '/^SELECT \* FROM owned/';

        $html = $this->page();

        self::assertStringContainsString("Luster couldn't read your listings and members just now.", html_entity_decode($html, ENT_QUOTES));
        self::assertStringNotContainsString('<caption', $html);
    }

    /**
     * Unit E3: each card has its chart (Growth has two, joined and total, each on its
     * own scale), described in a sentence, and still every table.
     *
     * @runInSeparateProcess
     */
    public function testEveryCardHasItsChartsAndStillItsTables(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->listing('sun', 'Sun');
        $this->listing('gone', 'Gone', table: false);
        $this->member('moon', self::lastMonth(), 'France');
        $this->member('moon', self::thisMonth(), 'France');
        $this->member('sun', self::thisMonth(), 'Chile');

        $html = $this->page();

        preg_match_all('# role="img" aria-label="([^"]*)"#', $html, $charts);
        self::assertCount(4, $charts[1]);
        self::assertStringStartsWith('Members who joined each month, ', $charts[1][0]);
        self::assertStringEndsWith(': from 0 to 2 a month.', $charts[1][0]);
        self::assertStringStartsWith('Total members after each month, ', html_entity_decode($charts[1][1]));
        self::assertStringEndsWith(' 3 now.', $charts[1][1]);
        self::assertSame('Approved members by country, most first: France has the most, 2 of 3.', $charts[1][2]);
        self::assertSame('Approved members per listing, most first: Moon has the most, 2.', $charts[1][3]);
        self::assertStringContainsString('<title>' . date('M Y', (int) strtotime(self::thisMonth())) . ' (so far): 2</title>', $html);
        self::assertStringNotContainsString('title="Gone: ', $html, "a listing that isn't counted has no bar");

        foreach (['Members who joined each month', 'Approved members by country', 'Each listing', 'Listings by status'] as $caption) {
            self::assertNotSame([], self::rows($html, $caption), "the {$caption} table is still there");
        }
    }

    // -----------------------------------------------------------------------
    // Both layouts, statuses, categories, escaping
    // -----------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testTheEnthusiastLayout(): void
    {
        $this->fixture(enth: true);
        $this->listing('moon_', 'Moon', status: 1);
        $this->member('moon_', self::thisMonth(), 'Japan');
        $this->member('moon_', self::thisMonth(), 'Japan', pending: true);

        $html = $this->page();

        self::assertSame(['Japan | 1 | 100%'], self::rows($html, 'Approved members by country'));
        self::assertSame(['Moon | Upcoming | No network | 1 | 1 | 1 | ' . date('j M Y', (int) strtotime(self::thisMonth()))], self::rows($html, 'Each listing'));
        self::assertSame(['Current | 0', 'Upcoming | 1', 'Troubled | 0', 'Past | 0'], self::rows($html, 'Listings by status'));
    }

    /** @runInSeparateProcess */
    public function testCategoriesAndPastListings(): void
    {
        $this->fixture();
        $moon = $this->listing('moon', 'Moon');
        $sun  = $this->listing('sun', 'Sun');
        $this->pdo->quiet("INSERT INTO lstr_categories (id, name, source) VALUES (10, 'Movies', 'tfl'), (20, 'Movies', 'tafl'), (30, 'Music', 'custom')");
        $this->pdo->quiet("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$moon}, 10), ({$moon}, 30), ({$sun}, 20)");
        $this->pdo->quiet("INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES ({$sun}, 'closed')");

        $html = $this->page();

        self::assertSame(['Movies (TAFL) | 1', 'Movies (TFL) | 1', 'Music | 1'], self::rows($html, 'Listings by category'), "two networks' Movies stay apart; your own categories have no network");
        self::assertSame(['Current | 1', 'Upcoming | 0', 'Troubled | 0', 'Past | 1'], self::rows($html, 'Listings by status'));
        self::assertStringContainsString('A listing in two categories counts in both', $html);
    }

    /** @runInSeparateProcess */
    public function testATinyShareIsNeverZeroAndAnEmptyListingHasNoNewestMember(): void
    {
        $this->fixture();
        $this->listing('moon', 'Moon');
        $this->listing('sun', 'Sun');
        $this->member('moon', self::thisMonth(), 'Peru');
        for ($i = 0; $i < 200; $i++) {
            $this->member('moon', self::thisMonth(), 'Canada');
        }

        $html = $this->page();

        self::assertSame(['Canada | 200 | 100%', 'Peru | 1 | under 1%'], self::rows($html, 'Approved members by country'), '1 of 201 rounds to 0%');
        self::assertSame('Sun | Current | No network | 0 | 0 | 0 | No members yet', self::rows($html, 'Each listing')[1]);
        self::assertMatchesRegularExpression('#<a href="https://luster.test/admin/statistics" class="nav-item active"><span class="nav-icon"><svg[^>]*><path d="M3 3v16#', $html, 'the chart icon');
    }

    /** @runInSeparateProcess */
    public function testEveryNameAndCountryIsEscaped(): void
    {
        $this->fixture();
        $this->listing('moon', '<b>Moon & "Co"</b>');
        $this->member('moon', self::thisMonth(), '<i>Atlantis</i>');

        $html = $this->page();

        self::assertStringNotContainsString('<b>Moon', $html);
        self::assertStringNotContainsString('<i>Atlantis', $html);
        self::assertStringContainsString('&lt;b&gt;Moon &amp; &quot;Co&quot;&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;Atlantis&lt;/i&gt;', $html);
    }
}
