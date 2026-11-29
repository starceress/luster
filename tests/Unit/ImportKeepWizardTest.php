<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\ImportKeep;
use Luster\Import\ImportKeeps;
use Luster\Import\ImportOptions;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The old database stays connected for 2 hours after every import (plan E, S5 = A),
 * through the real controller: an Enthusiast SQL upload's tables in Luster's own
 * database (a SQLite file) and a picture ZIP in the test's folder, kept by the
 * wizard's keep, with a clock the test moves. What stays after a run, what Run again
 * does with it, and everything that removes it: expiry, Forget, a new import and the
 * sweeps.
 */
final class ImportKeepWizardTest extends TestCase
{
    use EnthusiastImportFixture;
    use ImportRunsFixture;

    /** Made the way the wizard makes one: lstr_tmp_, 16 hex characters, _. */
    private const PREFIX = 'lstr_tmp_0123456789abcdef_';
    private const ZIP    = 'import_zip_0011223344556677.zip';
    private const PARAMS = ['source' => 'enthusiast'];

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private ?TracingPdo $pdo = null;
    private int $now = 0;

    /** PHP's error log before the test: a refused or failed import writes to it. */
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog      = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_keepwiz_log_' . bin2hex(random_bytes(6)));
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 7, 'lstr_admin_username' => 'star'];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
        $this->now = time();
    }

    protected function tearDown(): void
    {
        $log = (string) ini_get('error_log');
        ini_set('error_log', (string) $this->errorLog);
        if (is_file($log)) {
            unlink($log);
        }
        $this->pdo = null;
        $this->removeRunsFixture();
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /** @return array{0: Application, 1: TracingPdo} */
    private function app(bool $history = true, bool $debug = false): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_keepwiz_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test', 'app_debug' => $debug], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = $this->targetDb($this->runsDatabase($history));
        $pdo->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL)');
        $pdo->exec('CREATE TABLE lstr_error_log (id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT NOT NULL, message TEXT NOT NULL, source TEXT NULL)');
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
        $this->pdo = $pdo;

        $this->upload($pdo);

        return [$app, $pdo];
    }

    /** An uploaded SQL file's tables, already loaded (one listing, one member), and a picture ZIP. */
    private function upload(TracingPdo $pdo): void
    {
        $pdo->exec(str_replace('CREATE TABLE owned', 'CREATE TABLE ' . self::PREFIX . 'owned', self::ownedSourceDdl()));
        $pdo->exec('CREATE TABLE ' . self::PREFIX . 'category (catid INTEGER PRIMARY KEY, catname TEXT, parent INTEGER DEFAULT 0)');
        $pdo->exec('INSERT INTO ' . self::PREFIX . "owned (listingid, dbserver, dbdatabase, dbtable, url, title) VALUES (1, 'localhost', 'old_name', 'moon', 'http://a.test/moon', 'Moon')");
        $this->createSourceMemberTable($pdo, self::PREFIX . 'moon');
        $this->addFan($pdo, self::PREFIX . 'moon', ['email' => 'one@example.test']);

        $zip = new \ZipArchive();
        $zip->open($this->zipPath(), \ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'no pictures in this one');
        $zip->close();

        $_SESSION['lstr_import_dump_prefix'] = self::PREFIX;
        $_SESSION['lstr_import_dump_tables'] = ['owned', 'category', 'moon', '_schema' => 'enthusiast_unprefixed'];
        $_SESSION['lstr_import_zip_path']    = $this->zipPath();
        $_SESSION['lstr_import_scope']       = $this->scope();
    }

    private function zipPath(): string
    {
        return $this->runsLockDir() . DIRECTORY_SEPARATOR . self::ZIP;
    }

    /** @return array<string, string> */
    private function scope(): array
    {
        return [
            'source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1',
            '_dump_table_prefix' => self::PREFIX, '_dump_schema_variant' => 'enthusiast_unprefixed', '_zip_path' => $this->zipPath(),
        ];
    }

    private function keeps(): ImportKeeps
    {
        return $this->keepsHere(fn(): int => $this->now);
    }

    private function controller(Application $app): ImportController
    {
        return new ImportController($app, $this->runsOn($app->getDatabase()), keeps: $this->keeps());
    }

    /** The Run form's post, with the member-location tick for this upload and the backup tick. */
    private function confirmed(TracingPdo $pdo): Request
    {
        $preview = (new EnthusiastImportSource())->preview($pdo, $pdo, ImportOptions::fromPost($this->scope()));
        return self::post(['confirm_member_location' => '1', 'member_location_fingerprint' => (string) $preview->memberConfirmation['fingerprint'], 'own_backup' => '1']);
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

    private function handle(): string
    {
        self::assertIsArray($_SESSION['lstr_import_keep'] ?? null, 'the session names its keep');
        self::assertSame('enthusiast', $_SESSION['lstr_import_keep']['source']);
        return (string) $_SESSION['lstr_import_keep']['handle'];
    }

    /** @return list<int> */
    private function runIds(TracingPdo $pdo): array
    {
        return array_map('intval', $pdo->query('SELECT id FROM lstr_import_runs ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return list<string> the handles of the keep records in the folder */
    private function keepHandles(): array
    {
        $handles = [];
        foreach (glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_*.json') ?: [] as $path) {
            $handles[] = substr(basename($path), strlen('import_keep_'), 32);
        }
        return $handles;
    }

    private function assertKept(TracingPdo $pdo, string $why): void
    {
        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertTrue($this->tableExists($pdo, self::PREFIX . $table), "{$why}: {$table}");
        }
        self::assertFileExists($this->zipPath(), "{$why}: the picture ZIP");
        self::assertSame(self::PREFIX, $_SESSION['lstr_import_dump_prefix'] ?? null, "{$why}: the session still names the tables");
        self::assertArrayHasKey('lstr_import_scope', $_SESSION, "{$why}: and the Options");
    }

    /** Every other key the wizard keeps for a source, as a session can have them after a run. */
    private function seedWizardKeys(): void
    {
        $_SESSION['lstr_import_credentials'] = ['host' => 'db.example.test', 'port' => 3306, 'name' => 'n', 'user' => 'u', 'pass' => 'p'];
        $_SESSION['lstr_import_fn_prefix']   = 'fanatic_';
        $_SESSION['lstr_import_la_installs'] = [];
        $_SESSION['lstr_import_bb_approved'] = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_bb_approved_3333333333333333.txt';
        $_SESSION['lstr_import_bb_pending']  = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_bb_pending_4444444444444444.txt';
    }

    private function assertGone(TracingPdo $pdo, string $why): void
    {
        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertFalse($this->tableExists($pdo, self::PREFIX . $table), "{$why}: {$table}");
        }
        self::assertFileDoesNotExist($this->zipPath(), "{$why}: the picture ZIP");
        self::assertSame([], glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_*') ?: [], "{$why}: the keep's record and lock");
        foreach (['lstr_import_dump_prefix', 'lstr_import_dump_tables', 'lstr_import_scope', 'lstr_import_zip_path', 'lstr_import_keep',
                  'lstr_import_credentials', 'lstr_import_fn_prefix', 'lstr_import_la_installs', 'lstr_import_bb_approved', 'lstr_import_bb_pending'] as $key) {
            self::assertArrayNotHasKey($key, $_SESSION, "{$why}: {$key}");
        }
    }

    // ---- What stays ----------------------------------------------------------

    public function testACleanRunKeepsWhatItReadForTwoHours(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);

        $response = $controller->run($this->confirmed($pdo), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertSame('finished', $pdo->query('SELECT outcome FROM lstr_import_runs')->fetchColumn());
        $this->assertKept($pdo, 'after a clean run');

        $record = $this->keeps()->read($this->handle());
        self::assertNotNull($record);
        self::assertSame($this->runIds($pdo), [$record['run']], 'it belongs to the run');
        self::assertSame($this->now + ImportKeeps::KEEP_SECONDS, $record['expires']);
        self::assertSame([self::ZIP], $record['files']);
        self::assertSame([self::PREFIX, ['owned', 'category', 'moon']], [$record['prefix'], $record['tables']]);
        self::assertSame('sql_file', $record['connection']);

        $page = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('The old database stays connected until ' . date('j M Y H:i', $record['expires']), $page);
        self::assertStringContainsString('href="https://luster.test/admin/import/enthusiast/preview" class="btn btn-secondary btn-sm">Run Again With the Same Settings', $page);
        self::assertMatchesRegularExpression('#<form method="POST" action="https://luster.test/admin/import/enthusiast/forget"[^>]*>\s*<input type="hidden" name="_csrf" value="[^"]+">#', $page);
    }

    public function testTheSessionsKeepRemembersItsRunAndTheOptionsItReadWith(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);

        $controller->run($this->confirmed($pdo), self::PARAMS);

        $kept = $_SESSION['lstr_import_keep'];
        self::assertSame($this->runIds($pdo), [$kept['run']]);
        self::assertSame('enthusiast', $kept['options']['source']);
        self::assertSame(self::PREFIX, $kept['options']['_dump_table_prefix'], 'what the run read');
        self::assertArrayNotHasKey('_member_consent', $kept['options']);

        // Run again: the new run's, with the Options it read with then.
        $_SESSION['lstr_import_scope']['conflict_strategy'] = 'overwrite';
        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertSame(max($this->runIds($pdo)), $_SESSION['lstr_import_keep']['run']);
        self::assertSame('overwrite', $_SESSION['lstr_import_keep']['options']['conflict_strategy']);
    }

    public function testARunWithErrorsKeepsItToo(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        $pdo->failOn = '/^INSERT INTO `moon`/';

        $this->controller($app)->run($form, self::PARAMS);
        $pdo->failOn = null;

        self::assertSame('errors', $pdo->query('SELECT outcome FROM lstr_import_runs')->fetchColumn());
        $this->assertKept($pdo, 'after a run with errors');
        self::assertNotNull($this->keeps()->read($this->handle()));
    }

    public function testAFailedRunKeepsItAndItsPageOffersRunAgain(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        // Luster's own listings can't be read, so Enthusiast can't plan where anything goes.
        $pdo->failOn = '/^SELECT listingid, url, dbtable FROM owned/';
        $controller  = $this->controller($app);

        $controller->run($form, self::PARAMS);
        $pdo->failOn = null;

        $this->assertKept($pdo, 'after a refused run');
        $page = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('Nothing was imported', $page);
        self::assertStringContainsString('Run Again With the Same Settings', $page);
        self::assertStringNotContainsString('Try Again', $page, 'Run again is the way to try again');
    }

    public function testTheRowAndTheKeepNeverHoldTheConnectionDetails(): void
    {
        [$app, $pdo] = $this->app();
        unset($_SESSION['lstr_import_dump_prefix'], $_SESSION['lstr_import_dump_tables']);
        $_SESSION['lstr_import_credentials'] = ['host' => "secret'host", 'port' => 3306, 'name' => 'secretdb', 'user' => 'secretuser', 'pass' => 'secretpass'];

        $this->controller($app)->run(self::post(['own_backup' => '1']), self::PARAMS);

        $record = (string) file_get_contents($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_' . $this->handle() . '.json');
        $row    = (string) $pdo->query('SELECT report FROM lstr_import_runs')->fetchColumn();
        foreach (['secret'] as $part) {
            self::assertStringNotContainsString($part, $record, 'the keep record');
            self::assertStringNotContainsString($part, $row, 'the run row');
        }
        self::assertSame('live', $this->keeps()->read($this->handle())['connection']);
        self::assertSame('secretuser', $_SESSION['lstr_import_credentials']['user'], 'the session keeps them, for Run again');
    }

    // ---- Run again ------------------------------------------------------------

    public function testRunAgainHandsItToTheNewRunAndDeletingTheOldReportLeavesIt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        [$first] = $this->runIds($pdo);

        $this->now += 3600;
        $preview = $controller->preview(self::get(), self::PARAMS);
        self::assertFalse($preview->isRedirect(), 'Run again is the Preview again');
        $controller->run($this->confirmed($pdo), self::PARAMS);

        [, $second] = $this->runIds($pdo);
        self::assertSame($handle, $this->handle(), 'the same keep');
        $record = $this->keeps()->read($handle);
        self::assertSame($second, $record['run'], 'it\'s the new run\'s now');
        self::assertSame($this->now + ImportKeeps::KEEP_SECONDS, $record['expires'], 'its 2 hours start again from the new run');

        $controller->deleteRun(self::post(), ['id' => (string) $first]);
        self::assertSame([$second], $this->runIds($pdo), 'the old report is gone');
        $this->assertKept($pdo, 'deleting the old run\'s report');
        self::assertSame($record, $this->keeps()->read($handle));
        self::assertStringContainsString('Run Again With the Same Settings', $controller->result(self::get(), self::PARAMS)->getBody());
    }

    public function testWithoutTheHistoryTheKeepStillWorksByItsHandle(): void
    {
        [$app, $pdo] = $this->app(false);
        $controller  = $this->controller($app);

        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        self::assertNull($this->keeps()->read($handle)['run'], 'no row to belong to');
        $this->assertKept($pdo, 'with no history');
        self::assertStringContainsString('The old database stays connected until', $controller->result(self::get(), self::PARAMS)->getBody());

        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertSame($handle, $this->handle(), 'Run again takes it by its handle');
        $this->assertKept($pdo, 'after running again');
    }

    public function testARunWaitsWhileItsKeepIsInUse(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $using = $this->keeps()->use($this->handle(), 7, 'enthusiast', null, $pdo);
        self::assertInstanceOf(ImportKeep::class, $using);

        $response = $controller->run($this->confirmed($pdo), self::PARAMS);
        $using->release();

        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        self::assertStringContainsString('Luster is using the old database for something else right now', (string) $_SESSION['lstr_flash_error']);
        self::assertTrue($_SESSION['lstr_import_back_to_preview'], '/result sends the wizard back');
        $this->assertKept($pdo, 'a run that waits');
    }

    public function testARunWhoseKeepIsGoneStartsNothingAndSaysWhy(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $this->seedWizardKeys();
        $form = $this->confirmed($pdo);

        $this->now += ImportKeeps::KEEP_SECONDS;
        $response = $controller->run($form, self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        $this->assertGone($pdo, 'its 2 hours were up');
        self::assertStringContainsString("isn't connected any more", (string) $_SESSION['lstr_flash_error']);

        $page = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString(htmlspecialchars("isn't connected any more", ENT_QUOTES), $page, 'the result page says so');
        self::assertStringNotContainsString('Run Again With the Same Settings', $page);
    }

    // ---- What removes it -------------------------------------------------------

    public function testItsExpiryTakesItAndTheWizardStartsAgainFromConnect(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $this->seedWizardKeys();

        $this->now += ImportKeeps::KEEP_SECONDS - 1;
        self::assertStringContainsString('Run Again With the Same Settings', $controller->result(self::get(), self::PARAMS)->getBody(), 'a second to go');
        $this->assertKept($pdo, 'a second to go');

        $this->now += 1;
        $response = $controller->preview(self::get(), self::PARAMS);
        self::assertStringEndsWith('/admin/import/enthusiast/connect', (string) $response->getRedirectUrl());
        self::assertStringContainsString('its 2 hours ran out', (string) $_SESSION['lstr_flash_error']);
        $this->assertGone($pdo, 'at expiry');
        self::assertArrayHasKey('lstr_import_run', $_SESSION, 'the run itself stays, for /result');
    }

    public function testExpiryOnAnyAdminPageTakesItEvenWithNoImportPageOpen(): void
    {
        [$app, $pdo] = $this->app();
        $this->controller($app)->run($this->confirmed($pdo), self::PARAMS);

        $this->now += ImportKeeps::KEEP_SECONDS;
        $this->keeps()->removeExpired($pdo); // what Application::removeExpiredImportKeeps() runs

        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertFalse($this->tableExists($pdo, self::PREFIX . $table), $table);
        }
        self::assertFileDoesNotExist($this->zipPath());
        self::assertNull($this->keeps()->read($this->handle()));
    }

    public function testForgetRemovesItNow(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $this->seedWizardKeys();

        $response = $controller->forgetKept(self::post(), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        $this->assertGone($pdo, 'Forget');
        self::assertCount(1, $this->runIds($pdo), 'the run\'s report stays');
        $page = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('Luster has let go of the old database', $page);
        self::assertStringNotContainsString('Run Again With the Same Settings', $page);
        self::assertStringContainsString('Your data came over.', $page);
    }

    public function testForgetIsAPostAndLeavesAKeepInUse(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);

        $controller->forgetKept(self::get(), self::PARAMS);
        $this->assertKept($pdo, 'a GET removes nothing');

        $using = $this->keeps()->use($this->handle(), 7, 'enthusiast', null, $pdo);
        self::assertInstanceOf(ImportKeep::class, $using);
        $controller->forgetKept(self::post(), self::PARAMS);
        $using->release();

        $this->assertKept($pdo, 'in use');
        self::assertStringContainsString("can't let go of it yet", (string) $_SESSION['lstr_flash_error']);
    }

    public function testANewImportTakesIt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $this->seedWizardKeys();

        $controller->index(self::get(), []);

        $this->assertGone($pdo, 'the import index');
    }

    public function testAnotherAdminsKeepIsNeverTakenByThisOnesNewImport(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();

        $_SESSION['lstr_admin_id'] = 8; // another admin signs in in this browser
        $page = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringNotContainsString('Run Again With the Same Settings', $page, 'it is not theirs to run again');
        self::assertArrayNotHasKey('lstr_import_dump_prefix', $_SESSION, 'nor to read from');
        $controller->index(self::get(), []);

        self::assertNotNull($this->keeps()->read($handle), 'it stays until its time is up');
        self::assertFileExists($this->zipPath());
        self::assertTrue($this->tableExists($pdo, self::PREFIX . 'moon'));
    }

    public function testANewImportLeavesAKeepInUseToItsExpiry(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $using  = $this->keeps()->use($handle, 7, 'enthusiast', null, $pdo);
        self::assertInstanceOf(ImportKeep::class, $using);

        $controller->index(self::get(), []);

        self::assertArrayNotHasKey('lstr_import_keep', $_SESSION, 'the session lets go of it');
        self::assertArrayNotHasKey('lstr_import_dump_prefix', $_SESSION);
        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertTrue($this->tableExists($pdo, self::PREFIX . $table), "{$table}: the session's own clean-up leaves what's kept");
        }
        self::assertFileExists($this->zipPath());

        $using->release();
        $this->now += ImportKeeps::KEEP_SECONDS;
        $this->keeps()->removeExpired($pdo);
        $this->assertGone($pdo, 'its expiry, once nobody uses it');
    }

    public function testANewSqlUploadTakesIt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $sql = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'another.sql';
        file_put_contents($sql, 'CREATE TABLE owned (listingid INT);' . PHP_EOL . 'INSERT INTO owned VALUES (1);' . PHP_EOL);

        $upload = new Request([], ['_conn_mode' => 'dump'], ['REQUEST_METHOD' => 'POST'], [
            'sql_dump' => ['name' => 'another.sql', 'tmp_name' => $sql, 'error' => UPLOAD_ERR_OK, 'size' => filesize($sql)],
        ], []);
        $controller->connect($upload, self::PARAMS);

        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertFalse($this->tableExists($pdo, self::PREFIX . $table), $table);
        }
        self::assertFileDoesNotExist($this->zipPath());
        self::assertSame([], glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_*') ?: []);
    }

    public function testTheCardIsOnlyForTheRunItsKeepBelongsTo(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $keep = $this->keeps()->takeForRun($this->handle(), 7, 'enthusiast', $pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        $this->keeps()->handOn($keep, 99);
        $keep->release();

        self::assertStringNotContainsString('Run Again With the Same Settings', $controller->result(self::get(), self::PARAMS)->getBody());
    }

    public function testTheRunHoldsItsKeepWhileItReads(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $form   = $this->confirmed($pdo);
        $other  = $this->runsConnection(); // another request's connection

        $seen = null;
        $pdo->beforeStatement = function (string $sql) use (&$seen, $handle, $other): void {
            // The importer's first read of the upload (the keep's own check, SELECT 1, comes before).
            if ($seen !== null || !str_contains($sql, self::PREFIX . 'owned') || str_starts_with($sql, 'SELECT 1 FROM')) {
                return;
            }
            $keeps = $this->keeps();
            $seen  = [
                'run'    => $keeps->read($handle)['run'],
                'use'    => $keeps->use($handle, 7, 'enthusiast', null, $other),
                'forget' => $keeps->forget($handle, 7, $other),
            ];
            $this->now += ImportKeeps::KEEP_SECONDS * 2;
            $keeps->removeExpired($other);
            $seen['after expiry'] = $keeps->read($handle) !== null;
            $this->now -= ImportKeeps::KEEP_SECONDS * 2;
        };
        $controller->run($form, self::PARAMS);
        $pdo->beforeStatement = null;

        self::assertIsArray($seen, 'the importer read the upload');
        self::assertSame(max($this->runIds($pdo)), $seen['run'], 'it belongs to the new run from its start');
        self::assertSame(ImportKeeps::BUSY, $seen['use'], 'nothing else uses it meanwhile');
        self::assertSame(ImportKeeps::BUSY, $seen['forget'], 'nor removes it');
        self::assertTrue($seen['after expiry'], 'nor does its expiry');
        $this->assertKept($pdo, 'after the run');
    }

    public function testBellaBuffsFilesAKeepNamesAreLeftToIt(): void
    {
        [$app] = $this->app();
        $dir      = $this->runsLockDir();
        $approved = $dir . DIRECTORY_SEPARATOR . 'import_bb_approved_1111111111111111.txt';
        $pending  = $dir . DIRECTORY_SEPARATOR . 'import_bb_pending_2222222222222222.txt';
        file_put_contents($approved, 'a');
        file_put_contents($pending, 'p');
        $this->keeps()->make(9, 'bellabuffs', 'files', ['files' => [basename($approved)], 'prefix' => null, 'tables' => []], $this->pdo)?->release();
        $_SESSION['lstr_import_bb_approved'] = $approved;
        $_SESSION['lstr_import_bb_pending']  = $pending;

        (new \ReflectionMethod(ImportController::class, 'cleanupBbTempFiles'))->invoke($this->controller($app));

        self::assertFileExists($approved, 'kept');
        self::assertFileDoesNotExist($pending, 'not kept');
        self::assertArrayNotHasKey('lstr_import_bb_approved', $_SESSION);
    }

    public function testTheSweepsLeaveWhatsKeptAndRemoveTheRest(): void
    {
        [$app, $pdo] = $this->app();
        unset($_SESSION['lstr_import_zip_path']);
        $dir  = $this->runsLockDir();
        $old  = $this->now - 25 * 3600;
        $live = $dir . DIRECTORY_SEPARATOR . 'import_zip_aaaaaaaaaaaaaaaa.zip';
        $done = $dir . DIRECTORY_SEPARATOR . 'import_zip_bbbbbbbbbbbbbbbb.zip';
        $none = $dir . DIRECTORY_SEPARATOR . 'import_zip_cccccccccccccccc.zip';
        foreach ([$live, $done, $none] as $path) {
            file_put_contents($path, 'x');
            touch($path, $old);
        }
        // Another session's keep, in its 2 hours, and one whose time is up.
        $this->keeps()->make(9, 'codesort', 'live', ['files' => [basename($live)], 'prefix' => null, 'tables' => []], $this->pdo)?->release();
        $this->now -= ImportKeeps::KEEP_SECONDS;
        $this->keeps()->make(9, 'codesort', 'live', ['files' => [basename($done)], 'prefix' => null, 'tables' => []], $this->pdo)?->release();
        $this->now += ImportKeeps::KEEP_SECONDS;

        // The import index's ZIP sweep on its own (the index's table sweep removes run-out keeps too).
        (new \ReflectionMethod(ImportController::class, 'cleanupStaleZips'))->invoke($this->controller($app));

        self::assertFileExists($live, 'a keep in its 2 hours');
        self::assertFileDoesNotExist($done, 'a keep whose time is up');
        self::assertFileDoesNotExist($none, 'a day-old upload nothing keeps');
        self::assertCount(2, glob($dir . DIRECTORY_SEPARATOR . 'import_keep_*') ?: [], 'only the live keep\'s record and lock are left');
    }

    public function testAReplacedZipIsLeftToItsKeep(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $newer = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_zip_9999999999999999.zip';
        file_put_contents($newer, 'x');

        (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);

        self::assertFileExists($this->zipPath(), 'the kept ZIP stays with its keep');
        self::assertSame($newer, $_SESSION['lstr_import_zip_path']);

        $_SESSION['lstr_import_scope']['_zip_path'] = $newer;
        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertFileDoesNotExist($this->zipPath(), 'the next run lets go of the ZIP it no longer reads');
        self::assertSame([basename($newer)], $this->keeps()->read($this->handle())['files']);
    }

    public function testNothingIsRemovedWhileTheKeepsListIsSomeoneElses(): void
    {
        [$app, $pdo] = $this->app(); // an upload no run has kept yet
        $controller  = $this->controller($app);
        $dir      = $this->runsLockDir();
        $approved = $dir . DIRECTORY_SEPARATOR . 'import_bb_approved_5555555555555555.txt';
        $dayOld   = $dir . DIRECTORY_SEPARATOR . 'import_zip_dddddddddddddddd.zip';
        $newer    = $dir . DIRECTORY_SEPARATOR . 'import_zip_9999999999999999.zip';
        foreach ([$approved, $dayOld, $newer] as $path) {
            file_put_contents($path, 'x');
        }
        touch($dayOld, $this->now - 25 * 3600);
        $_SESSION['lstr_import_bb_approved'] = $approved;

        // A run in another request is making its keep.
        $other = fopen($dir . DIRECTORY_SEPARATOR . 'import_keeps.lock', 'cb');
        self::assertTrue(flock($other, LOCK_EX));
        try {
            (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);
            $controller->index(self::get(), []);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }

        foreach (['owned', 'category', 'moon'] as $table) {
            self::assertTrue($this->tableExists($pdo, self::PREFIX . $table), "{$table}: the session's own clean-up waits");
        }
        self::assertFileExists($this->zipPath(), 'the ZIP a new one replaces waits');
        self::assertFileExists($approved, 'BellaBuffs\' upload waits');
        self::assertFileExists($dayOld, 'the 24-hour sweep waits');

        // Once the list is free, the same clean-ups remove them.
        $_SESSION['lstr_import_dump_prefix'] = self::PREFIX;
        $_SESSION['lstr_import_dump_tables'] = ['owned', 'category', 'moon', '_schema' => 'enthusiast_unprefixed'];
        $_SESSION['lstr_import_bb_approved'] = $approved;
        $_SESSION['lstr_import_zip_path']    = $this->zipPath();
        (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);
        $controller->index(self::get(), []);
        self::assertFalse($this->tableExists($pdo, self::PREFIX . 'moon'));
        self::assertFileDoesNotExist($this->zipPath());
        self::assertFileDoesNotExist($approved);
        self::assertFileDoesNotExist($dayOld);
    }

    // ---- When the keep can't be made or written ---------------------------------

    public function testAFirstRunWhoseUploadASweepRemovedStartsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        $pdo->exec('DROP TABLE ' . self::PREFIX . 'moon'); // the 24-hour sweep got to it first

        $response = $this->controller($app)->run($form, self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertSame([], $this->runIds($pdo), 'nothing started');
        self::assertStringContainsString("isn't there any more", (string) $_SESSION['lstr_flash_error']);
        self::assertArrayNotHasKey('lstr_import_dump_prefix', $_SESSION, 'the wizard starts again');
        self::assertSame([], glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_*') ?: []);
    }

    public function testAFirstRunWhosePictureZipASweepRemovedStartsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        unlink($this->zipPath()); // the 24-hour sweep got to it first

        $response = $this->controller($app)->run($form, self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertSame([], $this->runIds($pdo), 'nothing started');
        self::assertStringContainsString("isn't there any more", (string) $_SESSION['lstr_flash_error']);
        self::assertArrayNotHasKey('lstr_import_scope', $_SESSION, 'the wizard starts again');
        self::assertSame([], glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_*') ?: []);
    }

    public function testRunAgainWithANewZipASweepRemovedStartsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $newer = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_zip_9999999999999999.zip';
        file_put_contents($newer, 'x');
        (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);
        $_SESSION['lstr_import_scope']['_zip_path'] = $newer;
        $form = $this->confirmed($pdo);
        unlink($newer); // a day old, and nothing kept it yet

        $response = $controller->run($form, self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        self::assertStringContainsString("isn't there any more", (string) $_SESSION['lstr_flash_error']);
        $this->assertGone($pdo, 'the session started again');
    }

    public function testRunAgainHoldsANewZipWhileItRuns(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $newer  = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_zip_9999999999999999.zip';
        file_put_contents($newer, 'x');
        touch($newer, $this->now - 25 * 3600); // uploaded a day ago
        (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);
        $_SESSION['lstr_import_scope']['_zip_path'] = $newer;
        $form = $this->confirmed($pdo);

        $seen = null;
        $pdo->beforeStatement = function (string $sql) use (&$seen, $handle, $app): void {
            if ($seen !== null || !str_contains($sql, self::PREFIX . 'owned') || str_starts_with($sql, 'SELECT 1 FROM')) {
                return;
            }
            $seen = ['files' => $this->keeps()->read($handle)['files']];
            // The import index's ZIP sweep, in another request, while the run reads.
            (new \ReflectionMethod(ImportController::class, 'cleanupStaleZips'))->invoke($this->controller($app));
        };
        $controller->run($form, self::PARAMS);
        $pdo->beforeStatement = null;

        self::assertIsArray($seen);
        self::assertSame([self::ZIP, basename($newer)], $seen['files'], 'the run\'s keep holds the new ZIP from its start');
        self::assertFileExists($newer, 'so the sweep left it');
        self::assertSame([basename($newer)], $this->keeps()->read($handle)['files'], 'and after the run, only what it read');
        self::assertFileDoesNotExist($this->zipPath());
    }

    public function testReconnectingWhileTheOldKeepIsInUseStartsClean(): void
    {
        [$app, $pdo] = $this->app(true, true);
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $old   = $this->handle();
        $using = $this->keeps()->use($old, 7, 'enthusiast', null, $pdo);
        self::assertInstanceOf(ImportKeep::class, $using);

        // A new connection (debug mode's Fanatically shortcut, the same branch as a live one).
        $controller->connect(self::post(['_conn_mode' => 'live', 'db_host' => '', 'db_name' => '', 'db_user' => '', 'fn_table_prefix' => 'fanatic_']), ['source' => 'fanatically']);
        $using->release();

        foreach (['lstr_import_zip_path', 'lstr_import_scope', 'lstr_import_dump_prefix', 'lstr_import_dump_tables', 'lstr_import_keep'] as $key) {
            self::assertArrayNotHasKey($key, $_SESSION, "{$key}: the new import names nothing the old keep holds");
        }
        self::assertSame(['fn_prefix' => 'fanatic_'], $_SESSION['lstr_import_credentials']);
        self::assertNotNull($this->keeps()->read($old), 'the old keep was in use, so it stays until its time is up');
        self::assertFileExists($this->zipPath());

        $this->now += ImportKeeps::KEEP_SECONDS;
        $this->keeps()->removeExpired($pdo);
        self::assertFileDoesNotExist($this->zipPath(), 'it goes with the old keep, and nothing else named it');
    }

    // ---- A Run form for another source (Unit 7-6a) ------------------------------

    public function testARunFormForAnotherSourceFromAnOlderPageStartsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $this->now += 3600;

        // A Fanatically Preview opened earlier in another tab: its Run form, backup ticked.
        $response = $controller->run(self::post(['own_backup' => '1']), ['source' => 'fanatically']);

        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        self::assertSame([$handle], $this->keepHandles(), 'and no second keep holds what the first one does');
        self::assertSame(
            'Nothing was imported: that Run button was on an older page, and Luster is set up for an import from Enthusiast now. To import from Fanatically, connect below (Luster then lets go of what it kept from the Enthusiast import).',
            $_SESSION['lstr_flash_error'] ?? null,
        );
        self::assertSame($handle, $this->handle(), 'the session still names the Enthusiast keep');
        $this->assertKept($pdo, 'the Enthusiast import\'s keep is as it was');
        $this->assertResultGoesToConnectWithTheMessage($controller, 'fanatically');

        // At that keep's time, it takes what it held, and nothing else named any of it.
        $this->now += ImportKeeps::KEEP_SECONDS;
        $this->keeps()->removeExpired($pdo);
        self::assertSame([], $this->keepHandles());
        self::assertFileDoesNotExist($this->zipPath());
    }

    public function testARunFormForAnotherSourceBeforeAnyRunStartsNothingEither(): void
    {
        [$app, $pdo] = $this->app(); // the Options say Enthusiast; nothing has run yet
        $controller  = $this->controller($app);

        $response = $controller->run(self::post(['own_backup' => '1']), ['source' => 'fanatically']);

        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        self::assertSame([], $this->runIds($pdo), 'nothing started');
        self::assertSame([], $this->keepHandles(), 'and nothing was kept for it');
        self::assertSame(
            'Nothing was imported: that Run button was on an older page, and Luster is set up for an import from Enthusiast now. To import from Fanatically, connect below.',
            $_SESSION['lstr_flash_error'] ?? null,
        );
        $this->assertResultGoesToConnectWithTheMessage($controller, 'fanatically');

        // The Enthusiast import still runs, and its keep is the only one.
        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertSame('finished', $pdo->query('SELECT outcome FROM lstr_import_runs')->fetchColumn());
        self::assertSame([$this->handle()], $this->keepHandles());
    }

    public function testARunForAnotherSourceThanTheKeepsStartsNothingWhateverTheOptionsSay(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        // Fanatically's Options step saved over Enthusiast's, but the keep is Enthusiast's.
        $_SESSION['lstr_import_scope']['source'] = 'fanatically';

        $response = $controller->run(self::post(['own_backup' => '1']), ['source' => 'fanatically']);

        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        self::assertSame([$handle], $this->keepHandles(), 'and no second keep holds what the first one does');
        self::assertStringContainsString('set up for an import from Enthusiast now', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $this->assertKept($pdo, 'the Enthusiast import\'s keep is as it was');
        $this->assertResultGoesToConnectWithTheMessage($controller, 'fanatically');
    }

    public function testAnOlderRunFormForTheKeepsSourceAfterAnotherSourcesOptionsGoesToConnect(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $older  = $this->confirmed($pdo); // the Enthusiast Preview's Run form, left open

        // Options that say Fanatically over the Enthusiast keep. The Options step can't
        // save them any more (Unit 7-6b, below), so they're set here, as a session could
        // still have them from before.
        $_SESSION['lstr_import_scope']['source'] = 'fanatically';

        $response = $controller->run($older, self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/connect', (string) $response->getRedirectUrl());
        self::assertCount(1, $this->runIds($pdo), 'nothing started');
        self::assertSame([$handle], $this->keepHandles());
        self::assertSame(
            'Nothing was imported: that Run button was on an older page, and Luster is set up for an import from Fanatically now. To import from Enthusiast, connect below (Luster then lets go of what it kept from the Enthusiast import).',
            $_SESSION['lstr_flash_error'] ?? null,
            'the keep is named by its own source',
        );
        // Enthusiast's earlier run is still the session's, but /result goes on to Connect.
        $this->assertResultGoesToConnectWithTheMessage($controller, 'enthusiast');
        self::assertStringContainsString('Run Again With the Same Settings', $controller->result(self::get(), self::PARAMS)->getBody(), 'and only once');
    }

    // ---- The Options and the Preview for another source (Unit 7-6b) -------------

    public function testAnotherSourcesOptionsCantSaveOverTheKeptImport(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $older = $this->confirmed($pdo);

        foreach ([self::post(['conflict_strategy' => 'skip', 'import_members' => '1']), self::get()] as $request) {
            $response = $controller->scope($request, ['source' => 'fanatically']);
            self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
            self::assertSame(
                'Luster is set up for an import from Enthusiast now. To import from Fanatically, connect below (Luster then lets go of what it kept from the Enthusiast import).',
                $_SESSION['lstr_flash_error'] ?? null,
            );
            unset($_SESSION['lstr_flash_error']);
        }
        self::assertSame($this->scope(), $_SESSION['lstr_import_scope'], 'the Enthusiast Options are as they were');

        // So the Enthusiast Preview's Run form runs again as it would have.
        $controller->run($older, self::PARAMS);
        self::assertCount(2, $this->runIds($pdo));
    }

    public function testAnotherSourcesOptionsStillOpenWhenNothingsKept(): void
    {
        [$app] = $this->app(); // the Options say Enthusiast, nothing has run: a new connection keeps them
        $response = $this->controller($app)->scope(self::get(), ['source' => 'fanatically']);

        self::assertNull($response->getRedirectUrl());
        self::assertStringContainsString('Import Options', $response->getBody());
    }

    public function testAnotherSourcesPreviewReadsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $read = [];
        $pdo->beforeStatement = static function (string $sql) use (&$read): void {
            if (str_contains($sql, self::PREFIX)) {
                $read[] = $sql;
            }
        };

        $response = $controller->preview(self::get(), ['source' => 'fanatically']);
        $pdo->beforeStatement = null;

        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        self::assertSame([], $read, 'nothing of the Enthusiast upload was read');
        self::assertStringContainsString('Luster is set up for an import from Enthusiast now. To import from Fanatically, connect below', (string) ($_SESSION['lstr_flash_error'] ?? ''));
        $this->assertKept($pdo, 'the Enthusiast keep is as it was');
    }

    public function testAnotherSourcesPreviewBeforeAnyRunReadsNothingEither(): void
    {
        [$app, $pdo] = $this->app(); // the Options say Enthusiast
        $response = $this->controller($app)->preview(self::get(), ['source' => 'fanatically']);

        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        self::assertSame('Luster is set up for an import from Enthusiast now. To import from Fanatically, connect below.', $_SESSION['lstr_flash_error'] ?? null);
    }

    // ---- The Preview holds the keep while it reads (Unit 7-6b) -------------------

    public function testThePreviewHoldsTheKeepWhileItReads(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();

        $seen = null;
        $pdo->beforeStatement = function (string $sql) use (&$seen, $handle, $pdo): void {
            if ($seen !== null || !str_contains($sql, self::PREFIX . 'owned') || str_starts_with($sql, 'SELECT 1 FROM')) {
                return;
            }
            // Other requests, while the Preview reads the kept tables. A Compare can read
            // alongside; a Forget and a run can't have it.
            $shared = $this->keeps()->use($handle, 7, 'enthusiast', null, $pdo);
            $seen   = [
                'shared' => $shared instanceof ImportKeep ? 'held' : $shared,
                'forget' => $this->keeps()->forget($handle, 7, $pdo),
                'run'    => $this->keeps()->takeForRun($handle, 7, 'enthusiast', $pdo),
            ];
            if ($shared instanceof ImportKeep) {
                $shared->release();
            }
            // Its time is up meanwhile, too: the sweep leaves it while it's read.
            $this->now += ImportKeeps::KEEP_SECONDS;
            $this->keeps()->removeExpired($pdo);
            $seen['after_sweep'] = $this->keeps()->read($handle) !== null;
            $this->now -= ImportKeeps::KEEP_SECONDS;
        };
        $page = $controller->preview(self::get(), self::PARAMS);
        $pdo->beforeStatement = null;

        self::assertSame(['shared' => 'held', 'forget' => ImportKeeps::BUSY, 'run' => ImportKeeps::BUSY, 'after_sweep' => true], $seen);
        self::assertStringContainsString('Dry Run Results', $page->getBody(), 'the Preview read it all');
        $this->assertKept($pdo, 'nothing was removed while the Preview read it');
        self::assertSame(ImportKeeps::REMOVED, $this->keeps()->forget($handle, 7, $pdo), 'and it was let go of after');
    }

    public function testThePreviewReadsNothingWhileARunHoldsTheKeep(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $running = $this->keeps()->takeForRun($this->handle(), 7, 'enthusiast', $pdo);
        self::assertInstanceOf(ImportKeep::class, $running);
        $read = [];
        $pdo->beforeStatement = static function (string $sql) use (&$read): void {
            if (str_contains($sql, self::PREFIX)) {
                $read[] = $sql;
            }
        };

        $page = $controller->preview(self::get(), self::PARAMS)->getBody();
        $pdo->beforeStatement = null;
        $running->release();

        self::assertSame([], $read, 'nothing was read');
        self::assertStringContainsString(htmlspecialchars("Luster is running this import right now, or tidying away what it kept, so the Preview can't read the old data yet. Open the Preview again in a moment.", ENT_QUOTES), $page);
        self::assertStringNotContainsString('Dry Run Results', $page);
        $this->assertKept($pdo, 'and the keep is as it was');
        self::assertSame(ImportKeeps::REMOVED, $this->keeps()->forget($this->handle(), 7, $pdo), 'the Preview let go of nothing it didn\'t hold');
    }

    public function testThePreviewOfAKeepNoLongerWholeStartsAgain(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $pdo->exec('DROP TABLE ' . self::PREFIX . 'moon'); // removed by hand

        $response = $controller->preview(self::get(), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/connect', (string) $response->getRedirectUrl());
        self::assertStringContainsString("isn't connected any more", (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], $this->keepHandles(), 'the keep went');
        self::assertFileDoesNotExist($this->zipPath(), 'with what it held');
        self::assertArrayNotHasKey('lstr_import_dump_prefix', $_SESSION, 'and the wizard starts again');
    }

    public function testBeforeAFirstRunThePreviewHoldsNothing(): void
    {
        [$app, $pdo] = $this->app();
        $page = $this->controller($app)->preview(self::get(), self::PARAMS)->getBody();

        self::assertStringContainsString('Dry Run Results', $page);
        self::assertSame([], $this->keepHandles(), 'no keep is made by a Preview');
    }

    // ---- What it reads (Unit 7-6b) -----------------------------------------------

    public function testANewSqlUploadNotesWhenItWasUploaded(): void
    {
        [$app] = $this->app();
        $sql = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'another.sql';
        file_put_contents($sql, 'CREATE TABLE owned (listingid INT);' . PHP_EOL . 'INSERT INTO owned VALUES (1);' . PHP_EOL);
        $upload = new Request([], ['_conn_mode' => 'dump'], ['REQUEST_METHOD' => 'POST'], [
            'sql_dump' => ['name' => 'another.sql', 'tmp_name' => $sql, 'error' => UPLOAD_ERR_OK, 'size' => filesize($sql)],
        ], []);

        $before = time();
        $this->controller($app)->connect($upload, self::PARAMS);

        $at = $_SESSION['lstr_import_dump_tables']['_uploaded'] ?? null;
        self::assertIsInt($at);
        self::assertGreaterThanOrEqual($before, $at);
        self::assertLessThanOrEqual(time(), $at);
        self::assertSame(['owned'], array_values(array_filter($_SESSION['lstr_import_dump_tables'], 'is_int', ARRAY_FILTER_USE_KEY)), 'the tables are still the list');
    }

    public function testTidyingAnUploadDropsOnlyItsTables(): void
    {
        [$app, $pdo] = $this->app();
        $_SESSION['lstr_import_dump_tables']['_uploaded'] = time();
        $dropped = [];
        $pdo->beforeStatement = static function (string $sql) use (&$dropped): void {
            if (str_starts_with($sql, 'DROP TABLE')) {
                $dropped[] = $sql;
            }
        };

        $this->controller($app)->index(self::get(), []); // Import Data tidies the session's upload away

        $pdo->beforeStatement = null;
        self::assertSame(
            ['DROP TABLE IF EXISTS `' . self::PREFIX . 'owned`', 'DROP TABLE IF EXISTS `' . self::PREFIX . 'category`', 'DROP TABLE IF EXISTS `' . self::PREFIX . 'moon`'],
            $dropped,
            'never a table named after the upload\'s time',
        );
    }

    public function testThePreviewAndStepFiveNameTheUploadedFileAndWhen(): void
    {
        [$app, $pdo] = $this->app();
        $at = mktime(8, 50, 0, 11, 29, 2026);
        $_SESSION['lstr_import_dump_tables']['_uploaded'] = $at;
        touch($this->zipPath(), $at + 3600);
        $controller = $this->controller($app);

        $preview = $controller->preview(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('<div class="field-label">Reads</div>', $preview);
        self::assertStringContainsString('The SQL file you uploaded on 29 Nov 2026 at 08:50, and the picture ZIP you uploaded on 29 Nov 2026 at 09:50', $preview);
        self::assertStringContainsString(htmlspecialchars('An uploaded file is a copy from when it was exported: it doesn\'t have anything that changed on the old site since. For the last import before you switch over, start again from Import Data', ENT_QUOTES), $preview);

        $controller->run($this->confirmed($pdo), self::PARAMS);
        $result = $controller->result(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('Run again reads the SQL file you uploaded on 29 Nov 2026 at 08:50, and the picture ZIP you uploaded on 29 Nov 2026 at 09:50.', $result);
        self::assertStringContainsString(htmlspecialchars('The picture ZIP is a copy too: if any picture changed on the old site since, upload a new one.', ENT_QUOTES), $result);
    }

    public function testALiveDatabaseIsNamedByItsKindOfHostOnly(): void
    {
        [$app] = $this->app();
        $controller = $this->controller($app);
        unset($_SESSION['lstr_import_dump_prefix'], $_SESSION['lstr_import_dump_tables']);
        $reads   = new \ReflectionMethod(ImportController::class, 'whatItReads');
        $options = ImportOptions::fromPost(['source' => 'enthusiast']);

        $cases = [
            'localhost'        => 'this_server',
            'LocalHost'        => 'this_server',
            '127.0.0.1'        => 'this_server',
            '::1'              => 'this_server',
            '[::1]'            => 'this_server',
            'db.example.test'  => 'another_server',
        ];
        foreach ($cases as $host => $where) {
            $_SESSION['lstr_import_credentials'] = ['host' => $host, 'port' => 3306, 'name' => 'old', 'user' => 'u', 'pass' => 'p'];
            self::assertSame(['kind' => 'live', 'where' => $where, 'uploaded' => null, 'zip' => false, 'zip_at' => null], $reads->invoke($controller, 'enthusiast', $options), $host);
        }

        $_SESSION['lstr_import_credentials'] = ['host' => '', 'port' => '', 'name' => '', 'user' => '', 'pass' => ''];
        self::assertSame('same_database', $reads->invoke($controller, 'enthusiast', $options)['kind']);
    }

    public function testAConnectionWithItsBoxesLeftBlankReadsLustersOwnDatabase(): void
    {
        [$app] = $this->app();
        $controller = $this->controller($app);
        unset($_SESSION['lstr_import_dump_prefix'], $_SESSION['lstr_import_dump_tables']);
        // What Connect stores when its database boxes are left blank: Luster's own login, marked.
        [$credentials] = (new \ReflectionMethod(ImportController::class, 'resolveImportCredentials'))
            ->invoke($controller, ['host' => '', 'port' => '', 'name' => '', 'user' => '', 'pass' => '']);
        self::assertTrue($credentials['same_database'] ?? null);
        $_SESSION['lstr_import_credentials'] = $credentials;

        $reads = (new \ReflectionMethod(ImportController::class, 'whatItReads'))->invoke($controller, 'enthusiast', ImportOptions::fromPost(['source' => 'enthusiast']));
        self::assertSame('same_database', $reads['kind'], 'the Preview and step 5 say Luster\'s own database');
        self::assertSame('same_database', (new \ReflectionMethod(ImportController::class, 'connectionKind'))->invoke($controller, 'enthusiast', $credentials, false), 'and so does the saved report');
    }

    public function testLustersOwnDatabaseServerIsNamedSo(): void
    {
        [$app] = $this->app();
        $controller = $this->controller($app);
        $hostKind   = new \ReflectionMethod(ImportController::class, 'hostKind');

        // Luster's own database is on mysql.host.test.
        $config = $app->getConfig();
        $data   = new \ReflectionProperty($config, 'data');
        $data->setValue($config, ['db_host' => 'mysql.host.test'] + $data->getValue($config));

        self::assertSame('lusters_server', $hostKind->invoke($controller, 'MySQL.Host.Test'));
        self::assertSame('another_server', $hostKind->invoke($controller, 'mysql2.host.test'));
        self::assertSame('this_server', $hostKind->invoke($controller, 'localhost'));
    }

    public function testBellaBuffsFilesAndFolder(): void
    {
        [$app] = $this->app();
        $controller = $this->controller($app);
        unset($_SESSION['lstr_import_dump_prefix'], $_SESSION['lstr_import_dump_tables']);
        $reads   = new \ReflectionMethod(ImportController::class, 'whatItReads');
        $options = ImportOptions::fromPost(['source' => 'bellabuffs', 'image_mode' => 'zip', '_zip_path' => $this->zipPath()]);

        $approved = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_bb_approved_5555555555555555.txt';
        file_put_contents($approved, "a@example.test\n");
        touch($approved, 1795942200);
        $_SESSION['lstr_import_credentials'] = ['bb_mode' => 'upload'];
        $_SESSION['lstr_import_bb_approved'] = $approved;
        self::assertSame(['kind' => 'files', 'where' => null, 'uploaded' => 1795942200, 'zip' => false, 'zip_at' => null], $reads->invoke($controller, 'bellabuffs', $options), 'BellaBuffs reads no picture ZIP');

        $_SESSION['lstr_import_credentials'] = ['bb_mode' => 'path', 'bb_path' => '/home/someone/bb'];
        self::assertSame(['kind' => 'folder', 'where' => null, 'uploaded' => null, 'zip' => false, 'zip_at' => null], $reads->invoke($controller, 'bellabuffs', $options));
    }

    public function testWithoutTheScriptTheRefusalsOwnRedirectToConnectUsesItUp(): void
    {
        [$app, $pdo] = $this->app();
        $controller = $this->controller($app);
        $response   = $controller->run(self::post(['own_backup' => '1']), ['source' => 'fanatically']);

        // A browser without the wizard's script follows the redirect itself.
        self::assertStringEndsWith('/admin/import/fanatically/connect', (string) $response->getRedirectUrl());
        $controller->connect(self::get(), ['source' => 'fanatically']);
        self::assertArrayNotHasKey('lstr_import_back_to_connect', $_SESSION);

        // So the Enthusiast import's own step 5 is its result, not Connect.
        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertStringContainsString('Run Again With the Same Settings', $controller->result(self::get(), self::PARAMS)->getBody());
    }

    public function testImportDataLetsGoOfARefusedRunsWayToConnect(): void
    {
        [$app] = $this->app();
        $controller = $this->controller($app);
        $controller->run(self::post(['own_backup' => '1']), ['source' => 'fanatically']);
        self::assertTrue($_SESSION['lstr_import_back_to_connect'] ?? null);

        $controller->index(self::get(), []);

        self::assertArrayNotHasKey('lstr_import_back_to_connect', $_SESSION);
    }

    /**
     * What the wizard's script does after a refused Run: it loads /result, which goes on
     * to Connect, which shows the message (and only then is it used up).
     */
    private function assertResultGoesToConnectWithTheMessage(ImportController $controller, string $source): void
    {
        $message = (string) ($_SESSION['lstr_flash_error'] ?? '');
        self::assertNotSame('', $message);

        $result = $controller->result(self::get(), ['source' => $source]);
        self::assertStringEndsWith("/admin/import/{$source}/connect", (string) $result->getRedirectUrl(), '/result goes on to Connect');

        $page = $controller->connect(self::get(), ['source' => $source])->getBody();
        self::assertStringContainsString(htmlspecialchars($message, ENT_QUOTES), $page, 'Connect shows why');
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION);
        self::assertArrayNotHasKey('lstr_import_back_to_connect', $_SESSION);
    }

    public function testAFirstRunWaitsWhileASweepHasTheList(): void
    {
        [$app, $pdo] = $this->app();
        $form  = $this->confirmed($pdo);
        $sweep = fopen($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keeps.lock', 'cb');
        self::assertTrue(flock($sweep, LOCK_EX));
        try {
            $response = $this->controller($app)->run($form, self::PARAMS);
        } finally {
            flock($sweep, LOCK_UN);
            fclose($sweep);
        }

        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertSame([], $this->runIds($pdo), 'nothing started');
        self::assertStringContainsString('tidying away old uploads', (string) $_SESSION['lstr_flash_error']);
        self::assertTrue($_SESSION['lstr_import_back_to_preview']);
        $this->assertKept($pdo, 'its upload waits for it');
    }

    public function testARunWhoseKeepCantBeWrittenDoesntStart(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        [$first] = $this->runIds($pdo);
        $handle  = $this->handle();
        $form    = $this->confirmed($pdo);
        $blocker = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_' . $handle . '.json.tmp';
        self::assertTrue(mkdir($blocker));

        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            $response = $controller->run($form, self::PARAMS);
        } finally {
            restore_error_handler();
            rmdir($blocker);
        }

        // Taking it on (alsoHold()) writes the record before the run's row, so nothing starts.
        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertSame([$first], $this->runIds($pdo), 'no row');
        self::assertStringContainsString("couldn't note what this import keeps", (string) $_SESSION['lstr_flash_error']);
        self::assertSame($first, $this->keeps()->read($handle)['run'], 'the keep stays as it was');
        $this->assertKept($pdo, 'a run that didn\'t start');
    }

    public function testARunWhoseKeepCantBeHandedOnDoesntStart(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        [$first] = $this->runIds($pdo);
        $handle  = $this->handle();
        $form    = $this->confirmed($pdo);
        $blocker = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_' . $handle . '.json.tmp';

        // The disk fills up as the run's row is written, after the keep took on what it reads.
        $pdo->beforeStatement = static function (string $sql) use ($blocker): void {
            if (!is_dir($blocker) && str_starts_with(ltrim($sql), 'INSERT INTO lstr_import_runs')) {
                mkdir($blocker);
            }
        };
        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            $controller->run($form, self::PARAMS);
        } finally {
            restore_error_handler();
            $pdo->beforeStatement = null;
            if (is_dir($blocker)) {
                rmdir($blocker);
            }
        }

        $rows = $pdo->query('SELECT id, outcome, report FROM lstr_import_runs ORDER BY id')->fetchAll();
        self::assertCount(2, $rows);
        self::assertSame('refused', $rows[1]['outcome']);
        self::assertStringContainsString("couldn't note what this import keeps", (string) $rows[1]['report']);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM moon")->fetchColumn(), 'nothing imported twice');
        self::assertSame($first, $this->keeps()->read($handle)['run'], 'the keep stays as it was');
        $this->assertKept($pdo, 'a run that didn\'t start');
    }

    public function testARecordThatCantBeSavedAfterARunLeavesWhatItPromised(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $handle = $this->handle();
        $newer  = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_zip_9999999999999999.zip';
        file_put_contents($newer, 'x');
        (new \ReflectionMethod(ImportController::class, 'replaceSessionZip'))->invoke($controller, $newer);
        $_SESSION['lstr_import_scope']['_zip_path'] = $newer;
        $form    = $this->confirmed($pdo);
        $blocker = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_keep_' . $handle . '.json.tmp';

        // The disk fills up partway through the run, after it took the keep on.
        $pdo->beforeStatement = function (string $sql) use ($blocker): void {
            if (!is_dir($blocker) && str_contains($sql, self::PREFIX . 'owned') && !str_starts_with($sql, 'SELECT 1 FROM')) {
                mkdir($blocker);
            }
        };
        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            $controller->run($form, self::PARAMS);
        } finally {
            restore_error_handler();
            $pdo->beforeStatement = null;
            if (is_dir($blocker)) {
                rmdir($blocker);
            }
        }

        self::assertFileExists($this->zipPath(), 'the ZIP its record names stays');
        self::assertFileExists($newer, 'and the one it took on as the run started');
        $record = $this->keeps()->read($handle);
        self::assertSame([self::ZIP, basename($newer)], $record['files'], 'and so does its record');
        self::assertSame(max($this->runIds($pdo)), $record['run'], 'handed on as the run started');
        self::assertInstanceOf(ImportKeep::class, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $pdo), 'it\'s still whole for the next run');
        self::assertStringContainsString('so it keeps what it held before', (string) file_get_contents((string) ini_get('error_log')));
    }
}
