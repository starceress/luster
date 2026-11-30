<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Import\ImportRun;
use Luster\Import\ImportRunLock;
use Luster\Import\ImportRuns;
use Luster\Import\TemplateCoverage;
use Luster\Repositories\ImportRunRepo;
use Luster\Tests\Unit\Support\ImportRunsFixture;
use PHPUnit\Framework\TestCase;

/**
 * Keeping a row and a report for every import (ImportRuns, lstr_import_runs), and the
 * run lock that tells "still running" from "didn't finish" (ImportRunLock).
 */
final class ImportRunsTest extends TestCase
{
    use ImportRunsFixture;

    protected function tearDown(): void
    {
        $this->removeRunsFixture();
    }

    private static function starting(): ImportReport
    {
        return new ImportReport(
            ImportReport::header('enthusiast', 'Enthusiast', 4, 'star', 'live', ['Members'], 'skip', 'none', [], '2026-11-27T10:00:00Z'),
            ImportReport::RUNNING,
        );
    }

    private static function finished(ImportReport $start, string $key = ''): ImportReport
    {
        $result = new ImportResult([['type' => 'Members', 'imported' => 2, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => []]],
            [], 1.0, 'enthusiast_unprefixed', null, $key !== '' ? ['source_key' => $key] : []);
        return (new ImportReport($start->header, ImportReport::FINISHED, $result))->finishedAt('2026-11-27T10:01:00Z');
    }

    // ---- The lock ---------------------------------------------------------

    public function testALockHeldByARunIsBusyAndTheCheckNeverRunsItsCallback(): void
    {
        $lock = ImportRunLock::take($this->runsLockDir());
        self::assertNotNull($lock);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $lock->token());

        $ran = false;
        [$answer] = ImportRunLock::check($this->runsLockDir(), $lock->token(), static function () use (&$ran): bool {
            return $ran = true;
        });

        self::assertSame(ImportRunLock::BUSY, $answer);
        self::assertFalse($ran);
        $lock->release();
    }

    public function testALockNobodyHoldsIsFreeAndHeldWhileTheCallbackRuns(): void
    {
        // What a run that died leaves: its file, with nobody holding it.
        $token = str_repeat('ab', 16);
        $path  = $this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock';
        touch($path);

        [$answer, $heldDuring] = ImportRunLock::check($this->runsLockDir(), $token, static function () use ($path): bool {
            $other = fopen($path, 'r');
            $got   = flock($other, LOCK_EX | LOCK_NB);
            fclose($other);
            return !$got;
        });

        self::assertSame(ImportRunLock::FREE, $answer);
        self::assertTrue($heldDuring, 'the reader held it while it looked');
        self::assertFileExists($path, 'a reader never removes it');
    }

    /** @return array<string, array{0: string}> */
    public static function unknownTokens(): array
    {
        return ['no token' => [''], 'not a token' => ['../../config/app'], 'upper case' => [str_repeat('AB', 16)]];
    }

    /** @dataProvider unknownTokens */
    public function testATokenThatIsntOneCantBeAnswered(string $token): void
    {
        [$answer, $value] = ImportRunLock::check($this->runsLockDir(), $token, static fn(): string => 'looked again');

        self::assertSame(ImportRunLock::UNKNOWN, $answer);
        self::assertSame('looked again', $value, 'the row is still read again');
    }

    public function testAReleasedLockIsGoneAndCantBeAnswered(): void
    {
        $lock = ImportRunLock::take($this->runsLockDir());
        $lock->release();
        $lock->release();

        self::assertSame([], $this->runLockFiles());
        self::assertSame(ImportRunLock::UNKNOWN, ImportRunLock::check($this->runsLockDir(), $lock->token(), static fn(): mixed => null)[0]);
    }

    public function testNoFolderMeansNoLock(): void
    {
        self::assertNull(ImportRunLock::take($this->runsLockDir() . DIRECTORY_SEPARATOR . 'missing'));
    }

    // ---- Starting and finishing a run -------------------------------------

    public function testARunTakesItsLockBeforeItsRowAndFinalizesItBeforeLettingGo(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $start = self::starting();

        $run = $runs->start($start, 4);

        self::assertNotNull($run->id);
        self::assertSame('', $run->noRow);
        $row = $this->runRow($run->id);
        self::assertSame('running', $row['outcome']);
        self::assertNull($row['finished_at']);
        self::assertSame($run->lock?->token(), $row['lease'], 'the row keeps the lock\'s token');
        self::assertSame(['import_run_' . $row['lease'] . '.lock'], $this->runLockFiles(), 'the lock came first and is held');
        self::assertSame(ImportRunLock::BUSY, ImportRunLock::check($this->runsLockDir(), $row['lease'], static fn(): mixed => null)[0]);
        self::assertSame('4', (string) $row['admin_id']);
        self::assertSame('enthusiast', ImportReport::fromJson($row['report'])->header['source'], 'the header is saved from the start');

        $done = $runs->finish($run, self::finished($start, 'abc123'));

        self::assertTrue($done['saved']);
        $row = $this->runRow($run->id);
        self::assertSame('finished', $row['outcome']);
        self::assertNotNull($row['finished_at']);
        self::assertSame('abc123', $row['source_key']);
        self::assertSame($done['json'], $row['report']);
        self::assertSame([], $this->runLockFiles(), 'let go after the row was final');
    }

    public function testARowIsFinalizedOnce(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);
        $runs->finish($run, self::finished(self::starting()));
        $before = $this->runRow($run->id);

        $again = $runs->finish(new ImportRun($run->id, null), new ImportReport(self::starting()->header, ImportReport::FAILED, null, 'later'));

        self::assertFalse($again['saved']);
        self::assertSame($before, $this->runRow($run->id));
    }

    public function testWithoutTheMigrationTheRunGoesOnAndTheReportIsntSaved(): void
    {
        $pdo  = $this->runsDatabase(withTable: false);
        $runs = $this->runsOn(self::runsWrap($pdo));

        $run  = $runs->start(self::starting(), 4);
        $done = $runs->finish($run, self::finished(self::starting()));

        self::assertNull($run->id);
        self::assertSame(ImportRun::NO_TABLE, $run->noRow);
        self::assertFalse($done['saved']);
        self::assertSame(ImportReport::FINISHED, ImportReport::fromJson($done['json'])->outcome, 'the session gets the report instead');
        self::assertSame(0, $done['floor'], 'no table, so no row can be above it');
        self::assertSame([], $this->runLockFiles());
        self::assertNull($runs->lastId());
    }

    public function testARowIsNeverWrittenIntoASaveThatsAlreadyOpen(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $pdo->beginTransaction();

        $run = $runs->start(self::starting(), 4);

        self::assertNull($run->id);
        self::assertSame(ImportRun::NOT_WRITTEN, $run->noRow);
        self::assertSame([], $pdo->statementsMatching('/INSERT INTO lstr_import_runs/'));
        $done = $runs->finish($run, self::finished(self::starting()));
        self::assertNull($done['floor'], 'nothing more is read on a connection with a save open');
        self::assertSame([], $pdo->statementsMatching('/SELECT MAX\(id\)/'));
        $pdo->rollBack();
    }

    public function testARowThatCantBeWrittenOnlyMeansNoSavedReport(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $earlier = (new ImportRunRepo(self::runsWrap($pdo)))->start('fanatically', 4, '', 'x');
        $pdo->failOn = '/INSERT INTO lstr_import_runs/';

        $run  = $runs->start(self::starting(), 4);
        $done = $runs->finish($run, self::finished(self::starting()));

        self::assertNull($run->id);
        self::assertSame(ImportRun::NOT_WRITTEN, $run->noRow);
        self::assertFalse($done['saved']);
        self::assertSame($earlier, $done['floor'], 'the highest row as it finished');
        self::assertSame([], $this->runLockFiles());
    }

    public function testAFloorThatCantBeReadIsNull(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $pdo->failOn = '/INSERT INTO lstr_import_runs|SELECT MAX\(id\)/';

        $done = $runs->finish($runs->start(self::starting(), 4), self::finished(self::starting()));

        self::assertNull($done['floor']);
    }

    public function testARunWithARowHasNoFloor(): void
    {
        $runs = $this->runsOn(self::runsWrap($this->runsDatabase()));

        self::assertNull($runs->finish($runs->start(self::starting(), 4), self::finished(self::starting()))['floor'], 'its id places it');
    }

    public function testALostUpdateFallsBackAndStillLetsGoOfTheLock(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);
        $pdo->failOn = '/UPDATE lstr_import_runs/';

        $done = $runs->finish($run, self::finished(self::starting()));

        self::assertFalse($done['saved']);
        self::assertSame(ImportReport::FINISHED, ImportReport::fromJson($done['json'])->outcome);
        self::assertSame('running', $this->runRow($run->id)['outcome']);
        self::assertSame([], $this->runLockFiles());
    }

    public function testWithASaveLeftOpenTheRowIsFinalizedThroughAConnectionOfItsOwn(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);
        // What an importer that couldn't undo a save leaves behind.
        $pdo->beginTransaction();
        $pdo->query('SELECT COUNT(*) FROM lstr_import_runs')->fetchColumn();
        $pdo->statements = [];

        $done = $runs->finish($run, self::finished(self::starting()));

        self::assertTrue($done['saved']);
        self::assertSame('finished', $this->runRow($run->id)['outcome']);
        self::assertTrue($pdo->inTransaction(), "the import's save is still open: nothing committed or undid it");
        self::assertSame([], $pdo->statements, "nothing ran on the import's connection");
        $pdo->rollBack();
    }

    public function testASeparateConnectionThatFailsLeavesTheSessionCopy(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo), static function (): Database {
            throw new \RuntimeException('Simulated: the second connection was refused');
        });
        $run = $runs->start(self::starting(), 4);
        $pdo->beginTransaction();

        $done = $runs->finish($run, self::finished(self::starting()));

        self::assertFalse($done['saved']);
        self::assertSame('running', $this->runRow($run->id)['outcome']);
        self::assertSame([], $this->runLockFiles());
        $pdo->rollBack();
    }

    // ---- Reading a run back -----------------------------------------------

    public function testARowWhoseRequestStillHoldsItsLockIsStillRunning(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);

        $loaded = $runs->load($run->id);

        self::assertSame(ImportRuns::STILL_RUNNING, $loaded['state']);
        self::assertSame(ImportReport::RUNNING, $loaded['report']->outcome);
        $run->lock->release();
    }

    public function testARowWhoseLockNobodyHoldsDidntFinish(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $token = str_repeat('cd', 16);
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $token . '.lock');
        $id = (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 4, $token, self::starting()->encode());

        $loaded = $runs->load($id);

        self::assertSame(ImportRuns::UNFINISHED, $loaded['state']);
    }

    public function testARowWithNoTokenIsNeverCalledUnfinished(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $id   = (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 4, '', self::starting()->encode());

        self::assertSame(ImportRuns::UNKNOWN, $runs->load($id)['state']);
    }

    public function testARowWhoseLockFileIsGoneIsNeverCalledUnfinished(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $id   = (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->start('enthusiast', 4, str_repeat('ef', 16), self::starting()->encode());

        self::assertSame(ImportRuns::UNKNOWN, $runs->load($id)['state']);
    }

    /**
     * A reader that read the row just before the worker finalized it. While the worker
     * still holds its lock, the reader says it's running, never that it didn't finish.
     */
    public function testAReaderJustBeforeTheWorkerLetsGoSaysStillRunning(): void
    {
        $pdo    = $this->runsDatabase();
        $runs   = $this->runsOn(self::runsWrap($pdo));
        $run    = $runs->start(self::starting(), 4);
        $stale  = (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->find($run->id);
        (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->finish($run->id, 'finished', '', self::finished(self::starting())->encode());

        [$state] = $runs->stateOf($stale);

        self::assertSame(ImportRuns::STILL_RUNNING, $state);
        $run->lock->release();
    }

    /**
     * The same reader once the worker has let go: it gets the lock, reads the row
     * again and shows how the run ended.
     */
    public function testAReaderJustAfterTheWorkerLetsGoShowsTheOutcome(): void
    {
        $pdo   = $this->runsDatabase();
        $runs  = $this->runsOn(self::runsWrap($pdo));
        $run   = $runs->start(self::starting(), 4);
        $stale = (new \Luster\Repositories\ImportRunRepo(self::runsWrap($pdo)))->find($run->id);
        $runs->finish($run, self::finished(self::starting()));

        [$state, $row] = $runs->stateOf($stale);

        self::assertSame('', $state);
        self::assertSame('finished', $row['outcome']);
    }

    public function testADamagedReportComesBackAsItsError(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);
        $runs->finish($run, self::finished(self::starting()));
        $this->runsConnection()->exec("UPDATE lstr_import_runs SET report = '{\"format\":1}' WHERE id = " . $run->id);

        $loaded = $runs->load($run->id);

        self::assertNull($loaded['report']);
        self::assertSame(ImportResult::UNREADABLE, $loaded['error']);
    }

    public function testNoSuchRunIsNull(): void
    {
        $pdo = $this->runsDatabase();

        self::assertNull($this->runsOn(self::runsWrap($pdo))->load(999));
    }

    // ---- Unit 7-3: totals, the history, Delete, template imports ------------

    public function testAFinishedRunsRowHoldsItsTotals(): void
    {
        $pdo    = $this->runsDatabase();
        $runs   = $this->runsOn(self::runsWrap($pdo));
        $result = new ImportResult(
            [
                ['type' => 'Members', 'imported' => 4, 'skipped' => 3, 'warnings' => [], 'errors' => ['a', 'b'], 'skipped_items' => [], 'cut' => ['errors' => 5]],
                ['type' => 'Codes', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => [], 'missing_images' => ['Moon: a.png'], 'cut' => ['missing_images' => 2]],
            ],
            [['type' => 'Images', 'copied' => 6, 'skipped' => 4, 'errors' => ['x']]],
            1.0,
            'x',
        );
        $run = $runs->start(self::starting(), 4);

        $runs->finish($run, (new ImportReport(self::starting()->header, ImportReport::ERRORS, $result))->finishedAt('2026-11-27T10:01:00Z'));

        $row = $this->runRow((int) $run->id);
        self::assertSame(['imported' => 5, 'skipped' => 3, 'problems' => 7, 'pictures_missing' => 7], [
            'imported' => (int) $row['imported'], 'skipped' => (int) $row['skipped'], 'problems' => (int) $row['problems'], 'pictures_missing' => (int) $row['pictures_missing'],
        ], 'cut errors and cut pictures still count; picture errors are never problems');
    }

    public function testARunWithNoResultHasNoTotals(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $run  = $runs->start(self::starting(), 4);

        $runs->finish($run, new ImportReport(self::starting()->header, ImportReport::FAILED, null, 'an unexpected error'));

        $row = $this->runRow((int) $run->id);
        self::assertNull($row['imported']);
        self::assertNull($row['pictures_missing']);
        self::assertNull((new ImportRunRepo(self::runsWrap($pdo)))->find((int) $run->id)['totals']);
    }

    public function testWithMigration117AloneNoReportIsKeptButItsRowsStillCount(): void
    {
        $pdo = $this->runsDatabase(true, false);
        $pdo->exec("INSERT INTO lstr_import_runs (source, started_at, outcome) VALUES ('enthusiast', '2026-11-27 10:00:00', 'finished')");
        $runs = $this->runsOn(self::runsWrap($pdo));

        self::assertFalse((new ImportRunRepo(self::runsWrap($pdo)))->ready());
        $run = $runs->start(self::starting(), 4);
        self::assertNull($run->id);
        self::assertSame(ImportRun::NO_TABLE, $run->noRow);
        self::assertSame(1, $runs->finish($run, self::finished(self::starting()))['floor'], 'the rows already there place this run');
        self::assertSame(1, $runs->lastId());
        self::assertNull($runs->history(1, 50));
    }

    public function testTheHistoryTellsARunningRowsState(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $repo = new ImportRunRepo(self::runsWrap($pdo));
        $lock = ImportRunLock::take($this->runsLockDir());
        $busy = $repo->start('enthusiast', 4, $lock->token(), 'x');
        $dead = str_repeat('cd', 16);
        touch($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_' . $dead . '.lock');
        $died = $repo->start('enthusiast', 4, $dead, 'x');
        $none = $repo->start('enthusiast', 4, '', 'x');
        $done = $repo->start('enthusiast', 4, '', 'x');
        $repo->finish($done, ImportReport::FINISHED, '', 'x', ['imported' => 1, 'skipped' => 2, 'problems' => 0, 'pictures_missing' => 0]);

        $history = $runs->history(1, 50);
        $lock->release();

        self::assertSame(4, $history['total']);
        $states = array_column($history['rows'], 'state', 'id');
        self::assertSame([$done => '', $none => ImportRuns::UNKNOWN, $died => ImportRuns::UNFINISHED, $busy => ImportRuns::STILL_RUNNING], $states);
        self::assertSame([$done, $none, $died, $busy], array_column($history['rows'], 'id'), 'newest first');
        self::assertSame(['imported' => 1, 'skipped' => 2, 'problems' => 0, 'pictures_missing' => 0], $history['rows'][0]['totals']);
        self::assertNull($history['rows'][0]['report'], 'a list never reads the reports');
        $listed = $pdo->statementsMatching('/LEFT JOIN lstr_admin_users/');
        self::assertCount(1, $listed);
        self::assertStringNotContainsString('report', $listed[0], 'not even in its query (a running row is read again under its lock, with only its starting header)');
    }

    public function testDeleteNeverTakesARunThatsStillRunning(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $repo = new ImportRunRepo(self::runsWrap($pdo));
        $lock = ImportRunLock::take($this->runsLockDir());
        $busy = $repo->start('enthusiast', 4, $lock->token(), 'x');
        $none = $repo->start('enthusiast', 4, '', 'x');

        self::assertSame(ImportRuns::STILL_RUNNING, $runs->delete($busy));
        self::assertNotNull($this->runRow($busy));
        self::assertSame(ImportRuns::DELETED, $runs->delete($none), 'one that may still be running only loses its row');
        self::assertSame(ImportRuns::GONE, $runs->delete($none));
        $lock->release();
        self::assertSame(ImportRuns::DELETED, $runs->delete($busy));
    }

    public function testATemplateImportsRowIsWrittenOnceAlreadyFinished(): void
    {
        $pdo      = $this->runsDatabase();
        $runs     = $this->runsOn(self::runsWrap($pdo));
        $coverage = new TemplateCoverage([['type' => 'listing', 'key' => 'stats_template', 'scope' => 5, 'label' => 'Moon: Stats']]);
        $report   = self::finished(self::starting());

        $id = $runs->recordTemplateImport($report, $coverage, 4);

        $row = $this->runRow((int) $id);
        self::assertSame(ImportRunRepo::TEMPLATES, $row['source']);
        self::assertSame(ImportReport::FINISHED, $row['outcome']);
        self::assertNotNull($row['finished_at']);
        self::assertSame('', $row['lease']);
        self::assertSame(2, (int) $row['imported']);
        self::assertSame($coverage->toJson(), $row['coverage']);
        $read = $runs->templateCoverage();
        self::assertCount(1, $read);
        self::assertSame($coverage->saved, $read[0]['coverage']->saved);
    }

    public function testATemplateImportsRowIsNeverWrittenIntoAnOpenSaveOrWithoutTheTable(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $pdo->beginTransaction();
        self::assertNull($runs->recordTemplateImport(self::finished(self::starting()), new TemplateCoverage([]), 4));
        self::assertSame([], $pdo->statementsMatching('/INSERT INTO lstr_import_runs/'));
        $pdo->rollBack();

        $none = $this->runsOn(self::runsWrap($this->runsDatabase(withTable: false)));
        self::assertNull($none->recordTemplateImport(self::finished(self::starting()), new TemplateCoverage([]), 4));
        self::assertSame([], $none->templateCoverage());
    }

    public function testDamagedCoverageNeverCounts(): void
    {
        $pdo  = $this->runsDatabase();
        $runs = $this->runsOn(self::runsWrap($pdo));
        $repo = new ImportRunRepo(self::runsWrap($pdo));
        $repo->record(ImportRunRepo::TEMPLATES, 4, ImportReport::FINISHED, 'x', '{"format":1,"saved":[{"type":"listing"}]}', null);
        $good = $repo->record(ImportRunRepo::TEMPLATES, 4, ImportReport::FINISHED, 'x', '{"format":1,"saved":[]}', null);
        $repo->record('enthusiast', 4, ImportReport::FINISHED, 'x', '{"format":1,"saved":[]}', null);

        self::assertSame([$good], array_column($runs->templateCoverage(), 'id'));
    }
}
