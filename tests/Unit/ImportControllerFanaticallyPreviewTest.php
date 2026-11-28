<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The Fanatically Preview through the real controller (Fanatically Phase 7, unit
 * 7-4a): the import page hands the importer a way to open a connection of its own
 * (MatchesAddresses), and the page shows the walk's numbers the way the result page
 * shows Run's: "N new, M updated" under Would Import, "N unchanged, M not imported"
 * under Would Skip, with what wouldn't be imported listed under a button.
 */
final class ImportControllerFanaticallyPreviewTest extends TestCase
{
    use FanaticallyImportFixture;

    private const PREFIX = 'lstr_tmp_abc_';

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 7, 'lstr_admin_username' => 'star'];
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

    /**
     * Luster with Moon (its member table holds a@), and an uploaded Fanatically file's
     * tables already loaded next to it: Moon at the same address with a@, b@ and a
     * member with no address.
     *
     * @return array{0: Application, 1: PDO}
     */
    private function app(): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_fnpreview_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = $this->makeOwnedTarget();
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);

        $pdo->exec("INSERT INTO owned (dbtable, title, subject, url) VALUES ('moon_fl', 'Moon', 'Moon', 'https://fans.test/moon')");
        $pdo->exec("CREATE TABLE moon_fl (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL)");
        $pdo->exec("INSERT INTO moon_fl (email) VALUES ('a@fans.test')");

        $p = self::PREFIX;
        $pdo->exec("CREATE TABLE {$p}listings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'current', approved_by TEXT NOT NULL DEFAULT '',
            last_updated TEXT NULL, for_adoption INTEGER NOT NULL DEFAULT 0, opened_date TEXT NULL,
            image_file TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', custom_fields TEXT NULL)");
        $pdo->exec("CREATE TABLE {$p}members (
            id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            password_hash TEXT NOT NULL DEFAULT '', custom_field_values TEXT NULL,
            is_approved INTEGER NOT NULL DEFAULT 1, joined_at TEXT NULL, pending_update TEXT NULL)");
        $pdo->exec("CREATE TABLE {$p}settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO {$p}listings (id, title, subject, url) VALUES (1, 'Moon', 'Moon', 'https://fans.test/moon')");
        $pdo->exec("INSERT INTO {$p}members (listing_id, email) VALUES (1, 'a@fans.test'), (1, 'b@fans.test'), (1, '')");

        $_SESSION['lstr_import_dump_prefix'] = $p;
        $_SESSION['lstr_import_scope']       = [
            'source' => 'fanatically', 'conflict_strategy' => 'skip', 'import_listings' => '1', 'import_members' => '1',
            'fn_table_prefix' => '', 'fn_source_id' => 'test-site', '_dump_table_prefix' => $p,
        ];

        return [$app, $pdo];
    }

    private static function get(): Request
    {
        return new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    public function testThePreviewComparesAddressesOnAConnectionOfItsOwnAndShowsRunsNumbers(): void
    {
        [$app, $pdo] = $this->app();
        $opened      = 0;
        $controller  = new ImportController($app, null, static function () use ($pdo, &$opened): PDO {
            $opened++;
            return $pdo; // an in-memory database can't be opened twice
        });

        $page = $controller->preview(self::get(), ['source' => 'fanatically'])->getBody();

        self::assertSame(1, $opened, 'One connection of its own, for the one Preview');
        self::assertStringContainsString('1 new, 0 updated', $page, 'b@ is new');
        self::assertStringContainsString('1 unchanged, 1 not imported', $page, 'a@ is in Moon already; one has no address');
        self::assertStringContainsString('1 unchanged, 0 not imported', $page, 'Moon itself, under Skip');
        self::assertStringContainsString("View 1 that wouldn't be imported", $page);
        self::assertStringContainsString("Member #3 on &#039;Moon&#039;", $page);
        self::assertStringContainsString('The result can still list problems Luster only finds while saving.', $page);
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table'")->fetchColumn(), 'Nothing left behind');
    }
}
