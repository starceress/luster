<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\SearchController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\ListingRepo;
use Luster\Support\AdminSearch;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The admin Search (docs/PLAN_admin-search-2026-12-16.md): listings, members, affiliates
 * and joined listings, on both layouts, through the real repositories on SQLite.
 *
 * Star's decisions: the sidebar box links here (S1, checked in the browser); an email
 * address finds every listing that member is in, anything else member names (S2); the four
 * kinds of record (S3).
 */
final class AdminSearchTest extends TestCase
{
    private const BASE = 'https://luster.test';

    private string $root;
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
        if (isset($this->root)) {
            self::removeTree($this->root);
        }
    }

    // ------------------------------------------------------------------
    // What's typed
    // ------------------------------------------------------------------

    public function testTooShortTooLongAndOnlySpacesSearchNothing(): void
    {
        $search = $this->owned();
        foreach (['' => '', '   ' => '', 'a' => 'Type at least 2', ' a ' => 'Type at least 2', 'é' => 'Type at least 2', str_repeat('x', 101) => 'up to 100'] as $q => $says) {
            $r = $search->run((string) $q);
            self::assertSame([], $r['groups'], "'{$q}' searches nothing");
            if ($says === '') {
                self::assertSame('', $r['problem'], 'nothing typed says nothing');
            } else {
                self::assertStringContainsString($says, $r['problem']);
            }
        }
        self::assertSame('', $search->run(str_repeat('x', 100))['problem'], '100 is allowed');
        self::assertSame('', $search->run('日本')['problem'], 'two characters, however many bytes');
        self::assertSame('moon', $search->run('  moon  ')['query'], 'trimmed');
    }

    public function testWildcardsMatchOnlyThemselves(): void
    {
        $search = $this->owned();
        $names  = ['100% Fans', '1000 Fans', 'fan_art', 'fanXart', 'Bang!', 'Bangs', 'back\\slash', 'backslash'];
        foreach ($names as $i => $name) {
            $this->pdo->quietWith("INSERT INTO owned (subject, title, dbtable) VALUES (?, 'T', '')", [$name]);
            $this->pdo->quietWith("INSERT INTO fl_moon (email, name, pending) VALUES (?, ?, 0)", ["w{$i}@x.test", $name]);
            $this->pdo->quietWith("INSERT INTO lstr_affiliates (name, url, status) VALUES (?, 'https://a.test/', 'approved')", [$name]);
            $this->pdo->quietWith("INSERT INTO lstr_joined (name, url) VALUES (?, 'https://j.test/')", [$name]);
        }

        foreach (['100%' => '100% Fans', 'n_a' => 'fan_art', 'g!' => 'Bang!', 'k\\s' => 'back\\slash'] as $q => $only) {
            $r = $search->run($q);
            self::assertSame([$only], array_column($r['groups']['listings']['items'], 'subject'), "listings: {$q}");
            self::assertSame([$only], array_column($r['groups']['members']['items'], 'name'), "members: {$q}");
            self::assertSame([$only], array_column($r['groups']['affiliates']['items'], 'name'), "affiliates: {$q}");
            self::assertSame([$only], array_column($r['groups']['joined']['items'], 'name'), "joined: {$q}");
        }
        self::assertSame('%a!!b!%c!_d%', AdminSearch::contains('a!b%c_d'));
    }

    // ------------------------------------------------------------------
    // Members (S2)
    // ------------------------------------------------------------------

    public function testAnEmailFindsEveryListingThatMemberIsIn(): void
    {
        $search = $this->owned();
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, pending) VALUES ('target@x.test', 'Moon Me', 0), ('prefix.target@x.test', 'Other', 0)");
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, pending) VALUES ('target@x.test', 'Sun Me', 1)");
        $this->pdo->quiet("INSERT INTO fl_star (email, name, pending) VALUES ('target@x.test', 'Star Me', 2), ('xtarget@x.test', 'Near', 0)");

        $r = $search->run('target@x.test');

        self::assertTrue($r['by_email']);
        $members = $r['groups']['members'];
        self::assertSame(3, $members['total'], 'never prefix.target@ or xtarget@');
        self::assertSame(
            [['The Moon', 'Moon Me', 'approved'], ['The Star', 'Star Me', 'rejected'], ['The Sun', 'Sun Me', 'pending']],
            array_map(static fn (array $m): array => [$m['listing'], $m['name'], $m['status']], $members['items']),
            'each listing A to Z, with its status; the listing with no member table is skipped',
        );
        self::assertSame([], $members['problems'], 'a listing with no member table is no problem');
        self::assertSame([1, 3, 2], array_column($members['items'], 'listing_id'));
    }

    public function testAnythingElseSearchesMemberNamesOnTheEnthLayoutToo(): void
    {
        $search = $this->enth();
        $this->pdo->quiet("INSERT INTO enth_moon_members (email, name, approved) VALUES ('a@x.test', 'Anna Bell', 1), ('b@x.test', 'Bella', 0), ('c@x.test', 'Carl', 1)");
        $this->pdo->quiet("INSERT INTO enth_sun_members (email, name, approved) VALUES ('d@x.test', 'Isabella', 1)");

        $r = $search->run('bell');

        self::assertFalse($r['by_email']);
        self::assertSame(
            [['Anna Bell', 'approved', 'The Moon'], ['Bella', 'pending', 'The Moon'], ['Isabella', 'approved', 'The Sun']],
            array_map(static fn (array $m): array => [$m['name'], $m['status'], $m['listing']], $r['groups']['members']['items']),
        );
        self::assertSame(1, $search->run('d@x.test')['groups']['members']['total'], 'an exact email on enth_ too');
        self::assertSame(['The Moon'], array_column($search->run('moo')['groups']['listings']['items'], 'subject'));
        self::assertSame(['Moon Title'], array_column($search->run('moon title')['groups']['listings']['items'], 'title'), 'the title is `name` on enth_');
        $owned = (new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->search('sun title');
        self::assertSame(['The Sun'], array_map(static fn ($l): string => $l->subject, $owned), "Owned Listings' own search on enth_ too");
    }

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    public function testNextPagesBringExactlyTheRestInAFixedOrder(): void
    {
        $search = $this->owned();
        // Name matches spread over two of three tables: 12 in Moon, none in Star, 18 in Sun.
        foreach (range(1, 30) as $i) {
            $table = $i <= 12 ? 'fl_moon' : 'fl_sun';
            $this->pdo->quietWith("INSERT INTO {$table} (email, name, pending) VALUES (?, ?, 0)", [sprintf('m%02d@x.test', $i), sprintf('Match %02d', $i)]);
            $this->pdo->quietWith("INSERT INTO owned (subject, title, dbtable) VALUES (?, 'T', '')", [sprintf('Match Listing %02d', $i)]);
            $this->pdo->quietWith("INSERT INTO lstr_affiliates (name, url, status) VALUES (?, 'https://a.test/', 'approved')", [sprintf('Match %02d', $i)]);
            $this->pdo->quietWith("INSERT INTO lstr_joined (name, url) VALUES (?, 'https://j.test/')", [sprintf('Match %02d', $i)]);
        }

        foreach (['members' => 'email', 'listings' => 'id', 'affiliates' => 'id', 'joined' => 'id'] as $kind => $key) {
            $first  = $search->run('match', $kind, 1)['groups'][$kind];
            $second = $search->run('match', $kind, 2)['groups'][$kind];
            self::assertSame([30, 2, 25, 5], [$first['total'], $first['pages'], count($first['items']), count($second['items'])], $kind);
            $all = array_merge(array_column($first['items'], $key), array_column($second['items'], $key));
            self::assertCount(30, array_unique($all), "{$kind}: the second page is exactly the rest");
            self::assertSame($all, array_merge(
                array_column($search->run('match', $kind, 1)['groups'][$kind]['items'], $key),
                array_column($search->run('match', $kind, 2)['groups'][$kind]['items'], $key),
            ), "{$kind}: the same order every time");
            self::assertSame(2, $search->run('match', $kind, 9)['groups'][$kind]['page'], "{$kind}: past the last is the last");
        }

        $overview = $search->run('match');
        self::assertSame(['listings', 'members', 'affiliates', 'joined'], array_keys($overview['groups']));
        self::assertSame(['members'], array_keys($search->run('match', 'members', 2)['groups']), 'a kind alone');
        self::assertSame(1, $search->run('match', 'nonsense', 2)['groups']['members']['page'], 'an unknown kind is every kind, page 1');
    }

    public function testAPageThatStartsInOneTableGoesOnFromTheStartOfTheNext(): void
    {
        $search = $this->owned();
        // 30 in Moon, 30 in Sun: page 2 is Moon's last 5, then Sun's first 20.
        foreach (range(1, 60) as $i) {
            $table = $i <= 30 ? 'fl_moon' : 'fl_sun';
            $this->pdo->quietWith("INSERT INTO {$table} (email, name, pending) VALUES (?, ?, 0)", [sprintf('m%02d@x.test', $i), sprintf('Match %02d', $i)]);
        }

        $names = [];
        foreach ([1, 2, 3] as $page) {
            $names = array_merge($names, array_column($search->run('match', 'members', $page)['groups']['members']['items'], 'name'));
        }

        self::assertSame(array_map(static fn (int $i): string => sprintf('Match %02d', $i), range(1, 60)), $names);
    }

    public function testAnEmailInMoreThan25ListingsPagesToo(): void
    {
        $search = $this->owned();
        foreach (range(1, 27) as $i) {
            $table = sprintf('fl_many%02d', $i);
            $this->pdo->quiet("CREATE TABLE {$table} (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");
            $this->pdo->quietWith("INSERT INTO owned (subject, title, dbtable) VALUES (?, 'T', ?)", [sprintf('Many %02d', $i), $table]);
            $this->pdo->quiet("INSERT INTO {$table} (email, name) VALUES ('fan@x.test', 'Fan')");
        }

        $first  = $search->run('fan@x.test', 'members', 1)['groups']['members'];
        $second = $search->run('fan@x.test', 'members', 2)['groups']['members'];

        self::assertSame(27, $first['total']);
        self::assertSame(array_map(static fn (int $i): string => sprintf('Many %02d', $i), range(1, 27)),
            array_merge(array_column($first['items'], 'listing'), array_column($second['items'], 'listing')));
    }

    public function testAHugeMemberTableReadsOnlyOnePage(): void
    {
        $search = $this->owned();
        $this->pdo->quiet("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
            INSERT INTO fl_sun (email, name, pending) SELECT 'm' || i || '@x.test', 'Match ' || substr(hex(randomblob(500)), 1, 1000), 0 FROM n");
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, pending) VALUES ('early@x.test', 'Match Early', 0)");
        $this->pdo->statements = [];

        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $before = memory_get_usage();
        $r      = $search->run('match', 'members', 2);
        $used   = memory_get_peak_usage() - $before;

        $members = $r['groups']['members'];
        self::assertSame(20001, $members['total']);
        self::assertCount(25, $members['items']);
        self::assertSame('The Sun', $members['items'][0]['listing'], 'page 2 is all in the second table');
        $reads = array_values(array_filter($this->pdo->statements, static fn (string $s): bool => str_contains($s, 'FROM fl_') && !str_contains($s, 'COUNT(*)') && !str_contains($s, 'LIMIT 0')));
        self::assertCount(1, $reads, 'rows read from the one table the page falls in');
        self::assertStringContainsString('LIMIT', $reads[0]);
        if (function_exists('memory_reset_peak_usage')) {
            self::assertLessThan(4 * 1024 * 1024, $used, 'a page, not 20 MB of names');
        }
    }

    // ------------------------------------------------------------------
    // Affiliates and joined listings
    // ------------------------------------------------------------------

    public function testRejectedAffiliatesNeverShow(): void
    {
        $search = $this->owned();
        $this->pdo->quiet("INSERT INTO lstr_affiliates (name, url, status, active, pending) VALUES
            ('Link Approved', 'https://1.test/', 'approved', 1, 0),
            ('Link Inactive', 'https://2.test/', 'approved', 0, 0),
            ('Link Pending', 'https://3.test/', 'pending', 0, 1),
            ('Link Rejected', 'https://4.test/', 'rejected', 0, 0)");

        $r = $search->run('link');

        self::assertSame(
            [['Link Approved', 'approved'], ['Link Inactive', 'inactive'], ['Link Pending', 'pending']],
            array_map(static fn (array $a): array => [$a['name'], $a['status']], $r['groups']['affiliates']['items']),
        );
        self::assertSame(1, $search->run('3.test')['groups']['affiliates']['total'], 'the URL counts');
        $this->pdo->quiet("UPDATE lstr_affiliates SET email = 'friend@pals.test' WHERE name = 'Link Pending'");
        self::assertSame(['Link Pending'], array_column($search->run('pals.test')['groups']['affiliates']['items'], 'name'), 'and the email');
        self::assertSame(['Moon Joined'], array_column($search->run('joined.test/moon')['groups']['joined']['items'], 'name'), "a joined listing's URL");
    }

    // ------------------------------------------------------------------
    // A table that can't be read
    // ------------------------------------------------------------------

    public function testATableThatCantBeReadIsNamedAndTheOthersAreStillSearched(): void
    {
        $search = $this->owned();
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, pending) VALUES ('m@x.test', 'Ann Moon', 0)");
        $this->pdo->quiet("INSERT INTO fl_sun (email, name, pending) VALUES ('s@x.test', 'Ann Sun', 0)");
        $this->pdo->quiet("INSERT INTO fl_star (email, name, pending) VALUES ('t@x.test', 'Ann Star', 0)");

        $log    = $this->root . '/errors.log';
        $before = ini_set('error_log', $log);

        $this->pdo->failOn = '/FROM fl_sun\s+WHERE/';
        $r = $search->run('ann');
        self::assertSame(["Couldn't search The Sun's members."], $r['groups']['members']['problems']);
        self::assertSame(['Ann Moon', 'Ann Star'], array_column($r['groups']['members']['items'], 'name'));

        // hasTable() itself failing (not "no such table").
        $this->app->getDatabase()->forgetTables();
        $this->pdo->failOn = '/SELECT 1 FROM `fl_star`/';
        $r = $search->run('ann');
        self::assertSame(["Couldn't search The Star's members."], $r['groups']['members']['problems']);
        self::assertSame(['Ann Moon', 'Ann Sun'], array_column($r['groups']['members']['items'], 'name'));

        $this->pdo->failOn = '/FROM lstr_affiliates WHERE/';
        $r = $search->run('ann');
        self::assertSame(["Couldn't search the affiliates."], $r['groups']['affiliates']['problems']);
        self::assertSame(3, $r['groups']['members']['total'], 'the rest still searched');

        ini_set('error_log', (string) $before);
        $logged = (string) file_get_contents($log);
        self::assertStringContainsString("Search: listing 2's members could not be searched", $logged);
        self::assertStringContainsString('Search: affiliates could not be searched', $logged);
    }

    public function testATableThatCountsButCantBeReadTakesNobodysPlace(): void
    {
        $search = $this->owned();
        foreach (range(1, 25) as $i) {
            $this->pdo->quietWith('INSERT INTO fl_moon (email, name, pending) VALUES (?, ?, 0)', [sprintf('m%02d@x.test', $i), sprintf('Ann %02d', $i)]);
        }
        foreach (range(1, 27) as $i) {
            $this->pdo->quietWith('INSERT INTO fl_sun (email, name, pending) VALUES (?, ?, 0)', [sprintf('s%02d@x.test', $i), sprintf('Ann Sun %02d', $i)]);
        }
        ini_set('error_log', $this->root . '/errors.log');

        // The count works, the rows don't: the page is filled again from the listing that works.
        $this->pdo->failOn = '/^SELECT email.*FROM fl_moon\b.*LIMIT/s';
        $members = $search->run('ann', 'members', 1)['groups']['members'];
        self::assertSame(["Couldn't search The Moon's members."], $members['problems']);
        self::assertSame([27, 2, 1], [$members['total'], $members['pages'], $members['page']], 'the totals leave it out too');
        self::assertSame(array_fill(0, 25, 'The Sun'), array_column($members['items'], 'listing'));

        // Every table failing that way still ends.
        $this->pdo->failOn = '/^SELECT email.*LIMIT/s';
        $members = $search->run('ann', 'members', 1)['groups']['members'];
        self::assertSame([0, 1, 1, []], [$members['total'], $members['pages'], $members['page'], $members['items']]);
        self::assertCount(2, $members['problems']);
        $this->pdo->failOn = null;

        // A member table with no status column fails at the count, so every page agrees.
        $this->pdo->quiet('ALTER TABLE fl_moon DROP COLUMN pending');
        foreach ([1 => 25, 2 => 2] as $page => $shown) {
            $members = $search->run('ann', 'members', $page)['groups']['members'];
            self::assertSame(["Couldn't search The Moon's members."], $members['problems'], "page {$page}");
            self::assertSame([27, $page, $shown], [$members['total'], $members['page'], count($members['items'])]);
        }
    }

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    /** @runInSeparateProcess The layout includes by LUSTER_BASE, defined in page(). */
    public function testThePageEscapesEverythingAndLinksToEachRecord(): void
    {
        $this->owned();
        $this->pdo->quiet("INSERT INTO fl_moon (email, name, pending) VALUES ('a+b@x.test', '<b>Ann</b> & co', 1)");
        $this->pdo->quiet("INSERT INTO lstr_affiliates (name, url, status) VALUES ('<i>Ann</i>', 'https://ann.test/?a=1&b=2', 'approved')");
        $this->pdo->quiet("UPDATE owned SET subject = '<s>Ann</s>' WHERE listingid = 2");

        $page = $this->page(['q' => 'ann']);

        self::assertStringNotContainsString('<b>Ann</b>', $page);
        self::assertStringNotContainsString('<i>Ann</i>', $page);
        self::assertStringNotContainsString('<s>Ann</s>', $page);
        self::assertStringContainsString('&lt;b&gt;Ann&lt;/b&gt; &amp; co', $page);
        self::assertStringContainsString('href="https://luster.test/admin/members/1/edit?email=a%2Bb%40x.test"', $page);
        self::assertStringContainsString('href="https://luster.test/admin/listings/2/edit"', $page);
        self::assertStringContainsString('href="https://luster.test/admin/affiliates/1/edit"', $page);
        self::assertStringContainsString('https://ann.test/?a=1&amp;b=2', $page);
        self::assertStringContainsString('value="ann"', $page);
        self::assertStringContainsString('<span class="badge badge-pending">Pending</span>', $page);
    }

    /** @runInSeparateProcess */
    public function testThePageSaysWhenNothingMatchesAndPagesAKind(): void
    {
        $this->owned();
        self::assertStringContainsString('No listings, members, affiliates or joined listings match &ldquo;&lt;zz&gt;&rdquo;.', $this->page(['q' => '<zz>']));
        self::assertStringContainsString('<div class="callout callout-warn">Type at least 2 characters', $this->page(['q' => 'z']), 'admin.js fades an .alert away');
        ini_set('error_log', $this->root . '/errors.log');
        $this->pdo->failOn = '/FROM fl_sun\s+WHERE/';
        $broken = $this->page(['q' => 'zz']);
        self::assertStringContainsString('<div class="callout callout-err">Couldn&#039;t search The Sun&#039;s members.</div>', $broken);
        self::assertStringNotContainsString('id="search-members"', $broken, 'no empty card under it');
        self::assertStringNotContainsString('No listings, members', $broken, 'not "nothing found" when a table could not be read');
        $this->pdo->failOn = null;
        self::assertStringContainsString('value=""', $this->page(['q' => ['array']]), 'a q that is not text is no search');

        foreach (range(1, 30) as $i) {
            $this->pdo->quietWith("INSERT INTO lstr_joined (name, url) VALUES (?, 'https://j.test/')", [sprintf('Pal %02d', $i)]);
        }
        $overview = $this->page(['q' => 'pal 0']);
        self::assertStringContainsString('9 found', $overview);
        $overview = $this->page(['q' => 'pal']);
        self::assertStringContainsString('30 found, showing 1&#8211;25', $overview);
        self::assertStringContainsString('href="https://luster.test/admin/search?q=pal&amp;kind=joined&amp;page=2"', $overview);

        $second = $this->page(['q' => 'pal', 'kind' => 'joined', 'page' => '2']);
        self::assertStringContainsString('30 found, showing 26&#8211;30', $second);
        self::assertStringContainsString('All results for &ldquo;pal&rdquo;', $second);
        self::assertStringContainsString('class="pg"', $second, 'the shared page links');
        self::assertStringContainsString('showing 1&#8211;25', $this->page(['q' => 'pal', 'kind' => 'joined', 'page' => '0']), 'page 0 is page 1');
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $query */
    private function page(array $query): string
    {
        if (!defined('LUSTER_BASE')) {
            define('LUSTER_BASE', dirname(__DIR__, 2));
        }
        $request = new Request($query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test'], [], []);

        return (new SearchController($this->app))->index($request, [])->getBody();
    }

    /** Three listings A to Z by subject (Moon 1, Star 3, Sun 2) and one with no member table. */
    private function owned(): AdminSearch
    {
        $this->boot('');
        foreach ([
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
                imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')",
            "INSERT INTO owned (listingid, subject, title, dbtable) VALUES
                (1, 'The Moon', 'Moon Title', 'fl_moon'), (2, 'The Sun', 'Sun Title', 'fl_sun'),
                (3, 'The Star', 'Star Title', 'fl_star'), (4, 'The Void', 'Void Title', 'fl_gone')",
            "CREATE TABLE fl_moon (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE fl_sun (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE fl_star (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->lusterTables();

        return AdminSearch::for($this->app);
    }

    /** The standard layout: Moon (1) and Sun (2), each with its {dbprefix}members table. */
    private function enth(): AdminSearch
    {
        $this->boot('enth_');
        foreach ([
            "CREATE TABLE enth_fanlistings (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
                additional_info TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, upcoming INTEGER NOT NULL DEFAULT 0,
                trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)",
            "INSERT INTO enth_fanlistings (id, subject, name, dbprefix) VALUES (1, 'The Moon', 'Moon Title', 'enth_moon_'), (2, 'The Sun', 'Sun Title', 'enth_sun_')",
            "CREATE TABLE enth_moon_members (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE enth_sun_members (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 0)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
        $this->lusterTables();

        return AdminSearch::for($this->app);
    }

    private function lusterTables(): void
    {
        foreach ([
            // Shaped like install/index.php's.
            "CREATE TABLE lstr_affiliates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
                name TEXT NOT NULL, url TEXT NOT NULL, email TEXT NULL, image TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', created_at TEXT NULL, updated_at TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                reciprocal_status TEXT NOT NULL DEFAULT 'unchecked', reciprocal_checked_at TEXT NULL,
                pending INTEGER NOT NULL DEFAULT 0, application_message TEXT NULL)",
            "CREATE TABLE lstr_joined (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
                category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
                category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL)",
            "INSERT INTO lstr_joined (name, url) VALUES ('Moon Joined', 'https://joined.test/moon/')",
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
    }

    private function boot(string $prefix): void
    {
        // The repo's own templates; only the config is this test's.
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_admin_search_' . uniqid('', true);
        $configPath = $this->root . '/app.php';
        mkdir($this->root, 0777, true);
        file_put_contents($configPath, '<?php return ' . var_export([
            'enth_table_prefix' => $prefix,
            'app_url'           => self::BASE,
            'site_name'         => 'Test Collective',
        ], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $configPath);

        $this->pdo = TracingPdo::memory();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);
    }

    private static function removeTree(string $path): void
    {
        foreach (glob($path . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $item) {
            is_dir($item) ? self::removeTree($item) : unlink($item);
        }
        rmdir($path);
    }
}
