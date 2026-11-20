<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\ImportLocks;
use Luster\Import\ImportOptions;
use Luster\Import\ImportResult;
use Luster\Import\ImportSourceInterface;
use Luster\Import\WritesMembers;
use Luster\Repositories\FieldRepo;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberTableClaims;
use PDO;

/**
 * Runs an import the way the import page does (ImportController::run()): holding the
 * run lock, with the locks handed to an importer that changes members, all on the
 * target's own connection.
 *
 * The target needs the named-lock functions: TracingPdo has them, and any other SQLite
 * connection gets them from SqliteNamedLocks::on(). Lock names use the install id
 * 'fixture', so a test can work out a member's lock name with
 * new MemberAddressLock($db, 'fixture').
 */
trait RunsLockedImports
{
    private function runLocked(
        ImportSourceInterface $adapter,
        PDO $source,
        PDO $target,
        ImportOptions $options,
        string $enthTablePrefix = ''
    ): ImportResult {
        ['run' => $runLock, 'locks' => $locks] = self::importLocksOn($target, $enthTablePrefix);
        if ($adapter instanceof WritesMembers) {
            $adapter->useLocks($locks);
        }

        return $runLock->run(static fn(): ImportResult => $adapter->run($source, $target, $options));
    }

    /**
     * The three tables a new member's address clean-up empties (MemberAddressHandover),
     * in the installer's shape with Migration 110's review_state, for a test target
     * that hasn't made them. Ones already there are left as they are.
     */
    private static function addAddressTables(PDO $target): void
    {
        $target->exec('CREATE TABLE IF NOT EXISTS lstr_pending_updates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL COLLATE NOCASE,
            changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, review_state TEXT NULL)');
        $target->exec('CREATE TABLE IF NOT EXISTS lstr_fan_password_resets (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, email TEXT NOT NULL,
            token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NULL)');
        $target->exec('CREATE TABLE IF NOT EXISTS lstr_collective_update_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, email TEXT NOT NULL,
            expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)');
    }

    /**
     * The run lock the import page holds, and the ImportLocks it hands the importer, on
     * $target's connection.
     *
     * @return array{run: MemberTableClaims, locks: ImportLocks}
     */
    private static function importLocksOn(PDO $target, string $enthTablePrefix = ''): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_locked_import_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => $enthTablePrefix], true) . ';');
        $config = new Config($path);
        unlink($path);

        $db   = new Database($config);
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($db, $target);

        $runLock = new MemberTableClaims($db, 'fixture');

        return [
            'run'   => $runLock,
            'locks' => new ImportLocks($db, $runLock, new MemberAddressLock($db, 'fixture'), new MemberAddressHandover($db, $config), new FieldRepo($db, $config)),
        ];
    }
}
