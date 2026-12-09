<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Builds a backup ZIP of Luster application files and a SQL dump of all lstr_*,
 listing-registry, and per-listing member tables. Supports three profiles:
   'rollback' — excludes public/uploads/, includes vendor/ (correct for
                update-rollback snapshots: UpdateApplier now deletes/rewrites
                vendor/ as part of applying an update, so a rollback backup
                has to be able to restore it without requiring Composer)
   'complete'  — includes public/uploads/, excludes vendor/ (suitable for a
                general full site backup/migration, where vendor/ is assumed
                restorable via `composer install` against the included
                composer.json/composer.lock instead)
   'database'  — the SQL dump and the notes file only, no files (what an import
                that can't replace or delete a file needs before it runs)
 Extracted from UpdateApplier so both the updater and the on-demand backup action
 can call it independently.
*/

declare(strict_types=1);

namespace Luster\Core;

use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\ExpectedFailure;
use PDO;
use ZipArchive;

/**
 * Creates backup ZIPs of Luster files and database tables.
 *
 * The database is read on one connection of its own, inside one snapshot (REPEATABLE
 * READ, then START TRANSACTION WITH CONSISTENT SNAPSHOT), so every InnoDB table is
 * read as it was at one moment: a row saved to two tables while the backup runs is in
 * both or neither. MyISAM tables (installs that began on Enthusiast) can't be read
 * that way, so a backup of those is only exact while nothing else is changing.
 *
 * Nothing is held in memory: the connection reads one row at a time (unbuffered on
 * MySQL), and the SQL is written to a temporary file as it goes, every write checked.
 * Then the ZIP is opened again and its SQL file read to the end: its size, its CRC and
 * its closing line ("-- End of Luster backup: N tables") have to be what was written,
 * or the backup is refused. Any failure deletes the temporary SQL and the ZIP, so no
 * backup is handed over that isn't whole.
 *
 * Left out on purpose: the import wizard's staging tables (lstr_tmp_<16 hex>_*, an
 * uploaded SQL file's rows, old password hashes included), which restoring would bring
 * back.
 *
 * Every backup that checks out is noted in BackupRecord (when, which kind, how big),
 * whoever asked for it (Settings, the updater, the import wizard), so the import
 * wizard knows whether one counts before Run.
 */
final class BackupService
{
    public const PROFILES = ['rollback', 'complete', 'database'];

    /** Where the SQL dump is in the ZIP. */
    public const SQL_ENTRY = 'database/luster_database.sql';

    /** The dump's last line, with how many tables it holds. */
    private const END_LINE = '-- End of Luster backup: %d tables';

    /** The import wizard's staging tables (ImportController's own clean-up pattern). */
    private const STAGING_TABLE = '/^lstr_tmp_[0-9a-f]{16}_[a-zA-Z0-9_]+$/';

    private const BACKUP_PATHS = [
        'src',
        'templates',
        'bootstrap.php',
        'composer.json',
        'composer.lock',
        'config/app.php',
        'config/routes.php',
        'public',
    ];

    /**
     * @param (\Closure(): PDO)|null                  $exportConnection The connection the dump is read on; a new
     *                                                                  one to the same database when null. Tests give one.
     * @param (\Closure(resource, string): int|false)|null $write       Writes one piece of the dump (fwrite() when null). Tests only.
     * @param (\Closure(string): void)|null           $afterFilesAdded  Called with the temporary SQL file's path once the
     *                                                                  files are in the ZIP, before the database goes in.
     *                                                                  Tests only.
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $basePath,
        private readonly string $enthTablePrefix = '',
        private readonly ?\Closure $exportConnection = null,
        private readonly ?\Closure $write = null,
        private readonly ?\Closure $afterFilesAdded = null,
    ) {
        if ($enthTablePrefix !== '' && !preg_match('/^[a-zA-Z0-9_]+$/', $enthTablePrefix)) {
            throw new \InvalidArgumentException(
                "Invalid enth_table_prefix '{$enthTablePrefix}': only [a-zA-Z0-9_] allowed."
            );
        }
    }

    /**
     * Creates a backup ZIP in storage/cache, checks it, and returns its path and filename.
     *
     * @param  string $profile 'rollback', 'complete' or 'database' (see the top of this file)
     * @return array{path:string,filename:string}
     * @throws BackupFailed when the backup can't be made whole; nothing is left behind
     */
    public function createZip(string $profile = 'rollback'): array
    {
        if (!in_array($profile, self::PROFILES, true)) {
            throw new \InvalidArgumentException("Unknown backup profile '{$profile}'.");
        }
        if (!class_exists(ZipArchive::class)) {
            throw new BackupFailed('The PHP zip extension is required to create backups.');
        }

        $cacheDir = $this->cacheDir();
        $stamp    = date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $filename = 'luster_backup_' . $stamp . '.zip';
        $path     = $cacheDir . DIRECTORY_SEPARATOR . $filename;
        $sqlPath  = $cacheDir . DIRECTORY_SEPARATOR . 'luster_backup_' . $stamp . '.sql';

        // An open ZipArchive writes its archive when it's closed, or when it's thrown
        // away, so after a failure it's emptied and closed first (an archive with
        // nothing in it isn't written), and only then is the file deleted.
        $zip     = new ZipArchive();
        $zipOpen = false;
        try {
            // The database first, so a dump that fails never leaves a ZIP behind.
            $written = $this->writeDump($sqlPath);

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new BackupFailed('Could not create backup ZIP.');
            }
            $zipOpen = true;

            $includeFiles   = $profile !== 'database';
            $includeUploads = $profile === 'complete';
            $includeVendor  = $profile === 'rollback';

            $registry = $this->registryTable();
            $zip->addFromString(
                'BACKUP-NOTES.txt',
                "Luster backup created " . date('c') . "\n\n"
                . "Profile: {$profile}\n"
                . ($includeFiles
                    ? "This backup contains Luster application files, lstr_* database tables,\n"
                      . "the listing registry ({$registry}), and all per-listing member tables.\n"
                    : "This backup contains the database only (no files): lstr_* tables,\n"
                      . "the listing registry ({$registry}), and all per-listing member tables.\n")
                . ($includeVendor ? "vendor/ is included so this backup can restore a working install without requiring Composer.\n" : '')
                . "The SQL ends with \"" . sprintf(self::END_LINE, $written['tables']) . "\"; a file that doesn't isn't whole.\n"
            );

            if ($includeFiles) {
                foreach (self::BACKUP_PATHS as $rel) {
                    $full = $this->path($rel);
                    if (is_file($full)) {
                        $zip->addFile($full, 'files/' . $this->zipPath($rel));
                    } elseif (is_dir($full)) {
                        $this->addDirectoryToZip($zip, $full, 'files/' . $this->zipPath($rel), $includeUploads, $includeVendor);
                    }
                }
                if ($includeVendor) {
                    $vendorFull = $this->path('vendor');
                    if (is_dir($vendorFull)) {
                        $this->addDirectoryToZip($zip, $vendorFull, 'files/vendor', $includeUploads, $includeVendor);
                    }
                }
            }

            if ($this->afterFilesAdded !== null) {
                ($this->afterFilesAdded)($sqlPath);
            }
            if (!$zip->addFile($sqlPath, self::SQL_ENTRY)) {
                throw new BackupFailed("Luster couldn't add the database to the backup ZIP.");
            }
            // ZipArchive writes the archive here, reading the files added above. Closed
            // either way: a close that fails discards the archive.
            $zipOpen = false;
            if (!$zip->close()) {
                throw new BackupFailed("Luster couldn't finish writing the backup ZIP (the disk may be full).");
            }

            $this->checkZip($path, $written);
        } catch (\Throwable $e) {
            if ($zipOpen) {
                $zip->unchangeAll();
                $zip->close();
            }
            self::remove($path);
            self::remove($sqlPath);
            throw $e;
        }
        self::remove($sqlPath);

        // It checked out. A note that can't be saved never stops the backup.
        (new BackupRecord(new SiteSettingsRepo($this->db)))->note($profile, $path, time());

        return ['path' => $path, 'filename' => $filename];
    }

    /**
     * The tables a backup holds that its snapshot can't read at one moment: those that
     * aren't InnoDB (MyISAM, on installs that began on Enthusiast). The Preview's backup
     * card asks for the backup to be made while nothing else is changing when there are
     * any. Null when Luster can't tell.
     *
     * @return list<string>|null
     */
    public function tablesOutsideTheSnapshot(): ?array
    {
        try {
            $pdo = $this->db->pdo();
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                return []; // one file, read in one transaction
            }
            $inBackup = $this->lusterTableNames($pdo);
            $stmt     = $pdo->query('SELECT TABLE_NAME, ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()');
            if ($stmt === false) {
                return null;
            }
            $rows = $stmt->fetchAll(PDO::FETCH_NUM);
            $stmt->closeCursor();
        } catch (\Throwable) {
            return null;
        }
        $outside = [];
        foreach ($rows as [$table, $engine]) {
            // A view has no engine and no rows of its own.
            if ($engine !== null && strcasecmp((string) $engine, 'InnoDB') !== 0 && in_array((string) $table, $inBackup, true)) {
                $outside[] = (string) $table;
            }
        }
        sort($outside);
        return $outside;
    }

    private function addDirectoryToZip(ZipArchive $zip, string $dir, string $zipPrefix, bool $includeUploads, bool $includeVendor): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $full   = $item->getPathname();
            $rel    = $this->normalizeRelative(substr($full, strlen($dir) + 1));
            $zipRel = $this->normalizeRelative($zipPrefix . '/' . $rel);

            if ($this->shouldSkipPath($zipRel, $includeUploads, $includeVendor)) {
                continue;
            }

            $zipPath = $this->zipPath($zipRel);
            if ($item->isDir()) {
                $zip->addEmptyDir($zipPath);
            } elseif ($item->isFile()) {
                $zip->addFile($full, $zipPath);
            }
        }
    }

    /** Returns true when a path should be excluded from the ZIP. */
    private function shouldSkipPath(string $rel, bool $includeUploads, bool $includeVendor = false): bool
    {
        $rel = $this->normalizeRelative(preg_replace('#^files/#', '', $rel) ?? $rel);
        if (str_starts_with($rel, 'storage/')) {
            return true;
        }
        if (!$includeVendor && str_starts_with($rel, 'vendor/')) {
            return true;
        }
        return !$includeUploads && str_starts_with($rel, 'public/uploads/');
    }

    /**
     * Writes the SQL dump of all lstr_* tables (but the staging ones), the listing
     * registry and the per-listing member tables to $sqlPath, reading them on one
     * connection inside one snapshot (see the class docblock), one row at a time.
     *
     * @return array{bytes: int, crc: string, tables: int} what was written: its size, its
     *         CRC-32 (hex, as hash('crc32b') gives it) and how many tables it holds
     * @throws BackupFailed when anything can't be read or written
     */
    private function writeDump(string $sqlPath): array
    {
        $handle = fopen($sqlPath, 'xb');
        if ($handle === false) {
            throw new BackupFailed("Luster couldn't start writing the database backup in storage/cache.");
        }
        $hash   = hash_init('crc32b');
        $bytes  = 0;
        $pdo    = null;
        $tables = [];
        try {
            $pdo = $this->exportConnection !== null ? ($this->exportConnection)() : $this->separateConnection();
            $this->beginSnapshot($pdo);
            $tables = $this->lusterTableNames($pdo);

            $this->put($handle, $hash, $bytes,
                "-- Luster backup\n"
                . '-- Created: ' . date('c') . "\n"
                . "-- Includes lstr_* tables, listing registry, and per-listing member tables.\n"
                . "SET FOREIGN_KEY_CHECKS=0;\n\n");

            foreach ($tables as $table) {
                $quoted = $this->quoteIdentifier($table);
                $create = $this->createStatement($pdo, $table);
                if ($create !== '') {
                    $this->put($handle, $hash, $bytes, 'DROP TABLE IF EXISTS ' . $quoted . ";\n" . $create . ";\n\n");
                }

                $stmt = $pdo->query('SELECT * FROM ' . $quoted);
                if ($stmt === false) {
                    throw new BackupFailed("Luster couldn't read {$table} for the backup.");
                }
                // Closed however the rows end: an unbuffered result still open would
                // refuse the ROLLBACK that ends the snapshot after a failure.
                try {
                    while (($record = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                        $columns = array_map(fn(string $col): string => $this->quoteIdentifier($col), array_keys($record));
                        $values  = array_map(fn(mixed $value): string => $this->sqlLiteral($pdo, $value), array_values($record));
                        $this->put($handle, $hash, $bytes,
                            'INSERT INTO ' . $quoted . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n");
                    }
                } finally {
                    $stmt->closeCursor();
                }
                $this->put($handle, $hash, $bytes, "\n");
            }

            $this->put($handle, $hash, $bytes, "SET FOREIGN_KEY_CHECKS=1;\n" . sprintf(self::END_LINE, count($tables)) . "\n");
            $this->endSnapshot($pdo, true);
        } catch (\Throwable $e) {
            if ($pdo !== null) {
                try {
                    $this->endSnapshot($pdo, false);
                } catch (\Throwable) {
                    // The connection goes with this backup anyway.
                }
            }
            fclose($handle);
            throw $e;
        }
        if (!fclose($handle)) {
            throw new BackupFailed("Luster couldn't finish writing the database backup (the disk may be full).");
        }

        return ['bytes' => $bytes, 'crc' => hash_final($hash), 'tables' => count($tables)];
    }

    /**
     * Writes one piece of the dump, and counts it. A write that puts down less than
     * all of it (a full disk) stops the backup.
     *
     * @param resource $handle
     */
    private function put($handle, \HashContext $hash, int &$bytes, string $data): void
    {
        $written = $this->write !== null ? ($this->write)($handle, $data) : fwrite($handle, $data);
        if ($written !== strlen($data)) {
            throw new BackupFailed("Luster couldn't write the database to the backup (the disk may be full), so no backup was made.");
        }
        hash_update($hash, $data);
        $bytes += $written;
    }

    /**
     * A connection of its own to Luster's database for the dump: never the request's
     * own, which may be in the middle of something. On MySQL it reads unbuffered, one
     * row at a time, so the largest table is never in memory at once.
     */
    private function separateConnection(): PDO
    {
        $pdo = $this->db->another()->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        return $pdo;
    }

    /**
     * Starts the one snapshot everything is read in. MySQL ignores WITH CONSISTENT
     * SNAPSHOT (with a warning) below REPEATABLE READ, so that's set first.
     */
    private function beginSnapshot(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            return;
        }
        $pdo->beginTransaction();
    }

    /** Ends the snapshot: it only ever read, so committing and rolling back are the same. */
    private function endSnapshot(PDO $pdo, bool $finished): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec($finished ? 'COMMIT' : 'ROLLBACK');
            return;
        }
        if (!$pdo->inTransaction()) {
            return;
        }
        if ($finished) {
            $pdo->commit();
        } else {
            $pdo->rollBack();
        }
    }

    /** The table's CREATE statement, as its database gives it ('' when it gives none). */
    private function createStatement(PDO $pdo, string $table): string
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :t");
            $st->execute(['t' => $table]);
            $create = $st->fetchColumn();
            $st->closeCursor();
            return is_string($create) ? $create : '';
        }
        $st  = $pdo->query('SHOW CREATE TABLE ' . $this->quoteIdentifier($table));
        $row = $st === false ? false : $st->fetch(PDO::FETCH_ASSOC);
        if ($st !== false) {
            $st->closeCursor();
        }
        return is_array($row) ? (string) ($row['Create Table'] ?? array_values($row)[1] ?? '') : '';
    }

    /**
     * Opens the ZIP again and reads its SQL file to the end: its size and CRC-32, and
     * the ZIP's own record of them, have to be what writeDump() wrote, and its last
     * line has to be the closing line with the same count of tables.
     *
     * @param array{bytes: int, crc: string, tables: int} $written
     * @throws BackupFailed when it isn't; the caller deletes the ZIP
     */
    private function checkZip(string $path, array $written): void
    {
        $fail = static fn(string $why): BackupFailed => new BackupFailed(
            "Luster made the backup but it didn't check out ({$why}), so it wasn't kept. Try again; if it keeps happening, the server may be short of disk space."
        );

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw $fail("it couldn't open the ZIP again");
        }
        try {
            $stat   = $zip->statName(self::SQL_ENTRY);
            $stream = $zip->getStream(self::SQL_ENTRY);
            if ($stat === false || $stream === false) {
                throw $fail('the database file is missing from it');
            }
            $hash  = hash_init('crc32b');
            $bytes = 0;
            $tail  = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw $fail("its database file couldn't be read to the end");
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                $tail   = substr($tail . $chunk, -200);
            }
            fclose($stream);
        } finally {
            $zip->close();
        }

        $crc = hash_final($hash);
        if ($bytes !== $written['bytes'] || (int) $stat['size'] !== $written['bytes']) {
            throw $fail('its database file is the wrong size');
        }
        if (!hash_equals($written['crc'], $crc) || sprintf('%08x', ((int) $stat['crc']) & 0xFFFFFFFF) !== $written['crc']) {
            throw $fail("its database file isn't what was written");
        }
        if (!str_ends_with($tail, sprintf(self::END_LINE, $written['tables']) . "\n")) {
            throw $fail("its database file doesn't end the way it should");
        }
    }

    /**
     * The tables the dump holds: every lstr_* table but the import's staging ones,
     * the listing registry, and each listing's member table. A registry that isn't
     * there, or can't be read, stops the backup: one without the member tables isn't
     * a backup.
     *
     * @return array<int,string>
     * @throws BackupFailed when the tables or the registry can't be listed or read
     */
    private function lusterTableNames(PDO $pdo): array
    {
        $allTables = [];
        $listed    = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            : $pdo->query('SHOW TABLES');
        if ($listed === false) {
            throw new BackupFailed("Luster couldn't list its database tables, so no backup was made.");
        }
        foreach ($listed->fetchAll(PDO::FETCH_NUM) as $row) {
            $allTables[] = (string) ($row[0] ?? '');
        }
        $listed->closeCursor();

        $tables = [];

        foreach ($allTables as $table) {
            if (str_starts_with($table, 'lstr_') && preg_match('/^[a-zA-Z0-9_]+$/', $table)
                && preg_match(self::STAGING_TABLE, $table) !== 1) {
                $tables[] = $table;
            }
        }

        // A table as the registry names it, found the way the database finds it: ignoring
        // capitals where it does (SQLite always; MySQL and MariaDB unless
        // lower_case_table_names is 0), so a listing whose table is written `Moon` while
        // the list says `moon` is still backed up. Null when there's no such table.
        $ignoreCase = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' || self::namesIgnoreCase($pdo);
        $listedAs   = [];
        foreach ($allTables as $table) {
            $listedAs[$ignoreCase ? strtolower($table) : $table] = $table;
        }
        $find = static fn(string $name): ?string => $listedAs[$ignoreCase ? strtolower($name) : $name] ?? null;

        $isOwnedSchema = ($this->enthTablePrefix === '');
        $memberCol     = $isOwnedSchema ? 'dbtable' : 'dbprefix';

        // Every Luster has its registry. One that isn't listed (gone, or hidden from this
        // connection) would leave every member table out of a backup that checks out.
        $registry = $find($this->registryTable());
        if ($registry === null || !preg_match('/^[a-zA-Z0-9_]+$/', $registry)) {
            throw new BackupFailed("Luster couldn't find its list of listings ({$this->registryTable()}), so it can't tell which member tables to back up, and no backup was made.");
        }
        $tables[] = $registry;
        try {
            $stmt = $pdo->query("SELECT `{$memberCol}` FROM `{$registry}`");
            if ($stmt === false) {
                throw new BackupFailed("the database didn't answer");
            }
            $members = $stmt->fetchAll(PDO::FETCH_NUM);
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            throw new BackupFailed("Luster couldn't list your member tables, so no backup was made: a backup without them isn't one.", 0, $e);
        }
        foreach ($members as $row) {
            $memberPrefix = (string) ($row[0] ?? '');
            if ($memberPrefix === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $memberPrefix)) {
                continue;
            }
            $memberTable = $find($isOwnedSchema ? $memberPrefix : $memberPrefix . 'members');
            if ($memberTable !== null && preg_match('/^[a-zA-Z0-9_]+$/', $memberTable) && !in_array($memberTable, $tables, true)) {
                $tables[] = $memberTable;
            }
        }

        sort($tables);
        return $tables;
    }

    /**
     * Whether this MySQL or MariaDB server ignores capitals in table names
     * (lower_case_table_names isn't 0).
     *
     * @throws BackupFailed if it won't say
     */
    private static function namesIgnoreCase(PDO $pdo): bool
    {
        $rule = false;
        try {
            $stmt = $pdo->query('SELECT @@lower_case_table_names');
            if ($stmt !== false) {
                $rule = $stmt->fetchColumn();
                $stmt->closeCursor();
            }
        } catch (\Throwable $e) {
            throw new BackupFailed("Luster couldn't tell whether the database ignores capitals in table names, so no backup was made.", 0, $e);
        }
        if ($rule === false || $rule === null) {
            throw new BackupFailed("Luster couldn't tell whether the database ignores capitals in table names, so no backup was made.");
        }
        return (int) $rule !== 0;
    }

    /** The listing registry, the same table ListingRepo reads: `owned`, or enth_fanlistings on the standard layout. */
    private function registryTable(): string
    {
        return $this->enthTablePrefix === '' ? 'owned' : 'enth_fanlistings';
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $identifier)) {
            throw new BackupFailed('Unsafe database identifier in backup.');
        }
        return '`' . $identifier . '`';
    }

    private function sqlLiteral(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        return (string) $pdo->quote((string) $value);
    }

    private function cacheDir(): string
    {
        $dir = $this->path('storage/cache');
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new BackupFailed('Could not create storage/cache directory for backup.');
        }
        return $dir;
    }

    /** Deletes a file this backup made, if it's there. */
    private static function remove(string $file): void
    {
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Removes backup ZIPs older than 24h left behind in storage/cache/ - e.g.
     * the admin's browser aborted the download before Response::streamFile()
     * reached its cleanup unlink(). storage/ is outside the web root and not
     * reachable over HTTP, but the ZIP includes config/app.php and a full SQL
     * dump (including lstr_admin_users password hashes), so it shouldn't sit
     * there indefinitely on shared hosting with other local accounts. A dump a
     * crashed backup left (luster_backup_*.sql) goes too.
     */
    public function cleanupStale(): void
    {
        $dir = $this->path('storage/cache');
        if (!is_dir($dir)) {
            return;
        }

        $cutoff = time() - 86400;
        foreach (array_merge(glob($dir . '/luster_backup_*.zip') ?: [], glob($dir . '/luster_backup_*.sql') ?: []) as $file) {
            if (filemtime($file) < $cutoff) {
                ExpectedFailure::run(static fn (): bool => unlink($file));
            }
        }
    }

    private function path(string $rel): string
    {
        return rtrim($this->basePath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($rel, '/\\'));
    }

    private function normalizeRelative(string $rel): string
    {
        return trim(str_replace('\\', '/', $rel), '/');
    }

    private function zipPath(string $rel): string
    {
        return $this->normalizeRelative($rel);
    }
}
