<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\ImportOptions;
use Luster\Import\ImportReport;
use Luster\Import\ImportRunLock;
use Luster\Repositories\ImportRunRepo;
use Luster\Support\MemberTableClaims;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\ImportErrorText;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Every import keeps a history row and a saved report, through the real controller:
 * an Enthusiast SQL upload's tables in Luster's own database (a SQLite file, so a
 * second connection sees the same rows), run the way the import page runs it. What
 * each outcome saves, what /result and the download show for it, and the fallbacks.
 */
final class ImportRunHistoryTest extends TestCase
{
    use EnthusiastImportFixture;
    use ImportRunsFixture;

    private const PREFIX = 'lstr_tmp_abc_';

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private ?TracingPdo $pdo = null;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 7, 'lstr_admin_username' => 'star'];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->failRollBack = false;
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo = null;
        }
        $this->removeRunsFixture();
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /** @return array{0: Application, 1: TracingPdo} */
    private function app(bool $history = true): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_history_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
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

    /** An uploaded file's tables, already loaded: one listing with one member. */
    private function upload(TracingPdo $pdo): void
    {
        $pdo->exec(str_replace('CREATE TABLE owned', 'CREATE TABLE ' . self::PREFIX . 'owned', self::ownedSourceDdl()));
        $pdo->exec('CREATE TABLE ' . self::PREFIX . 'category (catid INTEGER PRIMARY KEY, catname TEXT, parent INTEGER DEFAULT 0)');
        $pdo->exec('INSERT INTO ' . self::PREFIX . "owned (listingid, dbserver, dbdatabase, dbtable, url, title) VALUES (1, 'localhost', 'old_name', 'moon', 'http://a.test/moon', 'Moon')");
        $this->createSourceMemberTable($pdo, self::PREFIX . 'moon');
        $this->addFan($pdo, self::PREFIX . 'moon', ['email' => 'one@example.test']);

        $_SESSION['lstr_import_dump_prefix'] = self::PREFIX;
        $_SESSION['lstr_import_dump_tables'] = ['owned', 'category', 'moon', '_schema' => 'enthusiast_unprefixed'];
        $_SESSION['lstr_import_scope']       = $this->scope();
    }

    /** @return array<string, string> */
    private function scope(): array
    {
        return [
            'source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1',
            '_dump_table_prefix' => self::PREFIX, '_dump_schema_variant' => 'enthusiast_unprefixed',
        ];
    }

    private function controller(Application $app): ImportController
    {
        return new ImportController($app, $this->runsOn($app->getDatabase()), keeps: $this->keepsHere());
    }

    /** The Run form's post, with the member-location tick for this upload. */
    private function confirmed(TracingPdo $pdo): Request
    {
        $preview = (new EnthusiastImportSource())->preview($pdo, $pdo, ImportOptions::fromPost($this->scope()));
        return self::post(['confirm_member_location' => '1', 'member_location_fingerprint' => (string) $preview->memberConfirmation['fingerprint']]);
    }

    /**
     * The Run form's post, with "I have my own backup" ticked (the backup step is
     * ImportBackupGateTest's).
     *
     * @param array<string,string> $post
     */
    private static function post(array $post): Request
    {
        return new Request([], $post + ['own_backup' => '1'], ['REQUEST_METHOD' => 'POST'], [], []);
    }

    private static function get(): Request
    {
        return new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    private const PARAMS = ['source' => 'enthusiast'];

    /** Text as a page shows it (View::e(): an apostrophe is &#039;). */
    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array<string,mixed> the newest row */
    private function lastRow(TracingPdo $pdo): array
    {
        $row = $pdo->query('SELECT * FROM lstr_import_runs ORDER BY id DESC LIMIT 1')->fetch();
        self::assertIsArray($row, 'a row was written');
        return $row;
    }

    private static function reportOf(array $row): ImportReport
    {
        return ImportReport::fromJson((string) $row['report']);
    }

    private function resultPage(ImportController $controller): Response
    {
        return $controller->result(self::get(), self::PARAMS);
    }

    // ---- Each outcome -----------------------------------------------------

    public function testAFinishedRunIsSavedWithItsHeaderAndShown(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);

        $response = $controller->run($this->confirmed($pdo), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        $row = $this->lastRow($pdo);
        self::assertSame('finished', $row['outcome']);
        self::assertSame('enthusiast', $row['source']);
        self::assertSame('7', (string) $row['admin_id']);
        self::assertNotNull($row['finished_at']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row['lease']);
        self::assertSame([], $this->runLockFiles(), 'its lock was let go');

        $report = self::reportOf($row);
        self::assertSame('sql_file', $report->header['connection']);
        self::assertSame(['Owned listings', 'Members'], $report->header['steps']);
        self::assertSame('skip', $report->header['strategy']);
        self::assertSame('star', $report->header['admin']);
        self::assertSame(\Luster\Core\Version::CURRENT, $report->header['luster_version']);
        self::assertNotSame('', $report->header['finished']);
        self::assertSame(1, $report->result?->totalImported() > 0 ? 1 : 0);
        self::assertSame(['source' => 'enthusiast', 'id' => (int) $row['id'], 'report' => null, 'why' => '', 'floor' => null], $_SESSION['lstr_import_run']);
        self::assertSame(1, $this->rowCount($pdo, 'lstr_activity_log'));

        $page = $this->resultPage($controller);
        self::assertFalse($page->isRedirect());
        self::assertStringContainsString('Your data came over.', $page->getBody());
        self::assertStringNotContainsString("report wasn't saved", $page->getBody());

        $download = $controller->downloadReport(self::get(), self::PARAMS);
        self::assertStringContainsString('Read from: an SQL file you uploaded', $download->getBody());
        self::assertStringContainsString('Outcome: finished', $download->getBody());
    }

    public function testARunWithADataErrorIsSavedAsErrors(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        $pdo->failOn = '/^INSERT INTO `moon`/';

        $this->controller($app)->run($form, self::PARAMS);
        $pdo->failOn = null;

        self::assertSame('errors', $this->lastRow($pdo)['outcome']);
        self::assertGreaterThan(0, self::reportOf($this->lastRow($pdo))->result?->dataErrors());
    }

    public function testARunThatLostItsLockIsSavedAsStopped(): void
    {
        [$app, $pdo] = $this->app();
        // Older MySQL lets go of the run lock as soon as it's asked for an address.
        $pdo->oneLockAtATime = true;

        $this->controller($app)->run($this->confirmed($pdo), self::PARAMS);
        $pdo->oneLockAtATime = false;

        $row = $this->lastRow($pdo);
        self::assertSame('stopped', $row['outcome']);
        self::assertSame(\Luster\Import\ImportResult::STOPPED, self::reportOf($row)->result?->stop);
    }

    public function testAnImporterThatRefusesBeforeWritingIsSavedAsRefused(): void
    {
        [$app, $pdo] = $this->app();
        $form = $this->confirmed($pdo);
        // Luster's own listings can't be read, so Enthusiast can't plan where anything goes.
        $pdo->failOn = '/^SELECT listingid, url, dbtable FROM owned/';
        $controller  = $this->controller($app);

        $response = $controller->run($form, self::PARAMS);
        $pdo->failOn = null;

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        $row = $this->lastRow($pdo);
        self::assertSame('refused', $row['outcome']);
        $report = self::reportOf($row);
        self::assertNull($report->result);
        self::assertStringContainsString("couldn't read its own listing table", $report->error);
        self::assertSame(0, $this->rowCount($pdo, 'owned'));
        self::assertArrayHasKey('lstr_import_scope', $_SESSION, 'the wizard keeps its options for another try');
        self::assertArrayNotHasKey('lstr_flash_error', $_SESSION, 'the result page says it');

        $page = $this->resultPage($controller);
        self::assertStringContainsString('Nothing was imported', $page->getBody());
        self::assertStringContainsString(self::html("couldn't read its own listing table"), $page->getBody());
        self::assertStringContainsString('/admin/import/enthusiast/connect', $page->getBody(), 'with a way to try again');
    }

    public function testAChangedConfirmationIsSavedAsRefusedAndGoesBackToThePreview(): void
    {
        [$app, $pdo] = $this->app();

        $response = $this->controller($app)->run(self::post(['confirm_member_location' => '1', 'member_location_fingerprint' => 'abc123']), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertSame('refused', $this->lastRow($pdo)['outcome']);
        self::assertStringContainsString('Check it and confirm again', self::reportOf($this->lastRow($pdo))->error);
        self::assertTrue($this->tableExists($pdo, self::PREFIX . 'moon'), "the upload's tables stay");
    }

    public function testBusyMemberTablesAreSavedAsRefusedAndGoBackToThePreview(): void
    {
        [$app, $pdo] = $this->app();
        $pdo->lockAnswers[MemberTableClaims::for($app->getDatabase(), $app->getConfig())->lockName()] = 0;

        $response = $this->controller($app)->run($this->confirmed($pdo), self::PARAMS);

        self::assertStringEndsWith('/admin/import/enthusiast/preview', (string) $response->getRedirectUrl());
        self::assertSame('refused', $this->lastRow($pdo)['outcome']);
    }

    public function testARunThatNeverStartedIsRefused(): void
    {
        [$app, $pdo] = $this->app();
        // A live connection whose saved host the wizard won't use.
        unset($_SESSION['lstr_import_dump_prefix'], $_SESSION['lstr_import_dump_tables']);
        $_SESSION['lstr_import_credentials'] = ['host' => "bad'host", 'port' => 3306, 'name' => 'x', 'user' => 'u', 'pass' => 'p'];

        $this->controller($app)->run(self::post([]), self::PARAMS);

        $row = $this->lastRow($pdo);
        self::assertSame('refused', $row['outcome']);
        self::assertSame('live', self::reportOf($row)->header['connection']);
        self::assertSame('Database host contains invalid characters.', self::reportOf($row)->error);
    }

    public function testAFailedRunIsSavedWithAnErrorLineThatHoldsNoServerDetails(): void
    {
        [$app, $pdo] = $this->app();
        // A server-like error with a user, a host, a database and a path in it.
        $form = $this->confirmed($pdo);
        ImportErrorText::plant($pdo, '/^SELECT listingid FROM owned$/');
        $controller  = $this->controller($app);

        $response = $controller->run($form, self::PARAMS);
        $pdo->failOn = null;

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        $row    = $this->lastRow($pdo);
        $report = self::reportOf($row);
        self::assertSame('failed', $row['outcome']);
        self::assertNull($report->result);
        self::assertStringContainsString("reference", $report->error);
        self::assertSame([], ImportErrorText::serverDetailsIn((string) $row['report']), 'the saved report holds none');
        self::assertSame(0, $this->rowCount($pdo, 'lstr_activity_log'));
        self::assertSame(1, $this->rowCount($pdo, 'lstr_error_log'), "Luster's error log has the whole thing");
        self::assertArrayHasKey('lstr_import_scope', $_SESSION, 'kept for another try');

        $page = $this->resultPage($controller);
        self::assertStringContainsString('The import failed', $page->getBody());
        self::assertStringContainsString('Some things may already be saved', $page->getBody());
        self::assertSame([], ImportErrorText::serverDetailsIn($page->getBody()));
        self::assertSame([], ImportErrorText::serverDetailsIn($controller->downloadReport(self::get(), self::PARAMS)->getBody()));
    }

    // ---- A save left open -------------------------------------------------

    public function testWithASaveLeftOpenTheRowIsFinalizedSeparatelyAndNothingElseRuns(): void
    {
        [$app, $pdo] = $this->app();
        // The listings' Enthusiast numbers fail to save, and undoing that fails too.
        $pdo->failWhen = static function (string $sql) use ($pdo): bool {
            if (str_contains($sql, 'SELECT external_id, listing_id, external_slug_or_url FROM lstr_listing_external_refs')) {
                $pdo->failRollBack = true;
                return true;
            }
            return false;
        };

        $response = $this->controller($app)->run($this->confirmed($pdo), self::PARAMS);
        $pdo->failWhen = null;

        self::assertStringEndsWith('/admin/import/enthusiast/result', (string) $response->getRedirectUrl());
        self::assertTrue($pdo->inTransaction(), 'the save is still open');
        $row = $this->runRow((int) $_SESSION['lstr_import_run']['id']);
        self::assertSame('errors', $row['outcome'], 'finalized through the separate connection');
        self::assertSame([], $pdo->statementsMatching('/UPDATE lstr_import_runs/'), "not on the import's connection");
        self::assertSame([], $pdo->statementsMatching('/INSERT INTO lstr_activity_log/'), 'no activity log line');
        self::assertSame([], $pdo->statementsMatching('/DROP TABLE/'), "the upload's tables wait");
        self::assertSame(self::PREFIX, $_SESSION['lstr_import_dump_prefix'], 'and the session still names them');
        self::assertSame([], $this->runLockFiles());
    }

    // ---- Still running, or didn't finish ----------------------------------

    /** A row that says running, as the session's run. */
    private function runningRow(TracingPdo $pdo, string $lease): int
    {
        $start = new ImportReport(
            ImportReport::header('enthusiast', 'Enthusiast', 7, 'star', 'sql_file', ['Members'], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            ImportReport::RUNNING,
        );
        $id = (new ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 7, $lease, $start->encode());
        $_SESSION['lstr_import_run'] = ['source' => 'enthusiast', 'id' => $id, 'report' => null, 'why' => ''];
        return $id;
    }

    public function testARunWhoseRequestStillHoldsItsLockIsStillRunning(): void
    {
        [$app, $pdo] = $this->app();
        $lock = ImportRunLock::take($this->runsLockDir());
        $this->runningRow($pdo, $lock->token());
        $controller = $this->controller($app);

        $page = $this->resultPage($controller);

        self::assertStringContainsString('This import is still running', $page->getBody());
        self::assertStringContainsString('Check Again', $page->getBody());
        self::assertStringContainsString('Outcome: still running', $controller->downloadReport(self::get(), self::PARAMS)->getBody());
        $lock->release();
    }

    public function testARunWhoseLockIsFreeDidntFinish(): void
    {
        [$app, $pdo] = $this->app();
        $token = str_repeat('a1', 16);
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock');
        $this->runningRow($pdo, $token);

        $page = $this->resultPage($this->controller($app));

        self::assertStringContainsString(self::html("This import didn't finish"), $page->getBody());
        self::assertStringContainsString('Some things may already be saved', $page->getBody());
    }

    public function testARunWithNoTokenMayStillBeRunning(): void
    {
        [$app, $pdo] = $this->app();
        $this->runningRow($pdo, '');

        $page = $this->resultPage($this->controller($app));

        self::assertStringContainsString(self::html("Luster hasn't recorded this import finishing"), $page->getBody());
        self::assertStringNotContainsString(self::html("didn't finish"), $page->getBody());
    }

    public function testARunWhoseRequestEndedBeforeSavingTheSessionIsStillFound(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $first = (int) $_SESSION['lstr_import_run']['id'];

        // The Preview again, then a run the host stopped: its row says running, its
        // lock file is there with nobody holding it, and the session never heard of it.
        $this->upload($pdo);
        $controller->preview(self::get(), self::PARAMS);
        self::assertSame(['source' => 'enthusiast', 'admin' => 7, 'after' => $first], $_SESSION['lstr_import_run_after']);
        $token = str_repeat('b2', 16);
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock');
        $saved = $_SESSION['lstr_import_run'];
        $this->runningRow($pdo, $token);
        $_SESSION['lstr_import_run'] = $saved;

        $page = $this->resultPage($controller);

        self::assertStringContainsString(self::html("This import didn't finish"), $page->getBody());
        self::assertStringNotContainsString('Your data came over.', $page->getBody(), 'never the earlier run');
    }

    /** A run the host stopped: its row says running, its lock file is free, and the session never heard of it. */
    private function killedRun(TracingPdo $pdo, string $token): int
    {
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock');
        $saved = $_SESSION['lstr_import_run'];
        $id    = $this->runningRow($pdo, $token);
        $_SESSION['lstr_import_run'] = $saved;
        return $id;
    }

    public function testARunTheHostStoppedIsFoundAfterARunWhoseReportOnlyTheSessionHas(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $pdo->failOn = '/INSERT INTO lstr_import_runs/';
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $pdo->failOn = null;
        self::assertNull($_SESSION['lstr_import_run']['id'], 'the first run has no row');
        self::assertSame(0, $_SESSION['lstr_import_run']['floor'], 'and no row was above it as it finished');

        // The Preview again, then a run the host stopped.
        $this->upload($pdo);
        $controller->preview(self::get(), self::PARAMS);
        $this->killedRun($pdo, str_repeat('c3', 16));

        $page = $this->resultPage($controller);

        self::assertStringContainsString(self::html("This import didn't finish"), $page->getBody());
        self::assertStringNotContainsString('Your data came over.', $page->getBody(), 'never the earlier run');
        self::assertStringContainsString("Outcome: didn't finish", $controller->downloadReport(self::get(), self::PARAMS)->getBody());
    }

    public function testARowFromBeforeARunWhoseReportOnlyTheSessionHasDoesntHideIt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->preview(self::get(), self::PARAMS);
        // The same admin, in another browser, after this Preview and before this run.
        (new ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 7, '', 'x');

        $pdo->failOn = '/INSERT INTO lstr_import_runs/';
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $pdo->failOn = null;

        $page = $this->resultPage($controller);
        self::assertStringContainsString('Your data came over.', $page->getBody(), "this run's own report");
        self::assertStringContainsString("Luster couldn't save this report", $page->getBody());
        self::assertStringNotContainsString('This may not be your latest import.', $page->getBody(), 'its floor places it');
    }

    /** A run whose history row and highest-row read both fail, after a Preview. */
    private function unplacedRun(ImportController $controller, TracingPdo $pdo): void
    {
        $pdo->failOn = '/INSERT INTO lstr_import_runs|SELECT MAX\(id\) FROM lstr_import_runs/';
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $pdo->failOn = null;
        self::assertNull($_SESSION['lstr_import_run']['id']);
        self::assertNull($_SESSION['lstr_import_run']['floor'], "the highest row couldn't be read");
    }

    public function testARunThatCantBePlacedKeepsItsOwnReportOverAnEarlierRow(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->preview(self::get(), self::PARAMS);
        // The same admin, in another browser, after this Preview and before this run:
        // a finished refusal.
        $refusal = new ImportReport(
            ImportReport::header('enthusiast', 'Enthusiast', 7, 'star', 'sql_file', ['Members'], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            ImportReport::REFUSED, null, 'Nothing was imported, because of the other browser.',
        );
        $repo  = new ImportRunRepo(self::runsWrap($pdo));
        $other = $repo->start('enthusiast', 7, '', $refusal->encode());
        $repo->finish($other, ImportReport::REFUSED, '', $refusal->encode());

        $this->unplacedRun($controller, $pdo);

        $page = $this->resultPage($controller)->getBody();
        self::assertStringContainsString('Your data came over.', $page, "this run's own report");
        self::assertStringNotContainsString('the other browser', $page);
        self::assertStringContainsString('This may not be your latest import.', $page);
        self::assertStringContainsString('<a href="https://luster.test/admin/import/runs/' . $other . '" class="link">number ' . $other . " in Luster's import history</a>", $page);
        $download = $controller->downloadReport(self::get(), self::PARAMS)->getBody();
        self::assertStringContainsString('Outcome: finished', $download);
        self::assertStringNotContainsString('the other browser', $download);
    }

    public function testARunThatCantBePlacedNamesARowSinceThePreviewInsteadOfShowingIt(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->preview(self::get(), self::PARAMS);

        $this->unplacedRun($controller, $pdo);
        $killed = $this->killedRun($pdo, str_repeat('d4', 16));

        $page = $this->resultPage($controller)->getBody();
        self::assertStringContainsString('Your data came over.', $page);
        self::assertStringNotContainsString(self::html("didn't finish"), $page);
        self::assertStringContainsString('/admin/import/runs/' . $killed . '" class="link">number ' . $killed . ' in Luster', $page);
    }

    public function testAnotherAdminsRunIsntPickedUp(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->preview(self::get(), self::PARAMS);
        (new ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 8, '', 'x');

        self::assertStringEndsWith('/admin/import/enthusiast/connect', (string) $this->resultPage($controller)->getRedirectUrl());
    }

    // ---- Fallbacks --------------------------------------------------------

    public function testWithoutTheMigrationTheReportIsShownFromTheSession(): void
    {
        [$app, $pdo] = $this->app(history: false);
        $controller  = $this->controller($app);

        $controller->run($this->confirmed($pdo), self::PARAMS);

        self::assertNull($_SESSION['lstr_import_run']['id']);
        self::assertSame('no_table', $_SESSION['lstr_import_run']['why']);
        self::assertSame(1, $this->rowCount($pdo, 'owned'), 'the import itself ran');
        $page = $this->resultPage($controller);
        self::assertStringContainsString('Your data came over.', $page->getBody());
        self::assertStringContainsString('Migrations 117 and 118', $page->getBody());
        self::assertStringContainsString('Outcome: finished', $controller->downloadReport(self::get(), self::PARAMS)->getBody());
    }

    public function testALostRowUpdateFallsBackToTheSession(): void
    {
        [$app, $pdo] = $this->app();
        $pdo->failOn = '/UPDATE lstr_import_runs/';
        $controller  = $this->controller($app);

        $controller->run($this->confirmed($pdo), self::PARAMS);
        $pdo->failOn = null;

        self::assertSame('running', $this->lastRow($pdo)['outcome']);
        self::assertIsString($_SESSION['lstr_import_run']['report']);
        $page = $this->resultPage($controller);
        self::assertStringContainsString('Your data came over.', $page->getBody());
        self::assertStringContainsString("Luster couldn't save this report", $page->getBody());
    }

    public function testAFailedSecondRunNeverShowsTheFirst(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        self::assertStringContainsString('Your data came over.', $this->resultPage($controller)->getBody());

        // A new upload, and this time the run fails.
        $pdo->exec('DROP TABLE IF EXISTS ' . self::PREFIX . 'owned');
        $pdo->exec('DROP TABLE IF EXISTS ' . self::PREFIX . 'category');
        $pdo->exec('DROP TABLE IF EXISTS ' . self::PREFIX . 'moon');
        $this->upload($pdo);
        $form = $this->confirmed($pdo);
        $pdo->failOn = '/^SELECT listingid FROM owned$/';
        $controller->run($form, self::PARAMS);
        $pdo->failOn = null;

        $page = $this->resultPage($controller);
        self::assertStringContainsString('The import failed', $page->getBody());
        self::assertStringNotContainsString('Your data came over.', $page->getBody());
    }

    public function testAnOldSessionsResultIsNeverShown(): void
    {
        [$app] = $this->app();
        $_SESSION['lstr_import_result'] = 'an earlier report';

        self::assertStringEndsWith('/admin/import/enthusiast/connect', (string) $this->resultPage($this->controller($app))->getRedirectUrl());
    }

    public function testImportDataForgetsTheRun(): void
    {
        [$app, $pdo] = $this->app();
        $controller  = $this->controller($app);
        $controller->run($this->confirmed($pdo), self::PARAMS);
        $controller->preview(self::get(), self::PARAMS);

        $controller->index(self::get(), []);

        self::assertArrayNotHasKey('lstr_import_run', $_SESSION);
        self::assertArrayNotHasKey('lstr_import_run_after', $_SESSION);
    }
}
