<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 lstr_import_runs (Migration 117): one row per import, written when it starts and
 finalized when it ends, holding its saved report (Import\ImportReport, as JSON)
 and its totals (Migration 118). A template import's row is written once, already
 finished, with its coverage. Every method throws on a failed read or write:
 Import\ImportRuns decides what a failure means (no saved report, never a refused
 import).
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Database;

final class ImportRunRepo
{
    public const TABLE = 'lstr_import_runs';

    /** The source of a template import's row (ImportController::templateApply()). */
    public const TEMPLATES = 'fanatically-templates';

    /** A run's totals (Migration 118): NULL while it runs, or when it gave back no result. */
    public const TOTALS = ['imported', 'skipped', 'problems', 'pictures_missing'];

    /** What a list of runs reads: never a report, coverage or checks. */
    private const LISTED = 'r.id, r.source, r.source_key, r.admin_id, r.started_at, r.finished_at, r.outcome,
                            r.imported, r.skipped, r.problems, r.pictures_missing, r.lease';

    public function __construct(private readonly Database $db) {}

    /**
     * Whether reports can be kept: Migration 117's table, with Migration 118's totals.
     * Throws when that can't be told.
     */
    public function ready(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return false;
        }
        if ($this->db->isSqlite()) {
            $stmt  = $this->db->pdo()->query('PRAGMA table_info(lstr_import_runs)');
            $names = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'name');
        } else {
            $stmt = $this->db->prepare(
                'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
            );
            $stmt->execute(['table' => self::TABLE]);
            $names = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        }
        $stmt->closeCursor();

        return array_diff(self::TOTALS, array_map('strval', $names)) === [];
    }

    /**
     * Writes a new row for a run that's starting, marked running, and gives its id.
     * $lease is the run lock's token ('' when there's no lock).
     */
    public function start(string $source, int $adminId, string $lease, string $report): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lstr_import_runs (source, source_key, admin_id, started_at, outcome, report, lease)
             VALUES (:source, \'\', :admin, NOW(), \'running\', :report, :lease)'
        );
        $stmt->execute(['source' => $source, 'admin' => $adminId, 'report' => $report, 'lease' => $lease]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Finalizes a running row: its outcome, the Source ID it ran under, its report and
     * its totals (null for a run with no result). True only when exactly that row
     * changed; a row already finalized is left as it is.
     *
     * @param array{imported:int,skipped:int,problems:int,pictures_missing:int}|null $totals
     */
    public function finish(int $id, string $outcome, string $sourceKey, string $report, ?array $totals = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_import_runs
                SET outcome = :outcome, finished_at = NOW(), source_key = :source_key, report = :report,
                    imported = :imported, skipped = :skipped, problems = :problems, pictures_missing = :pictures_missing
              WHERE id = :id AND finished_at IS NULL'
        );
        $stmt->execute(['outcome' => $outcome, 'source_key' => $sourceKey, 'report' => $report, 'id' => $id] + self::totalParams($totals));
        return $stmt->rowCount() === 1;
    }

    /**
     * A row written once, already finished: a template import's, with its coverage
     * (every destination it saved). Gives its id.
     *
     * @param array{imported:int,skipped:int,problems:int,pictures_missing:int}|null $totals
     */
    public function record(string $source, int $adminId, string $outcome, string $report, string $coverage, ?array $totals): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lstr_import_runs
                    (source, source_key, admin_id, started_at, finished_at, outcome, report, coverage, lease,
                     imported, skipped, problems, pictures_missing)
             VALUES (:source, \'\', :admin, NOW(), NOW(), :outcome, :report, :coverage, \'\',
                     :imported, :skipped, :problems, :pictures_missing)'
        );
        $stmt->execute(['source' => $source, 'admin' => $adminId, 'outcome' => $outcome, 'report' => $report, 'coverage' => $coverage]
            + self::totalParams($totals));
        return (int) $this->db->lastInsertId();
    }

    /**
     * One row, or null when there's none.
     *
     * @return array<string,mixed>|null typed()'s shape
     */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, source, source_key, admin_id, started_at, finished_at, outcome, report, lease,
                    imported, skipped, problems, pictures_missing
               FROM lstr_import_runs WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return is_array($row) ? self::typed($row) : null;
    }

    /** The highest id so far, 0 for none. */
    public function lastId(): int
    {
        $stmt = $this->db->prepare('SELECT MAX(id) FROM lstr_import_runs');
        $stmt->execute();
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (int) $id;
    }

    /**
     * This admin's newest run of $source with an id above $afterId, or null: the run a
     * request started after the Preview was shown, when that request ended before it
     * could save which run it was (see ImportController::currentRun()).
     *
     * @return array<string,mixed>|null find()'s shape
     */
    public function newestSince(int $adminId, string $source, int $afterId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM lstr_import_runs
              WHERE admin_id = :admin AND source = :source AND id > :after
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['admin' => $adminId, 'source' => $source, 'after' => $afterId]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id === false ? null : $this->find((int) $id);
    }

    /**
     * One page of runs, newest first, with who ran them (their username now, '' when
     * the account is gone). Never their reports.
     *
     * @return list<array<string,mixed>> typed()'s shape with report null, plus 'username'
     */
    public function page(int $limit, int $offset): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::LISTED . ', u.username
               FROM lstr_import_runs r
          LEFT JOIN lstr_admin_users u ON u.id = r.admin_id
           ORDER BY r.id DESC
              LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = self::typed($row + ['report' => null]) + ['username' => (string) ($row['username'] ?? '')];
        }
        return $rows;
    }

    /** How many runs there are. */
    public function count(): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM lstr_import_runs');
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    /** Deletes a run's row, report and all. True only when that row was there. */
    /**
     * A run's checks (Compare's results, the checklist's ticks): its JSON, null when it
     * has none yet, or false when there's no such run.
     */
    public function checks(int $id): string|false|null
    {
        $stmt = $this->db->prepare('SELECT checks FROM lstr_import_runs WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return false;
        }
        return $row['checks'] === null ? null : (string) $row['checks'];
    }

    /** Saves a run's checks JSON. Whether its row was there to take them. */
    public function saveChecks(int $id, string $checks): bool
    {
        $stmt = $this->db->prepare('UPDATE lstr_import_runs SET checks = :checks WHERE id = :id');
        $stmt->execute(['checks' => $checks, 'id' => $id]);
        if ($stmt->rowCount() === 1) {
            return true;
        }
        // MySQL counts an update that changed nothing as 0 rows: the same checks again.
        return $this->checks($id) === $checks;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM lstr_import_runs WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Every finished template import's coverage, oldest first: what each one saved.
     *
     * @return list<array{id:int,finished_at:string|null,coverage:string}>
     */
    public function templateCoverage(): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, finished_at, coverage FROM lstr_import_runs
              WHERE source = :source AND outcome = :outcome AND coverage IS NOT NULL
           ORDER BY id'
        );
        $stmt->execute(['source' => self::TEMPLATES, 'outcome' => 'finished']);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id'          => (int) $row['id'],
                'finished_at' => $row['finished_at'] === null ? null : (string) $row['finished_at'],
                'coverage'    => (string) $row['coverage'],
            ];
        }
        return $rows;
    }

    /**
     * @param array{imported:int,skipped:int,problems:int,pictures_missing:int}|null $totals
     * @return array<string, int|null>
     */
    private static function totalParams(?array $totals): array
    {
        $params = [];
        foreach (self::TOTALS as $name) {
            $params[$name] = $totals === null ? null : (int) $totals[$name];
        }
        return $params;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,source:string,source_key:string,admin_id:int,started_at:string,finished_at:string|null,outcome:string,report:string|null,lease:string,totals:array{imported:int,skipped:int,problems:int,pictures_missing:int}|null}
     *         totals null while it runs, or for a run with no result
     */
    private static function typed(array $row): array
    {
        $totals = [];
        foreach (self::TOTALS as $name) {
            $totals[$name] = isset($row[$name]) ? (int) $row[$name] : null;
        }

        return [
            'id'          => (int) $row['id'],
            'source'      => (string) $row['source'],
            'source_key'  => (string) $row['source_key'],
            'admin_id'    => (int) $row['admin_id'],
            'started_at'  => (string) $row['started_at'],
            'finished_at' => $row['finished_at'] === null ? null : (string) $row['finished_at'],
            'outcome'     => (string) $row['outcome'],
            'report'      => $row['report'] === null ? null : (string) $row['report'],
            'lease'       => (string) ($row['lease'] ?? ''),
            'totals'      => in_array(null, $totals, true) ? null : $totals,
        ];
    }
}
