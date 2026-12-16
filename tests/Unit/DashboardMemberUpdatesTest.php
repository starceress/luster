<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\DashboardController;
use Luster\Controllers\Admin\PendingUpdateController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\View;
use Luster\Repositories\PendingUpdateRepo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Member update requests on the Dashboard and in the sidebar
 * (docs/PLAN_dashboard-pending-updates-2026-12-15.md): the Member Updates section of the To Do
 * List, its count and the oldest request's age; the sidebar's Members badge counting new members
 * and update requests together, as the Members page's Pending tab does (Star, Dec 15). The count is
 * the same rows the Members page's Pending Updates card lists.
 */
final class DashboardMemberUpdatesTest extends TestCase
{
    /** Install's shape. */
    private const QUEUE = "CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
        member_email TEXT NOT NULL, changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        review_state TEXT NULL, import_ref TEXT NULL)";

    /** Migration 21's shape: no review_state, no import_ref. */
    private const OLD_QUEUE = "CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
        member_email TEXT NOT NULL, changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)";

    private string $root;
    private PDO $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_dash_updates_' . uniqid('', true);
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/app.php', '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '',
            category_id INTEGER NULL, opened TEXT NULL)");
        $this->pdo->exec("INSERT INTO owned (listingid, title, subject, dbtable) VALUES (1, 'Moon FL', 'The Moon', 'fl_moon'), (2, 'Sun FL', 'The Sun', 'fl_sun_gone')");
        $this->pdo->exec("CREATE TABLE fl_moon (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL)");
        $this->pdo->exec("INSERT INTO fl_moon (email, name, pending) VALUES ('new@x.test', 'New Fan', 1), ('old@x.test', 'Old Fan', 0)");
        $this->pdo->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL, created_at TEXT NULL)');
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBefore ?? [];
        self::removeTree($this->root);
    }

    private static function removeTree(string $path): void
    {
        foreach (glob($path . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $item) {
            is_dir($item) ? self::removeTree($item) : unlink($item);
        }
        rmdir($path);
    }

    // ------------------------------------------------------------------
    // The count
    // ------------------------------------------------------------------

    public function testAnEmptyQueueIsNothing(): void
    {
        $this->pdo->exec(self::QUEUE);

        $summary = $this->repo()->summary();
        self::assertSame(0, $summary['total']);
        self::assertNull($summary['oldest']);
        self::assertSame(['count' => 0, 'oldest_days' => null], $this->dashboardCount());
    }

    public function testEveryRowCountsTheWayTheMembersCardListsThem(): void
    {
        $this->pdo->exec(self::QUEUE);
        $this->queue(1, 'old@x.test', '-12 days', "review_state = 'address_moved'"); // held
        $this->queue(1, 'new@x.test', '-3 days', "import_ref = 'fn:42'");               // imported
        $this->queue(2, 'sun@x.test', '-1 day');                                          // a listing with no member table
        $this->queue(99, 'gone@x.test', '-5 days');                                       // a listing that's gone

        $summary = $this->repo()->summary();
        self::assertSame(4, $summary['total']);
        self::assertSame($this->repo()->countAll(), $summary['total']);
        self::assertSame($this->repo()->paginateAll(1, 25)['total'], $summary['total'], 'the Members card\'s own total');
        self::assertSame(['count' => 4, 'oldest_days' => 12], $this->dashboardCount());

        // Approved or rejected, a request leaves the queue (both end in delete()), and the count with it.
        $oldestId = (int) $this->pdo->query('SELECT id FROM lstr_pending_updates ORDER BY submitted_at LIMIT 1')->fetchColumn();
        $this->repo()->delete($oldestId);
        self::assertSame(['count' => 3, 'oldest_days' => 5], $this->dashboardCount());
    }

    public function testAnOlderQueueTableWithRowsIsCounted(): void
    {
        $this->pdo->exec(self::OLD_QUEUE);
        $this->queue(1, 'old@x.test', '-2 days');
        $this->queue(1, 'new@x.test', '-1 day');

        self::assertSame(['count' => 2, 'oldest_days' => 2], $this->dashboardCount(), 'not 0: nothing here needs a newer column');
    }

    public function testNoQueueTableIsNothingAndTheDashboardCarriesOn(): void
    {
        self::assertSame(['count' => 0, 'oldest_days' => null], $this->dashboardCount());
    }

    public function testAClockThatsBehindNeverGivesANegativeAge(): void
    {
        $this->pdo->exec(self::QUEUE);
        $this->queue(1, 'old@x.test', '+2 days');

        self::assertSame(['count' => 1, 'oldest_days' => 0], $this->dashboardCount());
    }

    /**
     * The age is worked out on the database's clock: PHP's time zone, whatever it is, never
     * shifts it (a request 23 hours old is "today" in UTC and in Tokyo alike).
     */
    public function testPhpsTimeZoneDoesntChangeTheAge(): void
    {
        $this->pdo->exec(self::QUEUE);
        $this->queue(1, 'old@x.test', '-23 hours');

        $zone = date_default_timezone_get();
        try {
            foreach (['UTC', 'Asia/Tokyo', 'America/New_York', 'Pacific/Kiritimati'] as $tz) {
                date_default_timezone_set($tz);
                self::assertSame(['count' => 1, 'oldest_days' => 0], $this->dashboardCount(), $tz);
            }
            $this->pdo->exec("UPDATE lstr_pending_updates SET submitted_at = datetime('now', '-25 hours')");
            foreach (['UTC', 'Asia/Tokyo', 'America/New_York'] as $tz) {
                date_default_timezone_set($tz);
                self::assertSame(['count' => 1, 'oldest_days' => 1], $this->dashboardCount(), $tz);
            }
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testARequestTheOwnerCantClearYetStaysCounted(): void
    {
        $this->pdo->exec(self::QUEUE);
        $id = $this->queue(2, 'sun@x.test', '-1 day'); // The Sun's member table is missing.

        (new PendingUpdateController($this->app()))->reject(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']), ['id' => (string) $id]);

        self::assertStringContainsString("Nothing was changed, and it's still in the queue.", (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame(['count' => 1, 'oldest_days' => 1], $this->dashboardCount());
    }

    // ------------------------------------------------------------------
    // The Dashboard
    // ------------------------------------------------------------------

    public function testTheSectionShowsOnlyWithRequestsAndCountsInTheTotals(): void
    {
        $none = $this->dashboard(['pending_updates' => 0]);
        self::assertStringNotContainsString('Member Updates', $none);
        self::assertStringNotContainsString('To Do List', $none, 'nothing to do, no card');

        $some = $this->dashboard(['pending_updates' => 3, 'pending_updates_oldest_days' => 12, 'total_pending' => 2]);
        self::assertStringContainsString('Member Updates', $some);
        self::assertStringContainsString('3 update requests are waiting for review. The oldest came in 12 days ago.', $some);
        self::assertStringContainsString('href="https://luster.test/admin/members?status=pending#pending-updates"', $some);
        self::assertStringContainsString('id="todo-total-badge">5<', $some, 'two new members and three update requests');
        self::assertStringContainsString('<strong>2 pending members</strong> and <strong>3 member updates</strong>', $some);
        self::assertStringContainsString('2 members are awaiting approval', $some, 'Pending Members keeps meaning new members');
    }

    public function testTheAgeReadsRight(): void
    {
        self::assertStringContainsString('1 update request is waiting for review. It came in today.',
            $this->dashboard(['pending_updates' => 1, 'pending_updates_oldest_days' => 0]));
        self::assertStringContainsString('2 update requests are waiting for review. The oldest came in 1 day ago.',
            $this->dashboard(['pending_updates' => 2, 'pending_updates_oldest_days' => 1]));
        self::assertStringContainsString('<strong>1 member update</strong>',
            $this->dashboard(['pending_updates' => 1, 'pending_updates_oldest_days' => null]));
    }

    public function testTheMembersPageHasTheCardsTheLinkLandsOn(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/members/index.php');

        // One for all listings and one for a single listing; a page only ever shows one of them.
        self::assertSame(2, substr_count($template, '<div class="card" id="pending-updates">'));
    }

    // ------------------------------------------------------------------
    // The sidebar (each in its own process: the nav counts are kept once per request)
    // ------------------------------------------------------------------

    /** @runInSeparateProcess */
    public function testTheMembersBadgeCountsNewMembersAndUpdateRequests(): void
    {
        $this->pdo->exec(self::QUEUE);
        $this->queue(1, 'old@x.test', '-1 day');
        $this->queue(99, 'gone@x.test', '-1 day');

        $nav = $this->app()->getAdminNavData();
        self::assertSame(1, $nav['nav_pending_members']);
        self::assertSame(2, $nav['nav_pending_updates']);
        self::assertSame('3', $this->membersBadge($nav), 'the Members page\'s Pending tab number with no listing picked');
    }

    /** @runInSeparateProcess */
    public function testTheBadgeShowsForUpdateRequestsAlone(): void
    {
        $this->pdo->exec(self::OLD_QUEUE);
        $this->pdo->exec("UPDATE fl_moon SET pending = 0");
        $this->queue(1, 'old@x.test', '-1 day');

        $nav = $this->app()->getAdminNavData();
        self::assertSame(0, $nav['nav_pending_members']);
        self::assertSame('1', $this->membersBadge($nav));
    }

    /** @runInSeparateProcess */
    public function testWithNoQueueTableTheBadgeIsTheNewMembers(): void
    {
        $nav = $this->app()->getAdminNavData();
        self::assertSame(0, $nav['nav_pending_updates']);
        self::assertSame('1', $this->membersBadge($nav));
    }

    // ------------------------------------------------------------------

    private function app(): Application
    {
        $app = new Application($this->root, $this->root . '/app.php');
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $this->pdo);

        return $app;
    }

    private function repo(): PendingUpdateRepo
    {
        return new PendingUpdateRepo($this->app()->getDatabase());
    }

    /** @return array{count: int, oldest_days: ?int} */
    private function dashboardCount(): array
    {
        $method = new \ReflectionMethod(DashboardController::class, 'pendingUpdates');

        return $method->invoke(new DashboardController($this->app()));
    }

    /** $when is an SQLite modifier ("-12 days"): the time comes from the database's own clock, as on a real install. */
    private function queue(int $listingId, string $email, string $when, string $extra = ''): int
    {
        $this->pdo->prepare("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, submitted_at) VALUES (?, ?, ?, datetime('now', ?))")
            ->execute([$listingId, $email, '{"name":"Changed"}', $when]);
        $id = (int) $this->pdo->lastInsertId();
        if ($extra !== '') {
            $this->pdo->exec("UPDATE lstr_pending_updates SET {$extra} WHERE id = {$id}");
        }

        return $id;
    }

    /** The Dashboard template with everything else empty, so only what's asked shows. */
    private function dashboard(array $vars): string
    {
        $vars += [
            'admin_username' => 'admin', 'welcome_greeting' => 'Hello', 'show_http_warning' => false, 'site_name' => 'Luster',
            'csrf_token' => 't', 'base_url' => 'https://luster.test', 'total_listings' => 0, 'fan_current' => 0, 'fan_pending' => 0,
            'fan_upcoming' => 0, 'total_joined' => 0, 'total_joined_active' => 0, 'total_joined_inactive' => 0,
            'total_joined_categories' => 0, 'total_members' => 0, 'member_countries' => 0, 'total_pending' => 0,
            'total_affiliates' => 0, 'total_affiliates_collective' => 0, 'total_affiliates_per_fl' => 0, 'pending_affiliates' => 0,
            'pending_codes' => 0, 'pending_adoptions' => 0, 'pending_kim' => 0, 'total_categories' => 0,
            'newest_owned_name' => null, 'newest_owned_opened' => null, 'newest_joined_name' => null, 'newest_joined_date' => null,
            'most_active_listing_name' => null, 'most_active_listing_id' => null, 'most_active_listing_count' => 0,
            'top_countries' => [], 'growth_this_month' => 0, 'growth_last_month' => 0, 'opened_this_year' => 0, 'joined_this_year' => 0,
            'listings_up_to_date' => 0, 'recent_members' => [], 'recent_activity' => [], 'stale_listings' => [],
            'stale_threshold_days' => 45, 'overdue_threshold_days' => 55, 'update_status' => null, 'show_update_banner' => false,
            'no_listings' => false, 'no_member_table' => [], 'password_email_count' => 0, 'template_check_problems' => 0,
            'own_listings' => ['warnings' => [], 'note' => false], 'pending_updates' => 0, 'pending_updates_oldest_days' => null,
        ];

        return (new View(dirname(__DIR__, 2) . '/templates'))->render('admin/dashboard.php', $vars);
    }

    /** The Members link's badge from the real layout, or '' when it has none. */
    private function membersBadge(array $nav): string
    {
        // The layout stamps its scripts with filemtime() under LUSTER_BASE.
        mkdir($this->root . '/public/assets/js', 0777, true);
        mkdir($this->root . '/public/assets/css', 0777, true);
        foreach (['theme-init.js', 'filter-panel-init.js', 'admin.js'] as $script) {
            touch($this->root . '/public/assets/js/' . $script);
        }
        define('LUSTER_BASE', $this->root);

        $html = (new View(dirname(__DIR__, 2) . '/templates'))->render('admin/layout.php', $nav + [
            'page_title' => 'Dashboard', 'site_name' => 'Luster', 'admin_username' => 'admin', 'csrf_token' => 't',
            'current_section' => 'dashboard', 'base_url' => 'https://luster.test', 'content' => '',
        ]);
        self::assertSame(1, preg_match('#/admin/members" class="nav-item[^"]*"><span class="nav-icon">.*?</span> Members\s*(?:<span class="badge badge-pending ml-auto">(\d+)</span>)?\s*</a>#s', $html, $m), 'the Members link');

        return $m[1] ?? '';
    }
}
