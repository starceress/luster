<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 lstr_import_runs (Migration 117): one row per import, written when it starts and
 finalized when it ends, holding its saved report (Import\ImportReport, as JSON).
 Every method throws on a failed read or write: Import\ImportRuns decides what a
 failure means (no saved report, never a refused import).
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Database;

final class ImportRunRepo
{
    public const TABLE = 'lstr_import_runs';

    public function __construct(private readonly Database $db) {}

    /** Whether Migration 117 has made the table. Throws when that can't be told (Database::tableExists()). */
    public function ready(): bool
    {
        return $this->db->tableExists(self::TABLE);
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
     * Finalizes a running row: its outcome, the Source ID it ran under and its report.
     * True only when exactly that row changed; a row already finalized is left as it is.
     */
    public function finish(int $id, string $outcome, string $sourceKey, string $report): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lstr_import_runs
                SET outcome = :outcome, finished_at = NOW(), source_key = :source_key, report = :report
              WHERE id = :id AND finished_at IS NULL'
        );
        $stmt->execute(['outcome' => $outcome, 'source_key' => $sourceKey, 'report' => $report, 'id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /**
     * One row, or null when there's none.
     *
     * @return array{id:int,source:string,source_key:string,admin_id:int,started_at:string,finished_at:string|null,outcome:string,report:string|null,lease:string}|null
     */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, source, source_key, admin_id, started_at, finished_at, outcome, report, lease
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
     * @param array<string,mixed> $row
     * @return array{id:int,source:string,source_key:string,admin_id:int,started_at:string,finished_at:string|null,outcome:string,report:string|null,lease:string}
     */
    private static function typed(array $row): array
    {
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
        ];
    }
}
