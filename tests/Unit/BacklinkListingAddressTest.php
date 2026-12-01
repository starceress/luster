<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\LinkCheckerController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\LinkChecker;
use Luster\Core\NetworkAddressGuard;
use Luster\Core\Request;
use Luster\Repositories\ListingRepo;
use Luster\Support\AutoLinkCheck;
use Luster\Support\ReciprocalUrl;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * An affiliate of one listing often links back to that listing's own page, which can
 * be anywhere, not only under the Reciprocal URL. The backlink check counts a link to
 * the listing's Website URL as well (as Fanatically does), on the Link Checker page and
 * in the automatic run alike. A collective affiliate still needs a link to the
 * Reciprocal URL's site.
 *
 * The network is faked (LinkChecker::useTransferForTests()): fan.test's page links to
 * the Moon listing, which lives at moon.example, while the Reciprocal URL is owner.test.
 */
final class BacklinkListingAddressTest extends TestCase
{
    private const OWNER   = 'https://owner.test';
    private const MOON    = 'https://moon.example/fl/';
    private const LISTING = 5;

    private Application $app;
    private TracingPdo $pdo;
    private float $clock = 0.0;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_backlink_listing_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export([
            'enth_table_prefix' => '',
            'app_url'           => 'https://luster.test',
            'site_url'          => self::OWNER,
        ], true) . ';');
        $this->app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            "CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, dbtable TEXT NOT NULL DEFAULT '',
                additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL)",
            "INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (5, 'Moon FL', '" . self::MOON . "', 'The Moon', 'fl_moon')",
            "INSERT INTO owned (listingid, title, url, subject, dbtable) VALUES (6, 'No Address FL', '', 'Nowhere', 'fl_nowhere')",
            "CREATE TABLE lstr_affiliates (
                id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
                name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', email TEXT NULL, image TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 1, active INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT 'approved',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                reciprocal_status TEXT NOT NULL DEFAULT 'unchecked', reciprocal_checked_at TEXT NULL,
                pending INTEGER NOT NULL DEFAULT 0, application_message TEXT NULL)",
            "CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                pending INTEGER NOT NULL DEFAULT 0, link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL)",
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)',
            "INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('auto_link_check_enabled', '1')",
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL,
                description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
            "CREATE TABLE lstr_error_log (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '',
                context TEXT NULL, created_at TEXT NULL)",
            'CREATE TABLE lstr_admin_users (id INTEGER PRIMARY KEY)',
            'INSERT INTO lstr_admin_users (id) VALUES (1)',
        ] as $sql) {
            $this->pdo->quiet($sql);
        }

        // The pages that exist. Every link back goes to the Moon listing and nowhere else:
        // on the homepage for most sites, on /links/ (one of the deep search's sub-paths)
        // for sub.test, and on a page only the crawl finds (by its "affiliate" link) for
        // crawl.test. Anything else is a 404.
        $moonLink = '<p>My affiliates: <a href="' . self::MOON . '">The Moon</a></p>';
        $pages    = [
            'https://fan.test/'              => $moonLink,
            'https://other.test/'            => $moonLink,
            'https://nowhere-fan.test/'      => $moonLink,
            'https://sub.test/'              => '<p>Hello</p>',
            'https://sub.test/links/'        => $moonLink,
            'https://crawl.test/'            => '<p><a href="https://crawl.test/friends.php">My affiliate sites</a></p>',
            'https://crawl.test/friends.php' => $moonLink,
            // Indented, with no link at all: what an address of only spaces would match.
            'https://indented.test/'         => "<html>\n  <p>No links here.</p>\n\t\t<p>None.</p>\n</html>",
        ];
        NetworkAddressGuard::useResolverForTests(static fn (string $host): array => ['93.184.215.14']);
        LinkChecker::useTransferForTests(
            function (string $url, array $ips, int $timeoutMs) use ($pages): array {
                $this->clock += 0.01;
                return isset($pages[$url]) ? [200, $pages[$url], null, false] : [404, '', null, false];
            },
            fn (): float => $this->clock,
        );
    }

    protected function tearDown(): void
    {
        LinkChecker::useTransferForTests(null, null);
        NetworkAddressGuard::useResolverForTests(null);
        $_SESSION = $this->sessionBefore ?? [];
    }

    private function addAffiliate(string $url, ?int $listingId): int
    {
        $this->pdo->prepare('INSERT INTO lstr_affiliates (name, url, fanlisting_id) VALUES (?, ?, ?)')->execute([$url, $url, $listingId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function reciprocal(int $affiliateId): string
    {
        return (string) $this->pdo->query('SELECT reciprocal_status FROM lstr_affiliates WHERE id = ' . $affiliateId)->fetchColumn();
    }

    // -----------------------------------------------------------------------
    // The search itself
    // -----------------------------------------------------------------------

    public function testAnotherAddressCountsAsABacklinkWhenItIsGiven(): void
    {
        self::assertSame('missing', LinkChecker::checkReciprocalDeep('https://fan.test/', self::OWNER), 'Only the Reciprocal URL: not found');
        self::assertSame('found', LinkChecker::checkReciprocalDeep('https://fan.test/', self::OWNER, null, ['https://moon.example/fl']), 'With the listing\'s address');
        self::assertSame('found', LinkChecker::checkReciprocal('https://fan.test/', self::OWNER, null, ['https://www.moon.example/fl/']), 'Matched as loosely as the Reciprocal URL (scheme, www., trailing slash)');
        self::assertSame('missing', LinkChecker::checkReciprocalDeep('https://fan.test/', self::OWNER, null, ['', '  ']), 'Blank extra addresses change nothing');
    }

    /** An address of only spaces or tabs is blank: it can't match a page's indentation. */
    public function testAnAddressOfOnlySpacesFindsNothing(): void
    {
        $blanks = ['', '  ', "\t\t", " \n "];
        self::assertSame('missing', LinkChecker::checkReciprocal('https://indented.test/', self::OWNER, null, $blanks));
        self::assertSame('missing', LinkChecker::checkReciprocalDeep('https://indented.test/', self::OWNER, null, $blanks));
        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep('https://indented.test/', '  ', null, $blanks), 'Nothing to look for at all');
    }

    /** The deep search counts the listing's address on every page it reaches, not only the first. */
    public function testTheDeepSearchLooksForItOnEveryPage(): void
    {
        foreach (['https://sub.test/' => 'on a /links/ page', 'https://crawl.test/' => 'on a page the crawl finds'] as $site => $where) {
            self::assertSame('missing', LinkChecker::checkReciprocalDeep($site, self::OWNER), "{$where}: not without the listing's address");
            self::assertSame('found', LinkChecker::checkReciprocalDeep($site, self::OWNER, null, [self::MOON]), "{$where}: found with it");
        }
    }

    public function testWithNoAddressAtAllNothingCanBeSaid(): void
    {
        self::assertSame('unchecked', LinkChecker::checkReciprocalDeep('https://fan.test/', ''));
        self::assertSame('found', LinkChecker::checkReciprocalDeep('https://fan.test/', '', null, [self::MOON]), 'A listing address alone is enough to look for');
    }

    // -----------------------------------------------------------------------
    // Which addresses: ReciprocalUrl::listingAddresses()
    // -----------------------------------------------------------------------

    public function testAListingsAffiliateAlsoLooksForThatListingsAddress(): void
    {
        $listings = new ListingRepo($this->app->getDatabase(), $this->app->getConfig());

        self::assertSame(['https://moon.example/fl'], ReciprocalUrl::listingAddresses(self::LISTING, $listings));
        self::assertSame([], ReciprocalUrl::listingAddresses(null, $listings), 'A collective affiliate: none');
        self::assertSame([], ReciprocalUrl::listingAddresses(0, $listings));
        self::assertSame([], ReciprocalUrl::listingAddresses(6, $listings), 'A listing with no Website URL: none');
        self::assertSame([], ReciprocalUrl::listingAddresses(404, $listings), 'A listing that isn\'t there: none');
    }

    // -----------------------------------------------------------------------
    // The Link Checker page and the automatic run
    // -----------------------------------------------------------------------

    public function testTheLinkCheckerPageCountsTheListingsAddress(): void
    {
        $listingAffiliate    = $this->addAffiliate('https://fan.test/', self::LISTING);
        $collectiveAffiliate = $this->addAffiliate('https://other.test/', null);

        $controller = new LinkCheckerController($this->app);
        $token      = $this->app->getCSRF()->token();
        foreach ([$listingAffiliate, $collectiveAffiliate] as $id) {
            $controller->checkAffiliate(new Request([], ['_csrf' => $token, 'id' => (string) $id], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']));
        }

        self::assertSame('found', $this->reciprocal($listingAffiliate), 'The Moon\'s affiliate links to the Moon');
        self::assertSame('missing', $this->reciprocal($collectiveAffiliate), 'A collective affiliate linking to the Moon still needs the Reciprocal URL');
    }

    /** The real wiring the Cron URL uses: AutoLinkCheck::for(). */
    public function testTheAutomaticRunCountsTheListingsAddress(): void
    {
        $listingAffiliate    = $this->addAffiliate('https://fan.test/', self::LISTING);
        $collectiveAffiliate = $this->addAffiliate('https://other.test/', null);
        $noAddressAffiliate  = $this->addAffiliate('https://nowhere-fan.test/', 6);

        $reply = AutoLinkCheck::for($this->app)->run(true);

        self::assertTrue($reply['finished'] ?? false, json_encode($reply));
        self::assertSame('found', $this->reciprocal($listingAffiliate));
        self::assertSame('missing', $this->reciprocal($collectiveAffiliate));
        self::assertSame('missing', $this->reciprocal($noAddressAffiliate), 'Its listing has no address to count');
    }
}
