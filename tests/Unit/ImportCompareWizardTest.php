<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Import\FanaticallyComparison;
use Luster\Import\ImportKeep;
use Luster\Import\ImportKeeps;
use Luster\Import\ImportReport;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Compare with Fanatically through the real controller (Unit 7-7a1, plan design F):
 * a Fanatically site uploaded as an SQL file (its tables in Luster's own database,
 * a SQLite file), imported, its run saved, and the session's keep belonging to that
 * run. Compare reads it through that keep only, holds it while it reads, saves what it
 * found in the run's checks, and the run's pages and report show it.
 */
final class ImportCompareWizardTest extends TestCase
{
    use FanaticallyImportFixture;
    use ImportRunsFixture;

    /** Made the way the wizard makes one: lstr_tmp_, 16 hex characters, _. */
    private const PREFIX = 'lstr_tmp_0123456789abcdef_';
    private const TABLES = ['listings', 'members', 'settings'];

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog      = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_cmpwiz_log_' . bin2hex(random_bytes(6)));
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 7, 'lstr_admin_username' => 'star'];
        defined('LUSTER_BASE') || define('LUSTER_BASE', dirname(__DIR__, 2));
    }

    protected function tearDown(): void
    {
        $log = (string) ini_get('error_log');
        ini_set('error_log', (string) $this->errorLog);
        if (is_file($log)) {
            unlink($log);
        }
        $this->removeRunsFixture();
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /**
     * Moon and Sun uploaded and imported, the run saved, and the session as a finished
     * import leaves it: its keep (the upload's tables) belongs to the run.
     *
     * @return array{0: Application, 1: TracingPdo, 2: int, 3: string} the app, Luster's database, the run, the keep's handle
     */
    private function imported(string $source = 'fanatically'): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_cmpwiz_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = $this->runsDatabase();
        $this->makeOwnedTarget($pdo);
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);

        // The uploaded SQL file's tables, loaded the way the wizard loads them.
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
        $pdo->exec("INSERT INTO {$p}listings (id, title, subject, url) VALUES (1, 'Moon', 'Moon', 'https://fans.test/moon'), (2, 'Sun', 'Sun', 'https://fans.test/sun')");

        $scope  = [
            'source' => 'fanatically', 'conflict_strategy' => 'skip', 'import_listings' => '1', 'import_members' => '1',
            'fn_table_prefix' => '', 'fn_source_id' => 'test-site', '_dump_table_prefix' => $p,
        ];
        $result = $this->runImport($pdo, $pdo, $this->options($scope));
        self::assertFalse($result->hasErrors(), $result->toText());

        $header = ImportReport::header('fanatically', 'Fanatically', 7, 'star', 'sql_file', ['listings', 'members'], 'skip', 'none', [], '2026-11-29T09:00:00Z');
        $report = (new ImportReport($header, ImportReport::FINISHED, $result, '', []))->finishedAt('2026-11-29T09:01:00Z');
        $pdo->prepare("INSERT INTO lstr_import_runs (source, source_key, admin_id, started_at, finished_at, outcome, report) VALUES (:s, 'test-site', 7, '2026-11-29 09:00:00', '2026-11-29 09:01:00', 'finished', :r)")
            ->execute(['s' => $source, 'r' => $report->encode()]);
        $runId = (int) $pdo->lastInsertId();

        $keep = $this->keepsHere()->make(7, 'fanatically', 'sql_file', ['files' => [], 'prefix' => $p, 'tables' => self::TABLES], $pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        $this->keepsHere()->handOn($keep, $runId);
        $keep->release();

        // As run() leaves it: the keep, the run it belongs to and the Options that run read with.
        $_SESSION['lstr_import_keep']        = ['handle' => $keep->handle, 'source' => 'fanatically', 'run' => $runId, 'options' => $scope];
        $_SESSION['lstr_import_dump_prefix'] = $p;
        $_SESSION['lstr_import_dump_tables'] = [...self::TABLES, '_schema' => 'fanatically_1x', '_uploaded' => 1795942200];
        $_SESSION['lstr_import_scope']       = $scope;

        return [$app, $pdo, $runId, $keep->handle];
    }

    /** The controller, its "own" connection the test's database (Compare's address matching), never a server of the machine's. */
    private function controller(Application $app): ImportController
    {
        return new ImportController($app, $this->runsOn($app->getDatabase()), static fn(): \PDO => $app->getDatabase()->pdo(), keeps: $this->keepsHere());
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

    private static function checksOf(TracingPdo $pdo, int $runId): ?array
    {
        $st = $pdo->prepare('SELECT checks FROM lstr_import_runs WHERE id = :id');
        $st->execute(['id' => $runId]);
        $json = $st->fetchColumn();
        return is_string($json) ? json_decode($json, true) : null;
    }

    // ---- Compare and its card ------------------------------------------------

    public function testCompareSavesWhatItFoundAndTheRunsPageShowsIt(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        $pdo->exec("UPDATE owned SET status = 0 WHERE title = 'Sun'");
        $controller = $this->controller($app);

        $before = $controller->showRun(self::get(), ['id' => (string) $runId])->getBody();
        self::assertStringContainsString("This import hasn't been compared yet.", $before);
        self::assertMatchesRegularExpression('#<form method="POST" action="https://luster.test/admin/import/runs/' . $runId . '/compare" class="mt-md">\s*<input type="hidden" name="_csrf" value="[^"]+">\s*<input type="hidden" name="from" value="history">#', $before);

        $response = $controller->compareRun(self::post(['from' => 'history']), ['id' => (string) $runId]);

        self::assertStringEndsWith('/admin/import/runs/' . $runId, (string) $response->getRedirectUrl());
        $checks = self::checksOf($pdo, $runId);
        self::assertSame(1, $checks['format'] ?? null);
        $compare = FanaticallyComparison::fromArray($checks['compare'] ?? null);
        self::assertSame(['kind' => 'sql_file', 'where' => null, 'uploaded' => 1795942200], $compare->copy);
        self::assertSame(1, $compare->section('listings')['matched']);
        self::assertSame(1, $compare->section('listings')['counts']['unknown']);
        // Members and queued updates too (Unit 7-7a2), on the connection it was given.
        self::assertSame(FanaticallyComparison::COMPARED, $compare->section('members')['state'], $compare->section('members')['why']);
        self::assertSame(FanaticallyComparison::COMPARED, $compare->section('queued')['state'], $compare->section('queued')['why']);

        $page = $controller->showRun(self::get(), ['id' => (string) $runId])->getBody();
        self::assertStringContainsString('Compared with Fanatically. What Luster found is below.', $page);
        self::assertStringContainsString('It read the SQL file you uploaded on ', $page);
        self::assertStringContainsString('Source ID: <code>test-site</code>', $page);
        self::assertStringContainsString('1 agree; 0 to check, 1 unknown, 0 expected', $page);
        self::assertStringContainsString('Not compared yet (Luster doesn&#039;t compare this part yet)', $page);
        self::assertStringContainsString("&#039;Sun&#039; (Fanatically #2)", $page);
        self::assertStringContainsString('Compare Again', $page);
    }

    public function testFromStepFiveItGoesBackThere(): void
    {
        [$app, , $runId] = $this->imported();

        $response = $this->controller($app)->compareRun(self::post(['from' => 'wizard']), ['id' => (string) $runId]);

        self::assertStringEndsWith('/admin/import/fanatically/result', (string) $response->getRedirectUrl());
    }

    public function testTheReportDownloadAddsTheCompare(): void
    {
        [$app, , $runId] = $this->imported();
        $controller = $this->controller($app);
        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        $text = $controller->runReport(self::get(), ['id' => (string) $runId])->getBody();

        self::assertStringContainsString('Compare with Fanatically, ', $text);
        self::assertStringContainsString('Listings: 2 agree; 0 to check, 0 unknown, 0 expected', $text);
    }

    public function testCompareAgainReplacesTheLastOneAndKeepsTheRestOfTheChecks(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        $pdo->prepare('UPDATE lstr_import_runs SET checks = :c WHERE id = :id')->execute(['c' => '{"format":1,"ticks":{"forms":true}}', 'id' => $runId]);
        $controller = $this->controller($app);
        $controller->compareRun(self::post(), ['id' => (string) $runId]);
        $pdo->exec("UPDATE owned SET status = 0 WHERE title = 'Moon'");

        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        $checks = self::checksOf($pdo, $runId);
        self::assertSame(['forms' => true], $checks['ticks']);
        self::assertSame(1, FanaticallyComparison::fromArray($checks['compare'])->section('listings')['counts']['unknown'], 'the second Compare');
    }

    // ---- Only through this run's keep ----------------------------------------

    public function testItHoldsTheKeepWhileItReads(): void
    {
        [$app, $pdo, $runId, $handle] = $this->imported();

        $seen = null;
        $pdo->beforeStatement = function (string $sql) use (&$seen, $handle, $pdo): void {
            if ($seen === null && str_contains($sql, self::PREFIX . 'listings') && !str_starts_with($sql, 'SELECT 1 FROM')) {
                $seen = ['forget' => $this->keepsHere()->forget($handle, 7, $pdo), 'run' => $this->keepsHere()->takeForRun($handle, 7, 'fanatically', $pdo)];
            }
        };
        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);
        $pdo->beforeStatement = null;

        self::assertSame(['forget' => ImportKeeps::BUSY, 'run' => ImportKeeps::BUSY], $seen);
        self::assertSame(ImportKeeps::REMOVED, $this->keepsHere()->forget($handle, 7, $pdo), 'and let go of after');
    }

    public function testAKeepThatBelongsToAnotherRunIsNeverUsed(): void
    {
        [$app, $pdo, $runId, $handle] = $this->imported();
        $keep = $this->keepsHere()->takeForRun($handle, 7, 'fanatically', $pdo);
        $this->keepsHere()->handOn($keep, $runId + 1); // a later run took it on
        $keep->release();
        $controller = $this->controller($app);

        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId), 'nothing compared');
        $page = $controller->showRun(self::get(), ['id' => (string) $runId])->getBody();
        self::assertStringContainsString('The old database Luster keeps belongs to a later import now. Compare from that import&#039;s page.', $page);
        self::assertStringNotContainsString('Compare Now', $page, 'and no button for this run');
    }

    public function testWithoutTheKeepItSaysToConnectAgain(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        unset($_SESSION['lstr_import_keep']);
        $controller = $this->controller($app);

        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
        $page = $controller->showRun(self::get(), ['id' => (string) $runId])->getBody();
        self::assertStringContainsString('that time is over for this one. To compare, connect again and import again (Skip adds only what&#039;s new), then compare from that import&#039;s page.', $page);
        self::assertStringNotContainsString('Compare Now', $page);
    }

    public function testWhileARunHoldsTheKeepItWaits(): void
    {
        [$app, $pdo, $runId, $handle] = $this->imported();
        $running = $this->keepsHere()->takeForRun($handle, 7, 'fanatically', $pdo);
        self::assertInstanceOf(ImportKeep::class, $running);

        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);
        $running->release();

        self::assertNull(self::checksOf($pdo, $runId));
        self::assertStringContainsString('Luster is running this import right now', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    public function testOnlyAFanaticallyRunIsCompared(): void
    {
        [$app, $pdo, $runId] = $this->imported('enthusiast');

        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
        self::assertSame('Only a Fanatically import can be compared with Fanatically.', $_SESSION['lstr_flash_error'] ?? null);
    }

    public function testItsAPost(): void
    {
        [$app, $pdo, $runId] = $this->imported();

        $response = $this->controller($app)->compareRun(self::get(), ['id' => (string) $runId]);

        self::assertStringEndsWith('/admin/import/history', (string) $response->getRedirectUrl());
        self::assertNull(self::checksOf($pdo, $runId));
    }

    public function testAnotherSourcesWizardIsntUsed(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        $_SESSION['lstr_import_scope']['source'] = 'enthusiast';

        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
    }

    public function testACompareThatCantBeReadSaysSoAndKeepsSaying(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        $pdo->prepare('UPDATE lstr_import_runs SET checks = :c WHERE id = :id')->execute(['c' => '{"format":1,"compare":{"format":7}}', 'id' => $runId]);

        $page = $this->controller($app)->showRun(self::get(), ['id' => (string) $runId])->getBody();

        // A callout, not an alert: admin.js turns alerts into toasts that go away.
        self::assertMatchesRegularExpression('#<div class="callout callout-err">.*?<div>This Compare can&\#039;t be read\.</div></div>#s', $page);
    }

    // ---- What the run itself read with (Unit 7-7a1, round 1) --------------------

    public function testOptionsChangedSinceTheRunDontChangeWhatsCompared(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        // The Options step, saved again after the run: another Source ID and table prefix.
        $_SESSION['lstr_import_scope']['fn_source_id']    = 'other-site';
        $_SESSION['lstr_import_scope']['fn_table_prefix'] = 'other_';

        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);

        $compare = FanaticallyComparison::fromArray(self::checksOf($pdo, $runId)['compare'] ?? null);
        self::assertSame('test-site', $compare->sourceKey(), 'the run\'s own Source ID');
        self::assertSame(2, $compare->section('listings')['matched'], 'its own tables, and its own listings found');
        self::assertSame([], $compare->section('listings')['items']);
    }

    public function testWithoutTheRunsOwnOptionsNothingIsCompared(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        unset($_SESSION['lstr_import_keep']['options']); // a session from before they were kept
        $controller = $this->controller($app);

        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
        self::assertStringStartsWith('Compare reads the old database, which Luster keeps connected for 2 hours', (string) ($_SESSION['lstr_flash_error'] ?? ''), 'it says why, without trying');
        self::assertStringNotContainsString('Compare Now', $controller->showRun(self::get(), ['id' => (string) $runId])->getBody());
    }

    public function testAnotherRunsOptionsArentUsed(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        // The keep was handed to this run, but its record couldn't be saved after it, so the
        // session still has the run before's Options.
        $_SESSION['lstr_import_keep']['run'] = $runId - 1;
        $controller = $this->controller($app);

        $controller->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
        self::assertStringNotContainsString('Compare Now', $controller->showRun(self::get(), ['id' => (string) $runId])->getBody());
    }

    public function testAnotherSourceIdThanTheRunsIsntSaved(): void
    {
        [$app, $pdo, $runId] = $this->imported();
        $pdo->prepare("UPDATE lstr_import_runs SET source_key = 'older-site' WHERE id = :id")->execute(['id' => $runId]);

        $this->controller($app)->compareRun(self::post(), ['id' => (string) $runId]);

        self::assertNull(self::checksOf($pdo, $runId));
        self::assertSame(
            "Luster didn't compare: this import was for Source ID older-site, but the old database gives test-site now (its address in Fanatically may have changed), and its listings in Luster are under older-site.",
            $_SESSION['lstr_flash_error'] ?? null,
        );
    }
}
