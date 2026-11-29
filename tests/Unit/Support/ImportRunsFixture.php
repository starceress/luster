<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\ImportKeeps;
use Luster\Import\ImportRuns;
use PDO;

/**
 * Import history (lstr_import_runs) on a SQLite file, so a second connection can see
 * the same rows the way a second MySQL connection would: the run row a separate
 * connection finalizes while the import's own one has a save left open. The file is
 * in WAL mode, where a connection that has only read doesn't keep another from
 * writing (MySQL's row locks are finer still; the real-database check covers them).
 * Each test gets its own lock folder too.
 */
trait ImportRunsFixture
{
    private string $runsFile = '';
    private string $runsLockDir = '';

    /** @var list<TracingPdo> every connection opened on the file, closed afterwards */
    private array $runsConnections = [];

    /**
     * A connection to a new file, with lstr_import_runs made unless $withTable is
     * false: as Migrations 117 and 118 make it, or as 117 alone with $totals false.
     * lstr_admin_users too, for the history's "Run by".
     */
    private function runsDatabase(bool $withTable = true, bool $totals = true): TracingPdo
    {
        $this->runsFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_runs_' . bin2hex(random_bytes(6)) . '.sqlite';
        $pdo = $this->runsConnection();
        $pdo->exec('PRAGMA journal_mode = WAL');
        if ($withTable) {
            $pdo->exec("CREATE TABLE lstr_import_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, source_key TEXT NOT NULL DEFAULT '',
                admin_id INTEGER NOT NULL DEFAULT 0, started_at TEXT NOT NULL, finished_at TEXT NULL,
                outcome TEXT NOT NULL DEFAULT 'running', report TEXT NULL, coverage TEXT NULL, checks TEXT NULL,
                lease TEXT NOT NULL DEFAULT '')");
            if ($totals) {
                foreach (['imported', 'skipped', 'problems', 'pictures_missing'] as $column) {
                    $pdo->exec("ALTER TABLE lstr_import_runs ADD COLUMN {$column} INTEGER NULL");
                }
            }
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS lstr_admin_users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL)');
        return $pdo;
    }

    /** Another connection to the same file (the separate connection a real server would open). */
    private function runsConnection(): TracingPdo
    {
        $pdo = new TracingPdo('sqlite:' . $this->runsFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // A locked file answers at once, not after PDO's minute.
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 1);
        $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        SqliteNamedLocks::register($pdo, $pdo);
        $this->runsConnections[] = $pdo;
        return $pdo;
    }

    /** $pdo as Luster's Database. */
    private static function runsWrap(PDO $pdo): Database
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_runs_cfg_' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($cfgPath, '<?php return [];');
        $db = new Database(new Config($cfgPath));
        unlink($cfgPath);

        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setValue($db, $pdo);
        return $db;
    }

    /** This test's own lock folder. */
    private function runsLockDir(): string
    {
        if ($this->runsLockDir === '') {
            $this->runsLockDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_runlocks_' . bin2hex(random_bytes(6));
            mkdir($this->runsLockDir);
        }
        return $this->runsLockDir;
    }

    /**
     * ImportRuns on $db, with this test's lock folder; its separate connection is a
     * new one to the file (or what $separate gives, to make it fail).
     *
     * @param (\Closure(): Database)|null $separate
     */
    private function runsOn(Database $db, ?\Closure $separate = null): ImportRuns
    {
        return new ImportRuns($db, $this->runsLockDir(), $separate ?? fn(): Database => self::runsWrap($this->runsConnection()));
    }

    /**
     * Where this test's finished imports keep what they read (ImportKeeps): its lock
     * folder, removed with it. $now is the keeps' clock (the real one by default). Its list
     * lock is never waited for: a test that holds it sees BUSY at once.
     *
     * @param (\Closure(): int)|null $now
     */
    private function keepsHere(?\Closure $now = null): ImportKeeps
    {
        return new ImportKeeps($this->runsLockDir(), $now ?? static fn(): int => time(), 0);
    }

    /** @return array<string,mixed>|null the row, read on a connection of its own */
    private function runRow(int $id): ?array
    {
        $stmt = $this->runsConnection()->prepare('SELECT * FROM lstr_import_runs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<string> the lock files left in this test's folder */
    private function runLockFiles(): array
    {
        return array_map('basename', glob($this->runsLockDir() . DIRECTORY_SEPARATOR . 'import_run_*.lock') ?: []);
    }

    private function removeRunsFixture(): void
    {
        $this->runsConnections = [];
        gc_collect_cycles();
        foreach (['', '-wal', '-shm'] as $end) {
            if ($this->runsFile !== '' && is_file($this->runsFile . $end)) {
                @unlink($this->runsFile . $end);
            }
        }
        if ($this->runsLockDir !== '' && is_dir($this->runsLockDir)) {
            foreach (glob($this->runsLockDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->runsLockDir);
        }
        $this->runsFile    = '';
        $this->runsLockDir = '';
    }
}
