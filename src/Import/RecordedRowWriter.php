<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Saves one imported row together with its import record, and puts things back
 when that save fails, so a retry can neither add a second copy nor lose a row
 that was already in Luster.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\ImportRecordRepo;
use PDO;

/**
 * Three kinds of save, each undone its own way:
 *
 *  - new: the row is added. Undone by removing it.
 *  - overwrite: the row's columns are read first (in the same transaction), then
 *    changed. Undone by setting them back, never by deleting the row.
 *  - claim: only the record is written. The row is never touched.
 *
 * The row and its record are one transaction. A table that can't roll back
 * (MyISAM) keeps its write anyway, so after any rollback both are read back and
 * put right by hand if they need it, then read again. The outcome is what's
 * really there, never assumed:
 *
 *  - SAVED: both saved.
 *  - NOT_SAVED: it failed, and the row and record are as they were.
 *  - STOP: it failed, and something couldn't be put back or checked. 'left'
 *    says what, so the step can stop and say so.
 *  - LEFT_OPEN: the rollback left a transaction open. Nothing more may run.
 *
 * Every table it's given has an `id` primary key.
 */
final class RecordedRowWriter
{
    public const SAVED     = 'saved';
    public const NOT_SAVED = 'not_saved';
    public const STOP      = 'stop';
    public const LEFT_OPEN = 'left_open';

    public function __construct(
        private readonly PDO $target,
        private readonly ImportRecordRepo $records,
    ) {}

    /**
     * @param int|null                 $rowId   Null for a new row.
     * @param array<string,mixed>|null $columns What to write; null (or nothing) for a claim.
     * @param array{source: string, entity: string, external_id: string, placement: string, fingerprint: ?string}|null $record
     * @return array{outcome: string, id: int, error: string, left: list<string>}
     *         id is the row's ID (a new row's, or 0 when none was made).
     */
    public function save(string $table, ?int $rowId, ?array $columns, ?array $record): array
    {
        self::assertName($table);
        $columns = $columns === [] ? null : $columns;
        foreach (array_keys($columns ?? []) as $column) {
            self::assertName((string) $column);
        }
        if ($rowId === null && $columns === null) {
            throw new \LogicException('A new row needs its columns.');
        }

        $recordBefore = null;
        if ($record !== null) {
            try {
                $recordBefore = $this->records->find($record['source'], $record['entity'], $record['external_id'], $record['placement']);
            } catch (\Throwable $e) {
                return self::result(self::NOT_SAVED, $rowId ?? 0, "Luster couldn't read its import record (" . ImportError::detail($e) . ')');
            }
        }

        $id      = $rowId ?? 0;
        $before  = null;
        $touched = false;
        try {
            $this->target->beginTransaction();
            if ($rowId === null) {
                $names = array_keys($columns);
                $cols  = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $names));
                $marks = implode(', ', array_map(static fn(string $c): string => ":{$c}", $names));
                $this->run("INSERT INTO `{$table}` ({$cols}) VALUES ({$marks})", $columns);
                $id = (int) $this->target->lastInsertId();
                if ($id <= 0) {
                    throw new ImportFailure("the database didn't say which row it added");
                }
                $touched = true;
            } elseif ($columns !== null) {
                $before = $this->readRow($table, $rowId, array_keys($columns));
                if ($before === null) {
                    throw new ImportFailure("it isn't in Luster anymore");
                }
                $touched = true;
                $set     = implode(', ', array_map(static fn(string $c): string => "`{$c}` = :{$c}", array_keys($columns)));
                $this->run("UPDATE `{$table}` SET {$set} WHERE `id` = :__id", $columns + ['__id' => $rowId]);
            }
            if ($record !== null) {
                $this->records->save($record['source'], $record['entity'], $record['external_id'], $record['placement'], $id, $record['fingerprint']);
            }
            $this->target->commit();
            return self::result(self::SAVED, $id, '');
        } catch (\Throwable $e) {
            $error = ImportError::detail($e);
        }

        if (!$this->rollBack()) {
            return self::result(self::LEFT_OPEN, $id, $error);
        }

        $left = [];
        if ($touched) {
            $undo = $this->undoRow($table, $id, $before);
            if ($undo !== null) {
                $left[] = $undo;
            }
        }
        if ($record !== null) {
            $undo = $this->undoRecord($record, $recordBefore);
            if ($undo !== null) {
                $left[] = $undo;
            }
        }

        return self::result($left === [] ? self::NOT_SAVED : self::STOP, $id, $error, $left);
    }

    /**
     * Makes sure the row is back the way it was: a new one gone, an overwritten one
     * with its old values. Null when it is, otherwise what's there, in words.
     *
     * @param array<string,mixed>|null $before Null for a new row.
     */
    private function undoRow(string $table, int $id, ?array $before): ?string
    {
        $columns = $before !== null ? array_keys($before) : ['id'];
        $isBack  = static fn(?array $row): bool => $before === null ? $row === null : $row === $before;

        try {
            if ($isBack($this->readRow($table, $id, $columns))) {
                return null;
            }
        } catch (\Throwable $e) {
            return "Luster couldn't check row #{$id} afterwards (" . ImportError::detail($e) . ')';
        }

        $error = '';
        try {
            if ($before === null) {
                $this->run("DELETE FROM `{$table}` WHERE `id` = :__id", ['__id' => $id]);
            } else {
                $set = implode(', ', array_map(static fn(string $c): string => "`{$c}` = :{$c}", $columns));
                $this->run("UPDATE `{$table}` SET {$set} WHERE `id` = :__id", $before + ['__id' => $id]);
            }
        } catch (\Throwable $e) {
            $error = ' (' . ImportError::detail($e) . ')';
        }

        try {
            $now = $this->readRow($table, $id, $columns);
        } catch (\Throwable $e) {
            return "Luster couldn't check row #{$id} afterwards (" . ImportError::detail($e) . ')';
        }
        if ($isBack($now)) {
            return null;
        }
        return $before === null
            ? "Luster couldn't remove the new row again{$error}: it's still there as #{$id}"
            : "Luster couldn't put row #{$id} back the way it was{$error}: it has the new details";
    }

    /**
     * Makes sure the import record is back the way it was. Null when it is.
     *
     * @param array{source: string, entity: string, external_id: string, placement: string, fingerprint: ?string} $record
     * @param array{target_id: int, fingerprint: ?string}|null $before
     */
    private function undoRecord(array $record, ?array $before): ?string
    {
        $want   = $before === null ? null : [$before['target_id'], $before['fingerprint']];
        $readIt = function () use ($record): ?array {
            $now = $this->records->find($record['source'], $record['entity'], $record['external_id'], $record['placement']);
            return $now === null ? null : [$now['target_id'], $now['fingerprint']];
        };

        try {
            if ($readIt() === $want) {
                return null;
            }
            $this->records->restore($record['source'], $record['entity'], $record['external_id'], $record['placement'], $before);
            if ($readIt() === $want) {
                return null;
            }
        } catch (\Throwable $e) {
            return "Luster couldn't put its import record back (" . ImportError::detail($e) . ')';
        }
        return "Luster couldn't put its import record back";
    }

    /**
     * The row's columns as they are now, or null when it's not there.
     *
     * @param list<string> $columns
     * @return array<string,mixed>|null
     */
    private function readRow(string $table, int $id, array $columns): ?array
    {
        $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $stmt = $this->target->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id");
        if ($stmt === false || !$stmt->execute(['id' => $id])) {
            throw new ImportFailure("couldn't read it back");
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $params */
    private function run(string $sql, array $params): void
    {
        $stmt = $this->target->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) {
            throw new ImportFailure("the database didn't accept it");
        }
    }

    /** False when a transaction is still open afterwards. */
    private function rollBack(): bool
    {
        if ($this->target->inTransaction()) {
            try {
                $this->target->rollBack();
            } catch (\Throwable) {}
        }
        return !$this->target->inTransaction();
    }

    private static function assertName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Not a table or column name: {$name}");
        }
    }

    /**
     * @param list<string> $left
     * @return array{outcome: string, id: int, error: string, left: list<string>}
     */
    private static function result(string $outcome, int $id, string $error, array $left = []): array
    {
        return ['outcome' => $outcome, 'id' => $id, 'error' => $error, 'left' => $left];
    }
}
