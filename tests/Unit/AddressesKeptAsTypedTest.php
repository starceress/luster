<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\AffiliateController;
use Luster\Controllers\Admin\JoinedController;
use Luster\Controllers\Admin\LinkCheckerController;
use Luster\Controllers\Admin\SettingsController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real admin saves with an http:// address and checks it's saved as typed.
 * Luster used to turn every http:// into https:// on save, which broke the links to
 * sites that have no SSL certificate. The owned-listing saves need MySQL to finish,
 * so their Previous Owners check is in ListingControllerValidatePreviousOwnerRowsTest.
 */
final class AddressesKeptAsTypedTest extends TestCase
{
    private const BASE = 'https://luster.test';

    private string $root;
    private string $configPath;
    private Application $app;
    private TracingPdo $pdo;

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1, 'lstr_admin_username' => 'admin'];

        // A Luster of its own: the settings saves rewrite config/app.php.
        $this->root       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_kept_as_typed_' . uniqid('', true);
        $this->configPath = $this->root . '/config/app.php';
        mkdir($this->root . '/config', 0777, true);
        file_put_contents($this->configPath, '<?php return ' . var_export([
            'enth_table_prefix' => '',
            'app_url'           => self::BASE,
            'site_url'          => 'https://fans.test',
            'site_name'         => 'Test Collective',
        ], true) . ';');
        $this->app = new Application($this->root, $this->configPath);

        $this->pdo = TracingPdo::memory();
        $this->pdo->upsertKey = 'setting_key';
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($this->app->getDatabase(), $this->pdo);

        foreach ([
            // Shaped like install/index.php's.
            "CREATE TABLE lstr_affiliates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL,
                name TEXT NOT NULL, url TEXT NOT NULL, email TEXT NULL, image TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', created_at TEXT NULL, updated_at TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                reciprocal_status TEXT NOT NULL DEFAULT 'unchecked', reciprocal_checked_at TEXT NULL,
                pending INTEGER NOT NULL DEFAULT 0, application_message TEXT NULL)",
            "INSERT INTO lstr_affiliates (id, fanlisting_id, name, url) VALUES (1, NULL, 'Sun', 'https://sun.test/')",
            "CREATE TABLE lstr_joined (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
                category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
                category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL)",
            "INSERT INTO lstr_joined (id, name, url) VALUES (1, 'Moon FL', 'https://moon.test/fl/')",
            "CREATE TABLE lstr_categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
                parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (source, name), UNIQUE (source, slug))",
            "CREATE TABLE owned (
                listingid INTEGER PRIMARY KEY AUTOINCREMENT, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
                subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, status INTEGER NOT NULL DEFAULT 2,
                imagefile TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')",
            'CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL, updated_at TEXT NULL)',
            "CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
                action TEXT NOT NULL DEFAULT '', description TEXT NULL, ip_address TEXT NULL, created_at TEXT NULL)",
        ] as $sql) {
            $this->pdo->quiet($sql);
        }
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

    /** @param array<string,mixed> $body */
    private function post(array $body): Request
    {
        return new Request([], ['_csrf' => $this->app->getCSRF()->token()] + $body, [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'luster.test',
        ]);
    }

    private function column(string $table, string $column, int $id): string
    {
        return (string) $this->pdo->query("SELECT {$column} FROM {$table} WHERE id = {$id}")->fetchColumn();
    }

    /** @return array<string,mixed> What the save wrote to config/app.php. */
    private function savedConfig(): array
    {
        clearstatcache();

        return require $this->configPath;
    }

    public function testANewAffiliateKeepsItsHttpAddress(): void
    {
        $response = (new AffiliateController($this->app))->add($this->post([
            'fanlisting_id' => '0', 'name' => 'Old Site', 'url' => 'http://oldsite.test/', 'sort_order' => '0',
        ]), []);

        self::assertSame(self::BASE . '/admin/affiliates', $response->getRedirectUrl(), 'saved');
        self::assertSame('http://oldsite.test/', $this->column('lstr_affiliates', 'url', 2));
    }

    public function testAnEditedAffiliateKeepsItsHttpAddress(): void
    {
        $response = (new AffiliateController($this->app))->editAffiliate($this->post([
            'name' => 'Sun', 'url' => 'http://sun.test/', 'sort_order' => '0', 'status' => 'approved', 'active' => '1',
        ]), ['id' => '1']);

        self::assertSame(self::BASE . '/admin/affiliates', $response->getRedirectUrl(), 'saved');
        self::assertSame('http://sun.test/', $this->column('lstr_affiliates', 'url', 1));
    }

    public function testAnHttpsAddressStaysHttpsToo(): void
    {
        (new AffiliateController($this->app))->editAffiliate($this->post([
            'name' => 'Sun', 'url' => 'https://sun.test/new/', 'sort_order' => '0',
        ]), ['id' => '1']);

        self::assertSame('https://sun.test/new/', $this->column('lstr_affiliates', 'url', 1));
    }

    public function testANewJoinedListingKeepsItsHttpAddress(): void
    {
        $response = (new JoinedController($this->app))->add($this->post([
            'name' => 'Star FL', 'url' => 'http://star.test/fl/', 'status' => 'approved', 'active' => '1',
        ]), []);

        self::assertSame(self::BASE . '/admin/joined', $response->getRedirectUrl(), 'saved');
        self::assertSame('http://star.test/fl/', $this->column('lstr_joined', 'url', 2));
    }

    public function testAnEditedJoinedListingKeepsItsHttpAddress(): void
    {
        $response = (new JoinedController($this->app))->edit($this->post([
            'name' => 'Moon FL', 'url' => 'http://moon.test/fl/', 'status' => 'approved', 'active' => '1',
        ]), ['id' => '1']);

        self::assertSame(self::BASE . '/admin/joined', $response->getRedirectUrl(), 'saved');
        self::assertSame('http://moon.test/fl/', $this->column('lstr_joined', 'url', 1));
    }

    /** A site without SSL: General Settings mustn't move its addresses to https://. */
    public function testGeneralSettingsKeepHttpSiteAndFormAddresses(): void
    {
        $response = (new SettingsController($this->app))->updateGeneral($this->post([
            'site_name'      => 'Test Collective',
            'site_url'       => 'http://fans.test/',
            'embed_base_url' => 'http://fans.test/luster/public/',
            'timezone'       => 'UTC',
            'owner_name'     => '',
            'owner_email'    => '',
        ]), []);

        self::assertSame(self::BASE . '/admin/settings#panel-general', $response->getRedirectUrl());
        self::assertSame('', (string) ($_SESSION['lstr_flash_error'] ?? ''), 'saved without an error');
        $saved = $this->savedConfig();
        self::assertSame('http://fans.test', $saved['site_url'], 'kept as typed, less the trailing slash');
        self::assertSame('http://fans.test/luster/public', $saved['embed_base_url']);
    }

    public function testTheReciprocalUrlKeepsItsHttpAddress(): void
    {
        $response = (new LinkCheckerController($this->app))->settings($this->post([
            'lc_default_sort' => 'name', 'lc_per_page' => '10', 'reciprocal_url' => 'http://fans.test/links',
        ]));

        self::assertSame(self::BASE . '/admin/link-checker/settings', $response->getRedirectUrl());
        self::assertSame('http://fans.test/links', $this->savedConfig()['reciprocal_url']);
    }
}
