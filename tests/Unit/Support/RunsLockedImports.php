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
            'locks' => new ImportLocks($db, $runLock, new MemberAddressLock($db, 'fixture'), new MemberAddressHandover($db, $config)),
        ];
    }
}
