<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Data access for lstr_import_records (Migration 115): which row in an old script
 became which Luster row, so importing again updates it instead of adding a copy.
*/

declare(strict_types=1);

namespace Luster\Repositories;

use Luster\Core\Database;
use Luster\Import\ImportFailure;
use PDO;
use RuntimeException;

/**
 * One record per imported row: where it came from (source, e.g. 'fanatically:<key>';
 * entity, the kind of row; external_id, its ID there; placement, for an affiliate
 * that's on several listings) and the Luster row it became (target_id).
 *
 * A record only means something while its Luster row exists, so every place that
 * deletes one of these rows does it through deleteWithRecords() (an add-on's uninstall
 * through dropWithRecords()), which forgets the rows' records along with them. Some
 * servers reuse IDs after a restart, and an old record would claim the new row. A
 * delete that fails keeps its records, or a retried import would add a second copy.
 * Queued updates are the exception: their record is the memory that a request was
 * already handled, and outlives the request on purpose.
 *
 * Works on a plain PDO so the importer (which writes through its own connection) and
 * an add-on's uninstall can use it too. Reads throw when they fail: a record that
 * couldn't be read must never look like one that isn't there.
 */
final class ImportRecordRepo
{
    public const TABLE = 'lstr_import_records';

    public const CATEGORY      = 'category';
    public const JOINED        = 'joined';
    public const WISHLIST      = 'wishlist';
    public const AFFILIATE     = 'affiliate';
    public const ADOPTION      = 'adoption';
    public const QUEUED_UPDATE = 'queued_update';

    /**
     * A Fanatically category link's slug (FanaticallyCategorySlugs): external_id is
     * the slug's SHA-256, target_id the Luster category it leads to. A category's
     * delete forgets these with its CATEGORY records.
     */
    public const CATEGORY_SLUG = 'category_slug';

    /** The Luster table each kind of row is in, for checking which rows are still there. */
    private const TABLES = [
        self::CATEGORY      => 'lstr_categories',
        self::CATEGORY_SLUG => 'lstr_categories',
        self::JOINED        => 'lstr_joined',
        self::WISHLIST      => 'lstr_wishlist',
        self::AFFILIATE     => 'lstr_affiliates',
        self::ADOPTION      => 'lstr_adoption_applications',
    ];

    /** Every column but id, for putting a record back exactly as it was. */
    private const COLUMNS = 'source, entity, external_id, placement, target_id, fingerprint, created_at, updated_at';

    private ?bool $available = null;

    public function __construct(private readonly PDO $pdo) {}

    public static function for(Database $db): self
    {
        return new self($db->pdo());
    }

    /**
     * Whether Migration 115's table is there. Remembered once known.
     *
     * @throws \PDOException for any failure but the table not being there.
     */
    public function isAvailable(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM `' . self::TABLE . '` LIMIT 0');
            if ($stmt === false || !$stmt->execute()) {
                throw new ImportFailure("Couldn't check for the import records table.");
            }
            $stmt->closeCursor();
            return $this->available = true;
        } catch (\PDOException $e) {
            if (!$this->isNoSuchTable($e)) {
                throw $e;
            }
            return $this->available = false;
        }
    }

    /**
     * One source's records of one kind, keyed "external_id|placement".
     *
     * @return array<string, array{id: int, external_id: string, placement: string, target_id: int, fingerprint: ?string}>
     */
    public function forSource(string $source, string $entity): array
    {
        $rows = $this->read(
            'SELECT id, external_id, placement, target_id, fingerprint FROM `' . self::TABLE . '`
              WHERE source = :src AND entity = :entity',
            ['src' => $source, 'entity' => $entity]
        );
        $records = [];
        foreach ($rows as $row) {
            $record = self::hydrate($row);
            $records[self::key($record['external_id'], $record['placement'])] = $record;
        }
        return $records;
    }

    /**
     * Every Luster row of one kind that a record points at, from any source.
     *
     * @return array<int, true>
     */
    public function heldTargets(string $entity): array
    {
        $held = [];
        foreach ($this->read('SELECT target_id FROM `' . self::TABLE . '` WHERE entity = :entity', ['entity' => $entity]) as $row) {
            $held[(int) $row['target_id']] = true;
        }
        return $held;
    }

    /** @return array{id: int, external_id: string, placement: string, target_id: int, fingerprint: ?string}|null */
    public function find(string $source, string $entity, string $externalId, string $placement = ''): ?array
    {
        $rows = $this->read(
            'SELECT id, external_id, placement, target_id, fingerprint FROM `' . self::TABLE . '`
              WHERE source = :src AND entity = :entity AND external_id = :eid AND placement = :placement',
            ['src' => $source, 'entity' => $entity, 'eid' => $externalId, 'placement' => $placement]
        );
        return $rows === [] ? null : self::hydrate($rows[0]);
    }

    /**
     * Writes a record: the one there is pointed at $targetId, or a new one is added.
     *
     * @throws \Throwable when it can't be written.
     */
    public function save(string $source, string $entity, string $externalId, string $placement, int $targetId, ?string $fingerprint = null): void
    {
        $key  = ['src' => $source, 'entity' => $entity, 'eid' => $externalId, 'placement' => $placement];
        $have = $this->find($source, $entity, $externalId, $placement);
        if ($have !== null) {
            $this->write(
                'UPDATE `' . self::TABLE . '` SET target_id = :target, fingerprint = :fp, updated_at = :now
                  WHERE source = :src AND entity = :entity AND external_id = :eid AND placement = :placement',
                $key + ['target' => $targetId, 'fp' => $fingerprint, 'now' => date('Y-m-d H:i:s')]
            );
            return;
        }
        $this->write(
            'INSERT INTO `' . self::TABLE . '` (source, entity, external_id, placement, target_id, fingerprint)
             VALUES (:src, :entity, :eid, :placement, :target, :fp)',
            $key + ['target' => $targetId, 'fp' => $fingerprint]
        );
    }

    /**
     * Puts one record back the way it was: removed when there was none, otherwise
     * pointed at the same row with the same fingerprint again.
     *
     * @param array{target_id: int, fingerprint: ?string}|null $before
     * @throws \Throwable when it can't be written.
     */
    public function restore(string $source, string $entity, string $externalId, string $placement, ?array $before): void
    {
        $key = ['src' => $source, 'entity' => $entity, 'eid' => $externalId, 'placement' => $placement];
        if ($before === null) {
            $this->write(
                'DELETE FROM `' . self::TABLE . '`
                  WHERE source = :src AND entity = :entity AND external_id = :eid AND placement = :placement',
                $key
            );
            return;
        }
        $this->save($source, $entity, $externalId, $placement, $before['target_id'], $before['fingerprint']);
    }

    /**
     * Deletes rows and forgets their records as one, so a record can never point at
     * a new row that's given the same ID, and a delete that fails keeps its records.
     * $delete deletes the rows; it runs in one transaction with the records' removal.
     *
     * A table that can't roll back (MyISAM) keeps what it did, so after any failure
     * the records are checked against the rows really there: a row that's still
     * there has its records back, a row that's gone has none. Then the failure goes
     * back to the caller as it was: $delete's exception, or its false.
     *
     * The transaction has to be its own, ended here: inside a caller's, a rollback
     * after this returns would bring the records back while a MyISAM row stays
     * deleted. So it refuses to start inside one, before writing anything.
     *
     * Before Migration 115 it only runs $delete.
     *
     * A row can have records of more than one kind (a category has CATEGORY and
     * CATEGORY_SLUG records), so $entity can list them all; each kind is forgotten,
     * and put back after a failure, the same way.
     *
     * @template T
     * @param string|list<string> $entity The kinds of record these rows can have.
     * @param list<int>           $ids    The rows $delete deletes.
     * @param callable(): T       $delete Throws, or returns false, when it fails.
     * @return T
     * @throws \LogicException inside another transaction, with nothing written.
     * @throws \Throwable $delete's failure, or a RuntimeException when the records
     *         couldn't be put right afterwards (or the rollback left the delete open).
     */
    public function deleteWithRecords(string|array $entity, array $ids, callable $delete): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new \LogicException(
                "Rows with import records are deleted in their own transaction, so it's known what a rollback takes back. "
                    . 'Delete them outside any other transaction.'
            );
        }
        $entities = is_array($entity) ? array_values($entity) : [$entity];
        $ids      = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === [] || !$this->isAvailable()) {
            return $delete();
        }

        $kept    = []; // entity => its records as they were
        $failure = null;
        try {
            $this->pdo->beginTransaction();
            foreach ($entities as $kind) {
                $kept[$kind] = $this->pointingAt($kind, $ids);
                $this->forgetTargets($kind, $ids);
            }
            $result = $delete();
            if ($result !== false) {
                $this->pdo->commit();
                return $result;
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }

        if ($this->pdo->inTransaction()) {
            try {
                $this->pdo->rollBack();
            } catch (\Throwable) {}
            if ($this->pdo->inTransaction()) {
                throw new RuntimeException("Deleting didn't work, and Luster couldn't finish undoing it.", 0, $failure);
            }
        }
        // Every kind is tried, even after one couldn't be put right; the first of
        // those failures is the one reported.
        $notPutBack = null;
        foreach ($kept as $kind => $records) {
            try {
                $this->putBack($kind, $records, $failure);
            } catch (\Throwable $e) {
                $notPutBack ??= $e;
            }
        }
        if ($notPutBack !== null) {
            throw $notPutBack;
        }
        if ($failure !== null) {
            throw $failure;
        }
        return false;
    }

    /**
     * For an add-on's uninstall: forgets every record of one kind, then runs $drop,
     * which drops their table. A reinstalled table starts its IDs again, and its new
     * row #1 must never look like an old import's #1.
     *
     * A table can't be dropped inside a transaction (MySQL commits whatever is open
     * first), so it refuses to start inside one, and when $drop fails the records
     * are put back by hand and checked, for every row that's still there. Then the
     * failure goes on to the caller. Before Migration 115 it only runs $drop.
     *
     * @param callable(): mixed $drop Throws, or returns false, when it fails.
     * @throws \LogicException inside another transaction, with nothing written.
     * @throws \Throwable $drop's failure, or a RuntimeException when the records
     *         couldn't be put right afterwards.
     */
    public function dropWithRecords(string $entity, callable $drop): void
    {
        if ($this->pdo->inTransaction()) {
            throw new \LogicException('A table is dropped outside any transaction: MySQL would commit the open one first.');
        }
        $dropped = static function () use ($drop): void {
            if ($drop() === false) {
                throw new RuntimeException("The database didn't drop the table.");
            }
        };
        if (!$this->isAvailable()) {
            $dropped();
            return;
        }

        $kept = $this->read('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE entity = :entity', ['entity' => $entity]);
        try {
            $this->write('DELETE FROM `' . self::TABLE . '` WHERE entity = :entity', ['entity' => $entity]);
            $dropped();
            return;
        } catch (\Throwable $e) {
            $failure = $e;
        }
        $this->putBack($entity, $kept, $failure);
        throw $failure;
    }

    /**
     * Forgets every record of one kind pointing at these rows. Only ever with the
     * rows themselves, in deleteWithRecords().
     *
     * @param list<int> $ids Already cleaned: whole numbers above 0.
     */
    private function forgetTargets(string $entity, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $this->write(
                'DELETE FROM `' . self::TABLE . "` WHERE entity = ? AND target_id IN ({$marks})",
                [$entity, ...$chunk]
            );
        }
    }

    /**
     * Every record of one kind pointing at these rows, every column.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function pointingAt(string $entity, array $ids): array
    {
        $records = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks   = implode(', ', array_fill(0, count($chunk), '?'));
            $records = [...$records, ...$this->read(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . "` WHERE entity = ? AND target_id IN ({$marks})",
                [$entity, ...$chunk]
            )];
        }
        return $records;
    }

    /**
     * After a delete or drop that failed: each record that was there is back while
     * its row is still there, and gone when its row is. Every record is tried, then
     * all of them are read again to check.
     *
     * @param list<array<string, mixed>> $kept The records as they were.
     * @throws RuntimeException when they aren't right afterwards, or can't be checked.
     */
    private function putBack(string $entity, array $kept, ?\Throwable $failure): void
    {
        if ($kept === []) {
            return;
        }
        $undone = static fn(string $why): RuntimeException => new RuntimeException(
            "Deleting didn't work, and Luster couldn't put back the import records for those rows ({$why}). "
                . "Check them before you import again: an import could add a second copy, or update the wrong row.",
            0,
            $failure
        );

        try {
            $there = $this->rowsThere($entity, array_map(static fn(array $r): int => (int) $r['target_id'], $kept));
        } catch (\Throwable $e) {
            throw $undone("it couldn't check which rows are still there: " . $e->getMessage());
        }
        foreach ($kept as $record) {
            try {
                if (!$this->isRight($entity, $record, $there)) {
                    if (isset($there[(int) $record['target_id']])) {
                        $this->write(
                            'INSERT INTO `' . self::TABLE . '` (' . self::COLUMNS . ')
                             VALUES (:src, :entity, :eid, :placement, :target, :fp, :created, :updated)',
                            self::recordKey($entity, $record) + [
                                'target'  => (int) $record['target_id'],
                                'fp'      => $record['fingerprint'],
                                'created' => $record['created_at'],
                                'updated' => $record['updated_at'],
                            ]
                        );
                    } else {
                        $this->write(
                            'DELETE FROM `' . self::TABLE . '`
                              WHERE source = :src AND entity = :entity AND external_id = :eid AND placement = :placement AND target_id = :target',
                            self::recordKey($entity, $record) + ['target' => (int) $record['target_id']]
                        );
                    }
                }
            } catch (\Throwable) {
                // Read again below, with the rest.
            }
        }

        try {
            $wrong = count(array_filter($kept, fn(array $record): bool => !$this->isRight($entity, $record, $there)));
        } catch (\Throwable $e) {
            throw $undone("it couldn't read them back: " . $e->getMessage());
        }
        if ($wrong > 0) {
            throw $undone($wrong === 1 ? '1 of them is wrong' : "{$wrong} of them are wrong");
        }
    }

    /**
     * Whether a record is as it should be: there while its row is, gone when its
     * row is (another record in its place, pointing elsewhere, is fine).
     *
     * @param array<string, mixed> $record
     * @param array<int, true>     $there
     */
    private function isRight(string $entity, array $record, array $there): bool
    {
        $now    = $this->find((string) $record['source'], $entity, (string) $record['external_id'], (string) $record['placement']);
        $target = (int) $record['target_id'];
        return isset($there[$target]) ? $now !== null : ($now === null || $now['target_id'] !== $target);
    }

    /**
     * Which of these rows are still in their Luster table. None, when the table
     * itself is gone.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private function rowsThere(string $entity, array $ids): array
    {
        $table = self::TABLES[$entity] ?? throw new \LogicException("No table for {$entity} rows.");
        $there = [];
        try {
            foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
                $marks = implode(', ', array_fill(0, count($chunk), '?'));
                foreach ($this->read("SELECT id FROM `{$table}` WHERE id IN ({$marks})", $chunk) as $row) {
                    $there[(int) $row['id']] = true;
                }
            }
        } catch (\PDOException $e) {
            if ($this->isNoSuchTable($e)) {
                return [];
            }
            throw $e;
        }
        return $there;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{src: string, entity: string, eid: string, placement: string}
     */
    private static function recordKey(string $entity, array $record): array
    {
        return [
            'src'       => (string) $record['source'],
            'entity'    => $entity,
            'eid'       => (string) $record['external_id'],
            'placement' => (string) $record['placement'],
        ];
    }

    /** The key forSource() files a record under. */
    public static function key(string $externalId, string $placement = ''): string
    {
        return $externalId . '|' . $placement;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function read(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) {
            throw new ImportFailure("Couldn't read the import records.");
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    /** @param array<string|int, mixed> $params */
    private function write(string $sql, array $params): void
    {
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) {
            throw new ImportFailure("Couldn't save the import record.");
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, external_id: string, placement: string, target_id: int, fingerprint: ?string}
     */
    private static function hydrate(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'external_id' => (string) $row['external_id'],
            'placement'   => (string) $row['placement'],
            'target_id'   => (int) $row['target_id'],
            'fingerprint' => $row['fingerprint'] !== null ? (string) $row['fingerprint'] : null,
        ];
    }

    private function isNoSuchTable(\PDOException $e): bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return str_contains($e->getMessage(), 'no such table');
        }
        $info = $e->errorInfo;
        if (is_array($info) && (($info[0] ?? null) === '42S02' || (int) ($info[1] ?? 0) === 1146)) {
            return true;
        }
        return $e->getCode() === '42S02';
    }
}
