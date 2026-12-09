<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Import\ImportRunLock;
use Luster\Import\ImportRuns;
use Luster\Import\TemplateCoverage;
use Luster\Repositories\ImportRunRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * The import history (Phase 7, 7-3): the list, each run's page and report, Delete,
 * and the run page's parts (plan design B): the banner by outcome, the separate
 * Data, Pictures, Templates and Old pages lines, what was picked, the listing map.
 * Through the real controller, on a SQLite file (ImportRunsFixture).
 */
final class ImportHistoryPagesTest extends TestCase
{
    use EnthusiastImportFixture;
    use ImportRunsFixture;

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
        $this->pdo = null;
        $this->removeRunsFixture();
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    /** @return array{0: ImportController, 1: TracingPdo} */
    private function controller(bool $totals = true): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_history_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => '', 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $path);
        unlink($path);

        $pdo = $this->targetDb($this->runsDatabase(true, $totals));
        $pdo->exec('CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL, action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NULL)');
        $pdo->exec("INSERT INTO lstr_admin_users (id, username) VALUES (7, 'star')");
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($app->getDatabase(), $pdo);
        $this->pdo = $pdo;

        return [new ImportController($app, $this->runsOn($app->getDatabase()), keeps: $this->keepsHere()), $pdo];
    }

    private static function get(array $query = []): Request
    {
        return new Request($query, [], ['REQUEST_METHOD' => 'GET'], [], []);
    }

    private static function post(): Request
    {
        return new Request([], ['_csrf' => 'x'], ['REQUEST_METHOD' => 'POST'], [], []);
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param list<array<string,mixed>> $rows */
    private static function aResult(array $rows = [], array $imageRows = [], ?string $stop = null, array $sourceInfo = [], array $map = [], int $mapCut = 0): ImportResult
    {
        $rows = $rows !== [] ? $rows : [['type' => 'Members', 'imported' => 3, 'skipped' => 1, 'warnings' => [], 'errors' => [], 'skipped_items' => []]];
        return new ImportResult($rows, $imageRows, 1.0, 'fanatically_1x', $stop, $sourceInfo, $map, $mapCut);
    }

    private static function report(string $outcome, ?ImportResult $result = null, string $error = '', string $source = 'fanatically'): ImportReport
    {
        $names = ['fanatically' => 'Fanatically', 'enthusiast' => 'Enthusiast', 'bellabuffs' => 'BellaBuffs', ImportRunRepo::TEMPLATES => 'Fanatically templates'];
        return (new ImportReport(
            ImportReport::header($source, $names[$source] ?? $source, 7, 'star', 'sql_file', ['Owned listings', 'Members'], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            $outcome,
            $result,
            $error,
        ))->finishedAt('2026-11-27T10:05:00Z');
    }

    /** A finished run's row, as ImportRuns would leave it. */
    private function saved(ImportReport $report, int $admin = 7): int
    {
        $repo = new ImportRunRepo(self::runsWrap($this->pdo));
        $id   = $repo->start((string) $report->header['source'], $admin, '', $report->encode());
        $repo->finish($id, $report->outcome, $report->sourceKey(), $report->encode(), ImportRuns::totalsOf($report));
        return $id;
    }

    /** A row still marked running, with a lease. */
    private function running(string $lease, string $source = 'fanatically'): int
    {
        return (new ImportRunRepo(self::runsWrap($this->pdo)))->start($source, 7, $lease, self::report(ImportReport::RUNNING)->encode());
    }

    private static function page(Response $response): string
    {
        self::assertSame(200, $response->getStatus(), (string) $response->getRedirectUrl());
        return $response->getBody();
    }

    // ---- The list ---------------------------------------------------------

    public function testTheHistoryListsEveryRunNewestFirstWithItsTotals(): void
    {
        [$controller] = $this->controller();
        $enth  = $this->saved(self::report(ImportReport::FINISHED, self::aResult(), '', 'enthusiast'));
        $probs = $this->saved(self::report(ImportReport::ERRORS, self::aResult(
            [['type' => 'Members', 'imported' => 5, 'skipped' => 2, 'warnings' => [], 'errors' => ['one', 'two'], 'skipped_items' => []]],
            [['type' => 'Images', 'copied' => 1, 'skipped' => 1, 'errors' => []]],
            null,
            ['source_key' => 'site-a'],
        )));
        $tpl = (new ImportRunRepo(self::runsWrap($this->pdo)))->record(ImportRunRepo::TEMPLATES, 7, ImportReport::FINISHED, self::report(ImportReport::FINISHED, self::aResult(), '', ImportRunRepo::TEMPLATES)->encode(), '{"format":1,"saved":[]}', ['imported' => 4, 'skipped' => 2, 'problems' => 0, 'pictures_missing' => 0]);
        $lock = ImportRunLock::take($this->runsLockDir());
        $busy = $this->running($lock->token());
        $gone = $this->saved(self::report(ImportReport::REFUSED, null, 'Nothing was imported.'), 9);

        $page = self::page($controller->history(self::get(), []));
        $lock->release();

        $positions = array_map(static fn(int $id): int|false => strpos($page, 'import/runs/' . $id . '" class="link"'), [$gone, $busy, $tpl, $probs, $enth]);
        self::assertNotContains(false, $positions, 'every run is listed');
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'newest first');
        self::assertStringContainsString('Enthusiast #' . $enth, $page);
        self::assertStringContainsString('3 imported, 1 skipped', $page);
        self::assertStringContainsString('5 imported, 2 skipped, 2 problems, 1 picture not copied', $page);
        self::assertStringContainsString('Source ID site-a', $page);
        self::assertStringContainsString('Fanatically templates #' . $tpl, $page);
        self::assertStringContainsString('4 saved, 2 not saved or left to do', $page);
        self::assertStringContainsString('Still running', $page);
        self::assertStringContainsString('Nothing imported', $page);
        self::assertStringContainsString('Finished, with problems', $page);
        self::assertStringContainsString('<td class="text-muted nowrap">star</td>', $page);
        self::assertStringContainsString('/admin/import/runs/' . $enth . '/report', $page);
        self::assertStringContainsString('action="https://luster.test/admin/import/runs/' . $enth . '/delete"', $page);
        self::assertStringNotContainsString('runs/' . $busy . '/delete', $page, 'no Delete while it still runs');
        self::assertStringContainsString('name="_csrf"', $page);
    }

    public function testTheHistoryShowsFiftyAPage(): void
    {
        [$controller] = $this->controller();
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));
        }

        $first = self::page($controller->history(self::get(), []));
        self::assertStringContainsString('Showing 1-50 of 51 imports', $first);
        self::assertStringContainsString('Fanatically #' . $ids[50] . '<', $first);
        self::assertStringNotContainsString('Fanatically #' . $ids[0] . '<', $first);
        self::assertStringContainsString('history?page=2', $first);

        $second = self::page($controller->history(self::get(['page' => '2']), []));
        self::assertStringContainsString('Showing 51-51 of 51 imports', $second);
        self::assertStringContainsString('Fanatically #' . $ids[0] . '<', $second);

        self::assertStringContainsString('Nothing on this page.', self::page($controller->history(self::get(['page' => '9']), [])));
        self::assertStringContainsString('Showing 1-50', self::page($controller->history(self::get(['page' => 'x']), [])), 'a page that isn\'t a number is the first');
    }

    public function testWithoutMigration118NoReportIsKept(): void
    {
        [$controller] = $this->controller(totals: false);

        $page = self::page($controller->history(self::get(), []));

        self::assertStringContainsString("Luster isn't keeping import reports yet.", $page);
        self::assertStringContainsString('Migrations 117 and 118', $page);
        $run = $this->runsOn(self::runsWrap($this->pdo))->start(self::report(ImportReport::RUNNING), 7);
        self::assertNull($run->id, 'a run on an install with only Migration 117 keeps its report in the session');
        $run->lock?->release();
    }

    public function testAnEmptyHistorySaysWhereImportsComeFrom(): void
    {
        [$controller] = $this->controller();

        $page = self::page($controller->history(self::get(), []));

        self::assertStringContainsString('No imports yet.', $page);
        self::assertStringContainsString('/admin/import" class="link">Import Data</a>', $page);
    }

    // ---- A run's page -----------------------------------------------------

    /** @return array<string, array{0: ImportReport, 1: list<string>}> */
    public static function outcomes(): array
    {
        $errorRow = static fn(array $errors): array => ['type' => 'Members', 'imported' => 2, 'skipped' => 0, 'warnings' => [], 'errors' => $errors, 'skipped_items' => []];
        return [
            'finished' => [self::report(ImportReport::FINISHED, self::aResult()), ['Your data came over.']],
            'errors'   => [self::report(ImportReport::ERRORS, self::aResult([$errorRow(['a', 'b'])])), ['Your data came over, with 2 problems.', 'They&#039;re listed below.']],
            'one error' => [self::report(ImportReport::ERRORS, self::aResult([$errorRow(['a'])])), ['Your data came over, with 1 problem.']],
            'stopped'  => [self::report(ImportReport::STOPPED, self::aResult([$errorRow(['Import stopped: the lock was lost.'])], [], ImportResult::STOPPED)), ['The import stopped partway.', 'What it saved before it stopped is still in Luster.']],
            'refused with a result' => [self::report(ImportReport::REFUSED, self::aResult([$errorRow(['Your Fanatically database has no listings table. Nothing was imported.'])], [], ImportResult::REFUSED)), ['Nothing was imported.', 'Your Fanatically database has no listings table. Nothing was imported.']],
            'refused before it started' => [self::report(ImportReport::REFUSED, null, "Luster couldn't connect to the old database."), ['Nothing was imported.', 'Luster couldn&#039;t connect to the old database.']],
            'failed'   => [self::report(ImportReport::FAILED, null, 'a database error (SQLSTATE 42S02)'), ['The import failed.', 'Some things may already be saved; check the report.', 'a database error (SQLSTATE 42S02)']],
        ];
    }

    /**
     * @dataProvider outcomes
     * @param list<string> $words
     */
    public function testEachOutcomeHasItsOwnBanner(ImportReport $report, array $words): void
    {
        [$controller] = $this->controller();
        $id = $this->saved($report);

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        foreach ($words as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('Move complete', $page);
        self::assertStringNotContainsString('Import Complete', $page);
        self::assertStringNotContainsString('wizard-steps', $page, 'a page from the history has no wizard steps');
        self::assertStringContainsString('/admin/import/runs/' . $id . '/report', $page);
        self::assertStringContainsString('class="btn btn-secondary">Import History</a>', $page);
    }

    public function testARunStillRunningSaysSoAndCantBeDeletedFromItsPage(): void
    {
        [$controller] = $this->controller();
        $lock = ImportRunLock::take($this->runsLockDir());
        $id   = $this->running($lock->token());

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));
        $lock->release();

        self::assertStringContainsString('This import is still running', $page);
        self::assertStringContainsString('href="https://luster.test/admin/import/runs/' . $id . '" class="btn btn-primary">Check Again', $page);
        self::assertStringNotContainsString('/delete', $page);
    }

    public function testPictureProblemsAloneDontMakeProblems(): void
    {
        [$controller] = $this->controller();
        $result = self::aResult([], [['type' => 'Images (listings)', 'copied' => 3, 'skipped' => 2, 'errors' => ['moon.png: not found'], 'missing_images' => ['Moon: moon.png', 'Sun: sun.png']]]);
        self::assertSame(ImportReport::FINISHED, ImportReport::outcomeOf($result));
        $id = $this->saved(self::report(ImportReport::outcomeOf($result), $result));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        self::assertStringContainsString('Your data came over.', $page);
        self::assertStringNotContainsString('Your data came over, with', $page);
        self::assertStringContainsString('3 imported, 1 skipped,', $page);
        self::assertStringContainsString('no problems.', $page);
        self::assertStringContainsString('3 copied, 2 not copied (listed below).', $page);
        self::assertStringContainsString("2 pictures weren't copied.", $page);
        self::assertSame(2, (int) $this->runRow($id)['pictures_missing']);
        self::assertSame(0, (int) $this->runRow($id)['problems']);
    }

    /** @return array<string, array{0: array<string,string>, 1: string}> */
    public static function versionStamps(): array
    {
        return [
            'stamped'    => [['state' => 'stamped', 'value' => '1.2.3'], 'Fanatically says its database was last upgraded by version 1.2.3'],
            'none'       => [['state' => 'none', 'value' => ''], "Fanatically's database has no version stamp (older than 1.1.16, or never upgraded)"],
            'unreadable' => [['state' => 'unreadable', 'value' => ''], "Luster couldn't read Fanatically's version stamp"],
        ];
    }

    /**
     * @dataProvider versionStamps
     * @param array<string,string> $stamp
     */
    public function testThePageSaysWhatFanaticallySaysItIs(array $stamp, string $line): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult([], [], null, [
            'source_key' => 'site-a', 'fanatically_version' => $stamp, 'parts' => ['kim' => 'present', 'wishlist' => 'absent', 'adoption' => 'unreadable'],
        ])));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        self::assertStringContainsString(self::html($line), $page);
        self::assertStringContainsString('Optional parts: found: KIM; not found: Wishlist; couldn' . self::html("'") . 't check: adoption applications', $page);
        self::assertStringContainsString('Fanatically (Source ID site-a)', $page);
        self::assertStringContainsString('Owned listings, Members', $page);
        self::assertStringContainsString('<td>Skip</td>', $page);
        self::assertStringContainsString('<td>star</td>', $page);
        self::assertStringContainsString('<td>' . self::html(\Luster\Core\Version::CURRENT) . '</td>', $page);
    }

    public function testTheListingMapSaysWhatHappenedToEachListing(): void
    {
        [$controller] = $this->controller();
        $map = [
            ['id' => 1, 'title' => '<b>Moon</b>', 'luster_id' => 11, 'outcome' => 'new', 'reason' => ''],
            ['id' => 2, 'title' => 'Sun', 'luster_id' => 12, 'outcome' => 'updated', 'reason' => ''],
            ['id' => 3, 'title' => 'Stars', 'luster_id' => 13, 'outcome' => 'kept', 'reason' => ''],
            ['id' => 4, 'title' => 'Clouds', 'luster_id' => null, 'outcome' => 'not_imported', 'reason' => 'Its address is already another listing'],
        ];
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult([], [], null, [], $map, 3)));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        self::assertStringContainsString('Each listing (7)', $page);
        self::assertStringContainsString('&lt;b&gt;Moon&lt;/b&gt;', $page);
        self::assertStringNotContainsString('<b>Moon</b>', $page);
        self::assertStringContainsString('href="https://luster.test/admin/listings/11/edit" class="link">#11</a>', $page);
        self::assertStringContainsString('<span class="badge badge-current">New</span>', $page);
        self::assertStringContainsString('<span class="badge badge-info">Updated</span>', $page);
        self::assertStringContainsString('<span class="badge badge-inactive">Kept as it was</span>', $page);
        self::assertStringContainsString('<span class="badge badge-error">Not imported</span>', $page);
        self::assertStringContainsString('Its address is already another listing', $page);
        self::assertStringContainsString("and 3 more that didn't fit in the saved report", $page);
    }

    public function testTheTemplatesLineReadsEveryTemplateImport(): void
    {
        [$controller] = $this->controller();
        $repo = new ImportRunRepo(self::runsWrap($this->pdo));
        $site = $repo->record(ImportRunRepo::TEMPLATES, 7, ImportReport::FINISHED, 'x', (new TemplateCoverage([
            ['type' => 'site', 'key' => 'listing_default_stats_template', 'scope' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'label' => 'Global Templates: Stats'],
            ['type' => 'listing', 'key' => 'stats_template', 'scope' => 11, 'label' => 'Moon: Stats'],
        ]))->toJson(), null);
        $later = $repo->record(ImportRunRepo::TEMPLATES, 7, ImportReport::FINISHED, 'x', (new TemplateCoverage([], [
            ['type' => 'listing', 'key' => 'join_form_template', 'scope' => 12, 'label' => 'Sun: Join Form'],
        ]))->toJson(), null);
        $repo->record(ImportRunRepo::TEMPLATES, 7, ImportReport::FINISHED, 'x', '{"format":1,"saved":[{"type":"listing","key":"stats_template","scope":"13","label":"damaged"}]}', null);
        $this->pdo->exec("UPDATE lstr_import_runs SET finished_at = '2026-11-20 12:00:00' WHERE id = {$site}");
        $this->pdo->exec("UPDATE lstr_import_runs SET finished_at = '2026-11-22 12:00:00' WHERE id = {$later}");
        $map = [
            ['id' => 1, 'title' => 'Moon', 'luster_id' => 11, 'outcome' => 'new', 'reason' => ''],
            ['id' => 2, 'title' => 'Sun', 'luster_id' => 12, 'outcome' => 'updated', 'reason' => ''],
            ['id' => 3, 'title' => 'Stars', 'luster_id' => 13, 'outcome' => 'kept', 'reason' => ''],
            ['id' => 4, 'title' => 'Clouds', 'luster_id' => null, 'outcome' => 'not_imported', 'reason' => 'no address'],
            // Not imported, even with a Luster ID in its entry: it isn't this import's.
            ['id' => 5, 'title' => 'Rain', 'luster_id' => 15, 'outcome' => 'not_imported', 'reason' => 'refused'],
        ];
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult([], [], null, [], $map)));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        self::assertStringContainsString('Site-wide templates: imported on 20 Nov 2026 (<a href="https://luster.test/admin/import/runs/' . $site . '" class="link">import #' . $site . '</a>)', $page);
        self::assertStringContainsString('2 of 3 listings in this import have a template import on record.', $page);
        self::assertStringContainsString('Moon (20 Nov 2026), Sun (22 Nov 2026)', $page);
        self::assertStringContainsString('Luster has no saved record of a template import for this listing (none was made, or its record was deleted):', $page);
        self::assertStringContainsString('<span class="text-muted">Stars</span>', $page, 'a damaged record never counts');
        self::assertStringNotContainsString('Clouds (', $page);
        self::assertStringNotContainsString('Stars, Rain', $page);
    }

    public function testACutListingMapNeverMakesTheTemplatesLineLookComplete(): void
    {
        [$controller] = $this->controller();
        // 400 listings with long titles: over this budget, the report keeps part of its map.
        $map = [];
        for ($i = 1; $i <= 400; $i++) {
            $map[] = ['id' => $i, 'title' => 'Café ' . $i . ' ' . str_repeat('é', 60), 'luster_id' => 1000 + $i, 'outcome' => 'new', 'reason' => ''];
        }
        $json = self::report(ImportReport::FINISHED, self::aResult([], [], null, [], $map))->encode(32 * 1024);
        $kept = ImportReport::fromJson($json)->result;
        self::assertNotNull($kept);
        self::assertGreaterThan(0, $kept->listingMapCut, 'the map was cut');
        self::assertSame(400, count($kept->listingMap) + $kept->listingMapCut, 'and counted');

        $repo = new ImportRunRepo(self::runsWrap($this->pdo));
        $id   = $repo->start('fanatically', 7, '', $json);
        $repo->finish($id, ImportReport::FINISHED, '', $json, ImportRuns::totalsOf(ImportReport::fromJson($json)));
        // Every listing the report kept has a template import on record.
        $repo->record(ImportRunRepo::TEMPLATES, 7, ImportReport::FINISHED, 'x', (new TemplateCoverage(array_map(
            static fn(array $entry): array => ['type' => 'listing', 'key' => 'stats_template', 'scope' => (int) $entry['luster_id'], 'label' => 'x'],
            $kept->listingMap,
        )))->toJson(), null);

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        $shown = count($kept->listingMap);
        self::assertStringContainsString(number_format($shown) . ' of ' . number_format($shown) . ' listings this report kept have a template import on record.', $page);
        self::assertStringNotContainsString('listings in this import have', $page);
        self::assertStringContainsString('This report was too big to keep every listing, so it left out ' . number_format($kept->listingMapCut) . ' more. Luster can' . "'" . 't say whether their templates were imported.', $page);
    }

    public function testWithNoTemplateImportTheSiteWideTemplatesHaveNoRecord(): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult([], [], null, [], [
            ['id' => 1, 'title' => 'Moon', 'luster_id' => 11, 'outcome' => 'new', 'reason' => ''],
        ])));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        self::assertStringContainsString('Site-wide templates: Luster has no saved record of a template import for them (none was made, or its record was deleted).', $page);
        self::assertStringContainsString('0 of 1 listing in this import have a template import on record.', $page);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function bridgeSources(): array
    {
        return [
            'fanatically' => ['fanatically', '<a href="https://luster.test/admin/collective/fanatically-bridges" class="link">Fanatically Bridge</a>'],
            'enthusiast'  => ['enthusiast', '<a href="https://luster.test/admin/collective" class="link">Migration &amp; Bridges</a>'],
            'bellabuffs'  => ['bellabuffs', null],
        ];
    }

    /** @dataProvider bridgeSources */
    public function testTheOldPagesLineIsThereForSourcesWithBridges(string $source, ?string $link): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult(), '', $source));

        $page = self::page($controller->showRun(self::get(), ['id' => (string) $id]));

        if ($link === null) {
            self::assertStringNotContainsString('Old pages', $page);
            self::assertStringNotContainsString('Site-wide templates', $page);
            return;
        }
        self::assertStringContainsString('<th>Old pages</th>', $page);
        self::assertStringContainsString('Not switched over yet.', $page);
        self::assertStringContainsString($link, $page);
    }

    // ---- The report, a missing run, Delete --------------------------------

    public function testTheReportDownloadsByNumber(): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));

        $download = $controller->runReport(self::get(), ['id' => (string) $id]);

        self::assertStringContainsString('Luster Import Report', $download->getBody());
        self::assertStringContainsString('Outcome: finished', $download->getBody());
        $headers = (new \ReflectionProperty(Response::class, 'headers'))->getValue($download);
        self::assertSame('attachment; filename="luster-import-report-' . $id . '.txt"', $headers['Content-Disposition'] ?? null);
    }

    /** @return array<string, array{0: string}> */
    public static function missingIds(): array
    {
        return ['a missing run' => ['999'], 'not a number' => ['abc'], 'zero' => ['0']];
    }

    /** @dataProvider missingIds */
    public function testARunThatIsntThereGoesBackToTheHistory(string $id): void
    {
        [$controller] = $this->controller();

        foreach (['showRun', 'runReport'] as $method) {
            $response = $controller->{$method}(self::get(), ['id' => $id]);
            self::assertSame('https://luster.test/admin/import/history', $response->getRedirectUrl());
            self::assertSame("Luster couldn't find this import's report.", $_SESSION['lstr_flash_error'] ?? null);
            unset($_SESSION['lstr_flash_error']);
        }
    }

    public function testDeletingAReportRemovesItsRowAndSaysSo(): void
    {
        [$controller, $pdo] = $this->controller();
        $id   = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));
        $kept = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));

        $response = $controller->deleteRun(self::post(), ['id' => (string) $id]);

        self::assertSame('https://luster.test/admin/import/history', $response->getRedirectUrl());
        self::assertNull($this->runRow($id));
        self::assertNotNull($this->runRow($kept));
        self::assertSame('Import report #' . $id . ' deleted.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('Deleted import report #' . $id . '.', $pdo->query('SELECT description FROM lstr_activity_log')->fetchColumn());
        self::assertStringContainsString('Import report #' . $id . ' deleted.', self::page($controller->history(self::get(), [])), 'the history shows it once');
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);

        $controller->deleteRun(self::post(), ['id' => (string) $id]);
        self::assertSame("That report isn't in the history any more.", $_SESSION['lstr_flash_error'] ?? null);
    }

    public function testDeleteIsOnlyAPost(): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));

        $controller->deleteRun(self::get(), ['id' => (string) $id]);

        self::assertNotNull($this->runRow($id));
    }

    public function testARunStillRunningIsNeverDeleted(): void
    {
        [$controller] = $this->controller();
        $lock = ImportRunLock::take($this->runsLockDir());
        $busy = $this->running($lock->token());

        $controller->deleteRun(self::post(), ['id' => (string) $busy]);

        self::assertNotNull($this->runRow($busy));
        self::assertSame("That import is still running. Its report can be deleted once it's done.", $_SESSION['lstr_flash_error'] ?? null);
        $lock->release();
    }

    public function testARunThatDidntFinishCanBeDeleted(): void
    {
        [$controller] = $this->controller();
        $token = str_repeat('e5', 16);
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock');
        $id = $this->running($token);

        $controller->deleteRun(self::post(), ['id' => (string) $id]);

        self::assertNull($this->runRow($id));
    }

    // ---- The wizard's own result page ---------------------------------------

    public function testTheWizardsResultPageLinksTheSavedRun(): void
    {
        [$controller] = $this->controller();
        $id = $this->saved(self::report(ImportReport::FINISHED, self::aResult()));
        $_SESSION['lstr_import_run'] = ['source' => 'fanatically', 'id' => $id, 'report' => null, 'why' => '', 'floor' => null];

        $page = self::page($controller->result(self::get(), ['source' => 'fanatically']));

        self::assertStringContainsString('wizard-steps', $page);
        self::assertStringContainsString('href="https://luster.test/admin/import/runs/' . $id . '/report"', $page);
        self::assertStringContainsString('href="https://luster.test/admin/import/history" class="btn btn-quaternary">Import History</a>', $page);
        self::assertStringNotContainsString('/delete', $page, 'Delete is on the history pages');
    }

    public function testImportDataLinksTheHistory(): void
    {
        [$controller] = $this->controller();

        self::assertStringContainsString('href="https://luster.test/admin/import/history"', self::page($controller->index(self::get(), [])));
    }
}
