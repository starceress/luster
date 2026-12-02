<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ListingController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Repositories\ListingRepo;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTableRemoval;
use Luster\Support\MemberTableRemovalRefused;
use Luster\Support\MemberTablesBusy;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Delete Listing under the member-table lock (Change Table Prefix plan, unit P2):
 * ListingRepo::removeListing() reads the listing after taking the lock, decides about
 * its member table, purges and deletes the row before letting go.
 *
 * The controller's purge uses MySQL's DELETE ... JOIN, so these tests hand
 * removeListing() a stand-in purge that only does what matters here, the member
 * table's DROP; the controller is run for the paths that stop before any purge.
 */
final class DeleteListingUnderLockTest extends TestCase
{
    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    /** @var list<array{0: int, 1: string, 2: string, 3: bool}> listing, action, table, lock held */
    private array $purged = [];

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];
    }

    protected function tearDown(): void
    {
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /** @return array{0: Application, 1: TracingPdo} */
    private function fixture(string $enthPrefix = ''): array
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_delete_lock_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => $enthPrefix, 'app_url' => 'https://luster.test', 'db_name' => 'luster_test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $pdo  = TracingPdo::memory();
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $pdo);

        $pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, imagefile TEXT NULL,
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, dbtable TEXT NULL DEFAULT '',
            dbserver TEXT NOT NULL DEFAULT '', dbuser TEXT NOT NULL DEFAULT '', dbpassword TEXT NOT NULL DEFAULT '',
            dbdatabase TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
        $pdo->quiet("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
            additional_info TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, upcoming INTEGER NOT NULL DEFAULT 0,
            trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)");
        $pdo->quiet("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->quiet("CREATE TABLE lstr_fanlisting_settings (
            fanlisting_id INTEGER PRIMARY KEY, listing_type TEXT NULL, description TEXT NULL, image TEXT NULL,
            form_url_join TEXT NOT NULL DEFAULT '', form_url_update TEXT NOT NULL DEFAULT '', form_url_reset TEXT NOT NULL DEFAULT '',
            form_url_codes_submit TEXT NOT NULL DEFAULT '', codes_submit_enabled INTEGER NOT NULL DEFAULT 1,
            db_host TEXT NOT NULL DEFAULT '', db_name TEXT NOT NULL DEFAULT '', db_user TEXT NOT NULL DEFAULT '', db_pass TEXT NOT NULL DEFAULT '')");
        $pdo->quiet("CREATE TABLE lstr_listing_lifecycle (
            fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL, archived_at TEXT NULL,
            legacy_upcoming INTEGER NOT NULL DEFAULT 0, legacy_trouble INTEGER NOT NULL DEFAULT 0,
            adopted_to_name TEXT NULL, adopted_to_url TEXT NULL, archive_note TEXT NULL)");
        $pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
        $pdo->statements = [];

        return [$app, $pdo];
    }

    private function enth(Application $app): bool
    {
        return (string) $app->getConfig()->get('enth_table_prefix', '') !== '';
    }

    private function listing(Application $app, TracingPdo $pdo, string $prefix, string $title = 'Moon'): int
    {
        $sql = $this->enth($app)
            ? 'INSERT INTO enth_fanlistings (name, subject, dbprefix) VALUES (?, ?, ?)'
            : 'INSERT INTO owned (title, subject, dbtable) VALUES (?, ?, ?)';
        $pdo->prepare($sql)->execute([$title, $title, $prefix]);
        $id = (int) $pdo->lastInsertId();
        $pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, description) VALUES ({$id}, 'Kept unless deleted')");
        $pdo->statements = [];

        return $id;
    }

    private static function memberTable(TracingPdo $pdo, string $table): void
    {
        $pdo->quiet("CREATE TABLE `{$table}` (id INTEGER PRIMARY KEY, email TEXT NOT NULL, pending INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 1)");
        $pdo->quiet("INSERT INTO `{$table}` (email) VALUES ('fan@example.test')");
    }

    /** @return list<string> */
    private static function tables(TracingPdo $pdo): array
    {
        return array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function registryRows(Application $app, TracingPdo $pdo): int
    {
        return (int) $pdo->query($this->enth($app) ? 'SELECT COUNT(*) FROM enth_fanlistings' : 'SELECT COUNT(*) FROM owned')->fetchColumn();
    }

    private function repo(Application $app): ListingRepo
    {
        return new ListingRepo($app->getDatabase(), $app->getConfig());
    }

    private function lockName(Application $app): string
    {
        return MemberTableClaims::for($app->getDatabase(), $app->getConfig())->lockName();
    }

    /** The stand-in purge: records what it was asked, and drops the member table when told to. */
    private function purge(Application $app, TracingPdo $pdo): \Closure
    {
        $lock = $this->lockName($app);

        return function (int $id, MemberTableRemoval $removal) use ($app, $pdo, $lock): void {
            $this->purged[] = [$id, $removal->action, $removal->table, in_array($lock, $pdo->locksHeld, true)];
            if ($removal->action === MemberTableRemoval::DROP) {
                $app->getDatabase()->prepare("DROP TABLE IF EXISTS `{$removal->table}`")->execute();
                $app->getDatabase()->forgetTables();
            }
        };
    }

    // -------------------------------------------------------------------------
    // ListingRepo::removeListing()
    // -------------------------------------------------------------------------

    public function testTheWholeRemovalHappensUnderTheLock(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $readWhileHeld = null;
        $lock = $this->lockName($app);
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $lock, &$readWhileHeld): void {
            if ($readWhileHeld === null && str_contains($sql, 'FROM owned') && str_contains($sql, 'listingid')) {
                $readWhileHeld = in_array($lock, $pdo->locksHeld, true);
            }
        };

        $removed = $this->repo($app)->removeListing($id, $this->purge($app, $pdo));

        self::assertTrue($readWhileHeld, 'the listing is read with the lock held');
        self::assertSame('Moon', $removed['listing']->title ?? null);
        self::assertSame([[$id, MemberTableRemoval::DROP, 'moon', true]], $this->purged);
        self::assertNotContains('moon', self::tables($pdo));
        self::assertSame(0, $this->registryRows($app, $pdo));
        self::assertSame([], $pdo->locksHeld, 'and let go after the row is deleted');
        $at = static function (string $pattern) use ($pdo): ?int {
            $found = null;
            foreach ($pdo->statements as $i => $sql) {
                if (preg_match($pattern, $sql) === 1) {
                    $found = $i;
                }
            }
            return $found;
        };
        self::assertNotNull($at('/^DELETE FROM owned/'));
        self::assertLessThan($at('/RELEASE_LOCK/'), $at('/^DELETE FROM owned/'), 'the row goes before the lock is let go');
    }

    /** @return array<string, array{0: int|null}> */
    public static function lockRefusals(): array
    {
        return ['it timed out' => [0], 'it errored' => [null]];
    }

    /** @dataProvider lockRefusals */
    public function testWithTheLockHeldElsewhereNothingIsDeleted(?int $answer): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $pdo->lockAnswers[$this->lockName($app)] = $answer;

        try {
            $this->repo($app)->removeListing($id, $this->purge($app, $pdo));
            self::fail('It should be busy');
        } catch (MemberTablesBusy $e) {
            self::assertSame(MemberTablesBusy::MESSAGE, $e->getMessage());
        }

        self::assertSame([], $this->purged);
        self::assertSame(1, $this->registryRows($app, $pdo));
        self::assertContains('moon', self::tables($pdo));
        self::assertSame([], $pdo->statementsMatching('/^(DELETE|DROP)/'));
    }

    public function testARenameThatLandedBeforeTheLockIsSeenAndNothingIsLeftBehind(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $renamed = false;
        $pdo->beforeGetLock = static function () use ($pdo, $id, &$renamed): void {
            if (!$renamed) {
                $renamed = true;
                $pdo->quiet('ALTER TABLE moon RENAME TO moon2');
                $pdo->quiet("UPDATE owned SET dbtable = 'moon2' WHERE listingid = {$id}");
            }
        };

        $this->repo($app)->removeListing($id, $this->purge($app, $pdo));

        self::assertTrue($renamed);
        self::assertSame([[$id, MemberTableRemoval::DROP, 'moon2', true]], $this->purged);
        self::assertNotContains('moon2', self::tables($pdo), 'the renamed table went with the listing');
        self::assertSame(0, $this->registryRows($app, $pdo));
    }

    public function testAListingDeletedMeanwhileIsLeftAlone(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $pdo->beforeGetLock = static function () use ($pdo, $id): void {
            $pdo->quiet("DELETE FROM owned WHERE listingid = {$id}");
        };

        self::assertNull($this->repo($app)->removeListing($id, $this->purge($app, $pdo)));
        self::assertSame([], $this->purged);
        self::assertContains('moon', self::tables($pdo));
    }

    public function testARefusedRemovalDeletesNothing(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'lstr_activity_log');

        try {
            $this->repo($app)->removeListing($id, $this->purge($app, $pdo));
            self::fail('It should be refused');
        } catch (MemberTableRemovalRefused $e) {
            self::assertStringContainsString('`lstr_activity_log`, which Luster or Enthusiast needs', $e->getMessage());
        }

        self::assertSame([], $this->purged);
        self::assertSame(1, $this->registryRows($app, $pdo));
        self::assertSame([], $pdo->locksHeld);
    }

    public function testOnTheEnthLayoutTheRealTableIsTheOneDecidedAbout(): void
    {
        [$app, $pdo] = $this->fixture('enth_');
        $id = $this->listing($app, $pdo, 'fl_');
        self::memberTable($pdo, 'fl_members');
        self::memberTable($pdo, 'fl_');

        $this->repo($app)->removeListing($id, $this->purge($app, $pdo));

        self::assertSame([[$id, MemberTableRemoval::DROP, 'fl_members', true]], $this->purged);
        self::assertSame(['fl_'], array_values(array_intersect(['fl_', 'fl_members'], self::tables($pdo))));
    }

    // -------------------------------------------------------------------------
    // The controller, where it stops before any purge
    // -------------------------------------------------------------------------

    public function testDeleteWhileTheLockIsHeldSaysToTryAgainAndKeepsEverything(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $pdo->lockAnswers[$this->lockName($app)] = 0;

        $response = (new ListingController($app))->delete(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []), ['id' => (string) $id]);

        self::assertSame('https://luster.test/admin/listings', $response->getRedirectUrl());
        self::assertSame(MemberTablesBusy::MESSAGE, $_SESSION['lstr_flash_error'] ?? null);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame(1, $this->registryRows($app, $pdo));
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM lstr_fanlisting_settings')->fetchColumn());
        self::assertContains('moon', self::tables($pdo));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM lstr_activity_log')->fetchColumn());
    }

    public function testBulkDeleteWhileTheLockIsHeldDeletesNoneOfThem(): void
    {
        [$app, $pdo] = $this->fixture();
        $moon = $this->listing($app, $pdo, 'moon');
        $star = $this->listing($app, $pdo, 'star', 'Star');
        self::memberTable($pdo, 'moon');
        self::memberTable($pdo, 'star');
        $pdo->lockAnswers[$this->lockName($app)] = 0;

        (new ListingController($app))->bulk(new Request([], ['action' => 'delete', 'selected' => [(string) $moon, (string) $star]], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []), []);

        self::assertSame(MemberTablesBusy::MESSAGE, $_SESSION['lstr_flash_error'] ?? null);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame(2, $this->registryRows($app, $pdo));
        self::assertSame(['moon', 'star'], array_values(array_intersect(['moon', 'star'], self::tables($pdo))));
        self::assertCount(1, $pdo->statementsMatching('/GET_LOCK/'), 'it stopped at the first busy one');
    }
}
