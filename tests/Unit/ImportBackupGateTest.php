<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\BackupService;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The backup step before Run, through the real controller (Fanatically Phase 7, unit
 * 7-5b; the plan's design D and Star's S3 = A): Run needs a backup of the kind this
 * import needs that Luster made and checked in the last 24 hours, or the owner's tick
 * "I have my own backup from before this import", every time. Without either, nothing
 * starts (no run row) and the wizard goes back to the Preview with why. The Preview's
 * card offers the right kind and says what Luster last made; its download is noted,
 * and then Run starts.
 *
 * An Enthusiast SQL upload's tables in Luster's own database, as in ImportRunHistoryTest.
 */
final class ImportBackupGateTest extends TestCase
{
    use EnthusiastImportFixture;
    use ImportRunsFixture;

    private const PREFIX = 'lstr_tmp_abc_';
    private const PARAMS = ['source' => 'enthusiast'];

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private ?TracingPdo $pdo = null;

    private string $base = '';

    /** PHP's error log before the test: a refused or failed import writes to it. */
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_gate_log_' . bin2hex(random_bytes(6)));
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 7, 'lstr_admin_username' => 'star'];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_gate_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/storage/cache', 0777, true);
    }

    private function restoreErrorLog(): void
    {
        $log = (string) ini_get('error_log');
        ini_set('error_log', (string) $this->errorLog);
        if (is_file($log)) {
            unlink($log);
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo = null;
        $this->removeRunsFixture();
        foreach (glob($this->base . '/storage/cache/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->base . '/storage/cache');
        rmdir($this->base . '/storage');
        rmdir($this->base);
        $this->restoreErrorLog();
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /**
     * Luster with an uploaded Enthusiast file's tables (one listing, one member) and its
     * site settings table.
     *
     * @param array<string,string> $scope the Options step's choices
     * @return array{0: Application, 1: TracingPdo}
     */
    private function app(array $scope = []): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_gate_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = $this->targetDb($this->runsDatabase());
        $pdo->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL)');
        $pdo->exec('CREATE TABLE lstr_error_log (id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL, message TEXT NOT NULL, source TEXT NULL)');
        $pdo->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
        $this->pdo = $pdo;
        $this->upload($pdo, $scope);

        return [$app, $pdo];
    }

    /**
     * An uploaded file's tables, already loaded (a run drops them and forgets them).
     *
     * @param array<string,string> $scope
     */
    private function upload(TracingPdo $pdo, array $scope = []): void
    {
        $pdo->exec(str_replace('CREATE TABLE owned', 'CREATE TABLE ' . self::PREFIX . 'owned', self::ownedSourceDdl()));
        $pdo->exec('CREATE TABLE ' . self::PREFIX . 'category (catid INTEGER PRIMARY KEY, catname TEXT, parent INTEGER DEFAULT 0)');
        $pdo->exec('INSERT INTO ' . self::PREFIX . "owned (listingid, dbserver, dbdatabase, dbtable, url, title) VALUES (1, '', '', 'moon', 'http://a.test/moon', 'Moon')");
        $this->createSourceMemberTable($pdo, self::PREFIX . 'moon');
        $this->addFan($pdo, self::PREFIX . 'moon', ['email' => 'one@example.test']);

        $_SESSION['lstr_import_dump_prefix'] = self::PREFIX;
        $_SESSION['lstr_import_dump_tables'] = ['owned', 'category', 'moon', '_schema' => 'enthusiast_unprefixed'];
        $_SESSION['lstr_import_scope']       = $scope + [
            'source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1',
            '_dump_table_prefix' => self::PREFIX, '_dump_schema_variant' => 'enthusiast_unprefixed',
        ];
    }

    /** The import controller, with its backups made in this test's own folder, read on Luster's connection. */
    private function controller(Application $app, TracingPdo $pdo): ImportController
    {
        $base = $this->base;
        return new ImportController(
            $app,
            $this->runsOn($app->getDatabase()),
            null,
            static fn(): BackupService => new BackupService($app->getDatabase(), $base, '', static fn(): PDO => $pdo),
        );
    }

    /** A backup Luster noted, $ago seconds ago. */
    private static function noted(TracingPdo $pdo, string $kind, int $ago): void
    {
        $stmt = $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (?, ?)');
        $stmt->execute(['backup_checked_' . $kind, json_encode(['at' => time() - $ago, 'bytes' => 2048])]);
    }

    /** @param array<string,string> $post */
    private static function post(array $post = []): Request
    {
        return new Request([], $post, ['REQUEST_METHOD' => 'POST'], [], []);
    }

    private static function get(): Request
    {
        return new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    private static function runs(TracingPdo $pdo): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM lstr_import_runs')->fetchColumn();
    }

    private static function members(TracingPdo $pdo): int
    {
        $table = (string) $pdo->query("SELECT dbtable FROM owned WHERE title = 'Moon'")->fetchColumn();
        return $table === '' ? 0 : (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }

    /** Asserts Run was sent back to the Preview with $why, and nothing started. */
    private function assertSentBack(ImportController $controller, Response $response, TracingPdo $pdo, string $why): void
    {
        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertStringContainsString($why, (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame(0, self::runs($pdo), 'Nothing started: no run row');
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM owned WHERE title = 'Moon'")->fetchColumn(), 'Nothing imported');
        // The wizard's script always loads /result next: it goes back to the Preview too.
        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $controller->result(self::get(), self::PARAMS)->getRedirectUrl());
    }

    // -----------------------------------------------------------------------
    // The gate
    // -----------------------------------------------------------------------

    public function testRunWithoutABackupOrTheTickDoesNothingAndSaysWhy(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app, $pdo);

        $response = $controller->run(self::post(), self::PARAMS);

        $this->assertSentBack($controller, $response, $pdo, 'Back up Luster first');
    }

    public function testTheTickLetsRunStartEveryTimeItsTicked(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app, $pdo);

        $response = $controller->run(self::post(['own_backup' => '1']), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertSame(1, self::runs($pdo));
        self::assertSame(1, self::members($pdo), 'The import ran');

        // The tick is for one run: the next one asks again.
        unset($_SESSION['lstr_flash_error']);
        $this->upload($pdo);
        $again = $controller->run(self::post(), self::PARAMS);
        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $again->getRedirectUrl());
        self::assertSame(1, self::runs($pdo), 'No second run');
    }

    public function testABackupFromTheLast24HoursLetsRunStartAndAnOlderOneDoesnt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app, $pdo);
        self::noted($pdo, 'database', 24 * 3600 + 60);

        $this->assertSentBack($controller, $controller->run(self::post(), self::PARAMS), $pdo, 'Back up Luster first');

        $pdo->exec("DELETE FROM lstr_site_settings");
        self::noted($pdo, 'rollback', 3600); // the updater's backup covers a database-only import
        $response = $controller->run(self::post(), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertSame(1, self::runs($pdo));
    }

    public function testAListingAdminOverwriteWithCodesNeedsTheCompleteBackup(): void
    {
        [$app, $pdo] = $this->app(['source' => 'listing-admin', 'conflict_strategy' => 'overwrite', 'import_codes' => '1']);
        $controller  = $this->controller($app, $pdo);
        self::noted($pdo, 'database', 60);
        self::noted($pdo, 'rollback', 60);

        $response = $controller->run(self::post(), ['source' => 'listing-admin']);

        self::assertStringEndsWith('/admin/import/listing-admin/preview', (string) $response->getRedirectUrl());
        self::assertStringContainsString('needs a complete backup (with your uploads)', (string) $_SESSION['lstr_flash_error']);
        self::assertSame(0, self::runs($pdo), 'Neither a database-only nor a rollback backup counts');

        self::noted($pdo, 'complete', 60);
        unset($_SESSION['lstr_flash_error']);
        $controller->run(self::post(), ['source' => 'listing-admin']);

        self::assertSame(1, self::runs($pdo), 'The complete one counts: Run started');
        self::assertStringNotContainsString('Back up Luster first', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    public function testARecordThatCantBeReadStopsRunUnlessTicked(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app, $pdo);
        $pdo->exec('DROP TABLE lstr_site_settings');

        $this->assertSentBack($controller, $controller->run(self::post(), self::PARAMS), $pdo, "Luster couldn't read when it last made a backup");

        $controller->run(self::post(['own_backup' => '1']), self::PARAMS);
        self::assertSame(1, self::runs($pdo), 'The tick still works');
    }

    // -----------------------------------------------------------------------
    // The Preview's card and its backup
    // -----------------------------------------------------------------------

    public function testThePreviewOffersTheBackupThisImportNeedsAndTheTick(): void
    {
        [$app, $pdo] = $this->app();
        $page = $this->controller($app, $pdo)->preview(self::get(), self::PARAMS)->getBody();

        self::assertStringContainsString('Back Up Luster First', $page);
        self::assertStringContainsString('Database Backup', $page);
        self::assertMatchesRegularExpression('#<form method="POST" action="[^"]*/admin/import/enthusiast/backup" class="surface update-action-card">\s*<input type="hidden" name="_csrf"#', $page);
        self::assertStringContainsString("Luster hasn't made a backup yet.", $page);
        self::assertStringContainsString('name="own_backup"', $page);
        self::assertStringContainsString('https://luster.nu/backups#recover', $page);
    }

    public function testThePreviewSaysWhichBackupCountsAndDropsTheTick(): void
    {
        [$app, $pdo] = $this->app();
        self::noted($pdo, 'complete', 26 * 3600); // too old to count, but listed
        self::noted($pdo, 'database', 120);

        $page = $this->controller($app, $pdo)->preview(self::get(), self::PARAMS)->getBody();

        self::assertStringContainsString('Complete (with uploads): ', $page, 'What Luster made is listed');
        self::assertStringContainsString('Database only: ', $page);
        self::assertStringContainsString('<strong>Ready:</strong> Database only backup made', $page);
        self::assertStringNotContainsString('name="own_backup"', $page, 'No tick needed');
    }

    public function testTheCardForAListingAdminOverwriteWithCodesAsksForTheCompleteBackup(): void
    {
        // Its Preview needs Listing Admin's tables; the card's data is what matters here.
        [$app, $pdo] = $this->app();
        self::noted($pdo, 'database', 60);
        self::noted($pdo, 'rollback', 60);
        $card = new \ReflectionMethod(ImportController::class, 'backupCard');
        $card->setAccessible(true);
        $options    = \Luster\Import\ImportOptions::fromPost(['source' => 'listing-admin', 'conflict_strategy' => 'overwrite', 'import_codes' => '1']);
        $controller = $this->controller($app, $pdo);

        $data = $card->invoke($controller, 'listing-admin', $options);
        self::assertSame('complete', $data['needed']);
        self::assertStringContainsString('deletes the old ones', $data['why']);
        self::assertSame(['rollback', 'database'], array_keys((array) $data['made']));
        self::assertNull($data['counting'], 'Neither covers it');
        self::assertSame([], $data['outside']);

        self::noted($pdo, 'complete', 30);
        self::assertSame('complete', $card->invoke($controller, 'listing-admin', $options)['counting']['profile'] ?? null);
    }

    public function testThePreviewsBackupIsTheKindItNeedsAndIsNotedSoRunStarts(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app, $pdo);

        $pdo->upsertKey = 'setting_key'; // the note is an upsert
        $response       = $controller->backup(self::post(), self::PARAMS);
        $pdo->upsertKey = null;

        $headers = (array) (new \ReflectionProperty(Response::class, 'headers'))->getValue($response);
        self::assertSame('application/zip', $headers['Content-Type'] ?? '');
        $file = (string) (new \ReflectionProperty(Response::class, 'streamPath'))->getValue($response);
        self::assertFileExists($file);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file) === true);
        self::assertStringContainsString('Profile: database', (string) $zip->getFromName('BACKUP-NOTES.txt'));
        self::assertFalse($zip->locateName('files/src/App.php'), 'No files: a database backup');
        $zip->close();
        $noted = json_decode((string) $pdo->query("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'backup_checked_database'")->fetchColumn(), true);
        self::assertSame(filesize($file), $noted['bytes'] ?? null);

        $run = $controller->run(self::post(), self::PARAMS);
        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $run->getRedirectUrl());
        self::assertSame(1, self::runs($pdo));
    }

    public function testABackupThatCantBeMadeGoesBackToThePreviewWithWhy(): void
    {
        [$app, $pdo] = $this->app();
        $pdo->failOn = '/^SELECT `dbtable` FROM `owned`$/';

        $response = $this->controller($app, $pdo)->backup(self::post(), self::PARAMS);
        $pdo->failOn = null;

        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertStringContainsString("Backup failed: Luster couldn't list your member tables", (string) $_SESSION['lstr_flash_error']);
        self::assertSame([], glob($this->base . '/storage/cache/*') ?: [], 'Nothing left behind');
        self::assertFalse($pdo->query("SELECT 1 FROM lstr_site_settings WHERE setting_key LIKE 'backup_checked_%'")->fetchColumn(), 'Not noted');
    }
}
