<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Keeps a history row and a saved report for every import (lstr_import_runs). The
 import page starts a run before its importer does anything and finalizes it after
 the importer is done, whatever happened. Nothing here can refuse or stop an
 import: a row that can't be written or finalized only means the report isn't
 saved, and the result page shows the session's copy instead.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Repositories\ImportRunRepo;

final class ImportRuns
{
    /** stateOf(): the run's request still holds its lock. */
    public const STILL_RUNNING = 'busy';

    /** stateOf(): nobody holds its lock and the row still says running: it ended without finishing. */
    public const UNFINISHED = 'unfinished';

    /** stateOf(): its lock couldn't tell (no token, no file, an error). */
    public const UNKNOWN = 'unknown';

    /** How long the separate connection waits for a row or table lock, at most (seconds). */
    private const SEPARATE_LOCK_WAIT = 5;

    /**
     * @param \Closure(): Database $separateDatabase Opens a connection of its own to
     *        Luster's database, for finalizing a row while the import's connection
     *        has a save left open (tests give one on the same SQLite file)
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $lockDir,
        private readonly \Closure $separateDatabase,
    ) {}

    public static function for(Application $app): self
    {
        $config = $app->getConfig();
        return new self(
            $app->getDatabase(),
            LUSTER_BASE . '/storage/cache',
            static fn(): Database => new Database($config),
        );
    }

    /**
     * Starts a run: takes its lock first, then writes its row, marked running, with
     * $report (the header so far). The row is written and committed on Luster's own
     * connection straight away, so it's never part of the importer's work, and only
     * when no save is open there (it would join that save). Never throws.
     */
    public function start(ImportReport $report, int $adminId): ImportRun
    {
        $lock = ImportRunLock::take($this->lockDir);

        try {
            $repo = new ImportRunRepo($this->db);
            if (!$repo->ready()) {
                return new ImportRun(null, $lock, ImportRun::NO_TABLE);
            }
            if ($this->db->pdo()->inTransaction()) {
                return new ImportRun(null, $lock, ImportRun::NOT_WRITTEN);
            }
            $id = $repo->start(
                (string) $report->header['source'],
                $adminId,
                $lock?->token() ?? '',
                $report->encode(),
            );
            return new ImportRun($id, $lock);
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: the run could not be recorded: ' . $e::class . ': ' . $e->getMessage());
            return new ImportRun(null, $lock, ImportRun::NOT_WRITTEN);
        }
    }

    /**
     * Finalizes the run's row with its report and lets go of its lock, in that
     * order. When Luster's connection still has a save open (an importer couldn't
     * undo one), the row is finalized through a separate connection that only
     * updates that row, waiting a few seconds at most for a lock, so nothing of the
     * import's is read, committed or let go. Never throws.
     *
     * @return array{saved: bool, json: string, floor: ?int} whether the row now holds the
     *         report; the report's JSON either way (the session's copy when it isn't saved);
     *         and, for a run with no row, the highest run id as it finishes (highestNow()), so
     *         a row above it is a run that started later. Null for a run with a row (its id
     *         says that), or when it can't be told.
     */
    public function finish(ImportRun $run, ImportReport $report): array
    {
        try {
            $json = $report->encode();
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: the report could not be put together: ' . $e::class . ': ' . $e->getMessage());
            try {
                $json = (new ImportReport($report->header, $report->outcome, null,
                    $report->error !== '' ? $report->error : "Luster couldn't put this import's report together.",
                    $report->dispositions))->encode();
            } catch (\Throwable) {
                $json = '';
            }
        }

        $saved = false;
        try {
            if ($run->id !== null && $json !== '') {
                $saved = $this->db->pdo()->inTransaction()
                    ? $this->finishSeparately($run->id, $report->outcome, $report->sourceKey(), $json)
                    : (new ImportRunRepo($this->db))->finish($run->id, $report->outcome, $report->sourceKey(), $json);
            }
        } catch (\Throwable $e) {
            error_log('[Luster] Import history: run #' . $run->id . ' could not be finalized: ' . $e::class . ': ' . $e->getMessage());
            $saved = false;
        } finally {
            $run->lock?->release();
        }

        return ['saved' => $saved, 'json' => $json, 'floor' => $run->id === null ? $this->highestNow() : null];
    }

    /**
     * The highest run id now: 0 when there's no table (so no row at all yet), null when
     * it can't be read, or when Luster's connection still has a save left open (nothing
     * more is read on it then). Never throws.
     */
    private function highestNow(): ?int
    {
        try {
            if ($this->db->pdo()->inTransaction()) {
                return null;
            }
            $repo = new ImportRunRepo($this->db);
            return $repo->ready() ? $repo->lastId() : 0;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The row finalized through a connection of its own (see finish()). */
    private function finishSeparately(int $id, string $outcome, string $sourceKey, string $json): bool
    {
        $db = ($this->separateDatabase)();
        if (!$db->isSqlite()) {
            // Both are per session, so only this connection waits less.
            $db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = ' . self::SEPARATE_LOCK_WAIT);
            $db->pdo()->exec('SET SESSION lock_wait_timeout = ' . self::SEPARATE_LOCK_WAIT);
        }
        return (new ImportRunRepo($db))->finish($id, $outcome, $sourceKey, $json);
    }

    /**
     * A run's row and its report, for the result page and the download. A row still
     * marked running is checked against its lock (stateOf()). Throws when the row
     * can't be read; an unreadable report comes back as the error.
     *
     * @return array{row: array<string,mixed>, report: ImportReport|null, state: string, error: string}|null
     *         null when there's no such row
     */
    public function load(int $id): ?array
    {
        $repo = new ImportRunRepo($this->db);
        $row  = $repo->find($id);
        if ($row === null) {
            return null;
        }

        $state = '';
        if ($row['outcome'] === ImportReport::RUNNING) {
            [$state, $row] = $this->stateOf($row);
        }

        try {
            $report = $row['report'] !== null ? ImportReport::fromJson($row['report']) : null;
            $error  = $report === null ? ImportResult::UNREADABLE : '';
        } catch (ImportFailure $e) {
            $report = null;
            $error  = $e->getMessage();
        }

        return ['row' => $row, 'report' => $report, 'state' => $state, 'error' => $error];
    }

    /** This admin's newest run of $source with an id above $afterId (ImportRunRepo::newestSince()). */
    public function newestSince(int $adminId, string $source, int $afterId): ?int
    {
        $row = (new ImportRunRepo($this->db))->newestSince($adminId, $source, $afterId);
        return $row === null ? null : $row['id'];
    }

    /** The highest run id so far, or null when there's no table or it can't be read. */
    public function lastId(): ?int
    {
        try {
            $repo = new ImportRunRepo($this->db);
            return $repo->ready() ? $repo->lastId() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What a row still marked running means, from its lock, without waiting:
     * STILL_RUNNING only when the lock would block; with the lock got, the row is
     * read again while it's held, and one finalized meanwhile is returned as it is
     * now (state ''); still running then is UNFINISHED. Anything the lock can't
     * answer is UNKNOWN, never UNFINISHED.
     *
     * $row can be one read a moment ago (load() reads it, then asks): what counts is
     * the lock now, and the row read again under it.
     *
     * @param array<string,mixed> $row ImportRunRepo::find()'s shape
     * @return array{0: string, 1: array<string,mixed>} the state ('' once finalized) and the row
     */
    public function stateOf(array $row): array
    {
        $repo = new ImportRunRepo($this->db);
        [$answer, $again] = ImportRunLock::check($this->lockDir, (string) $row['lease'], static fn(): ?array => $repo->find((int) $row['id']));

        if ($answer === ImportRunLock::BUSY) {
            return [self::STILL_RUNNING, $row];
        }
        if (is_array($again) && $again['outcome'] !== ImportReport::RUNNING) {
            return ['', $again];
        }
        return [$answer === ImportRunLock::FREE ? self::UNFINISHED : self::UNKNOWN, is_array($again) ? $again : $row];
    }
}
