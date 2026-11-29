<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\BackupRecord;
use Luster\Core\BackupService;
use Luster\Core\Database;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\SqliteDatabase;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The backup itself (Fanatically Phase 7, unit 7-5a; plan design D): the database is
 * read on one connection of its own, written to a temporary file as it goes, every
 * write checked, then the ZIP is read again and its SQL file has to be exactly what was
 * written and end with its closing line. The import's staging tables are left out, a
 * registry that can't be read stops it, and anything that fails leaves no files.
 *
 * These run on SQLite (its CREATE statements come from sqlite_master). The snapshot,
 * the unbuffered reads, a table bigger than the memory limit and a restore into an
 * empty database are the real-database check's (BackupCheck).
 */
final class BackupDumpTest extends TestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_backup_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/storage/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->base);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /** Luster's database: a setting, one listing with its member table, and an uploaded dump's staging table. */
    private static function luster(): TracingPdo
    {
        $pdo = TracingPdo::memory();
        $pdo->exec("CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO lstr_site_settings VALUES ('site_name', 'It''s Luster;\nwith a line break')");
        $pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY, dbtable TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO owned VALUES (1, 'moon', 'Moon')");
        $pdo->exec('CREATE TABLE moon (email TEXT PRIMARY KEY, name TEXT NULL)');
        $pdo->exec("INSERT INTO moon VALUES ('a@fans.test', 'A'), ('b@fans.test', NULL)");
        // An uploaded SQL file's rows, old password hashes and all: never in a backup.
        $pdo->exec("CREATE TABLE lstr_tmp_0123456789abcdef_members (email TEXT, password TEXT)");
        $pdo->exec("INSERT INTO lstr_tmp_0123456789abcdef_members VALUES ('old@fans.test', '\$2y\$10\$oldhash')");
        // Only the clean-up's own pattern counts as staging.
        $pdo->exec("CREATE TABLE lstr_tmp_notes (note TEXT)");
        return $pdo;
    }

    /**
     * @param (\Closure(resource, string): int|false)|null $write
     * @param (\Closure(string): void)|null             $afterFilesAdded
     */
    private function service(PDO $pdo, ?\Closure $write = null, ?\Closure $afterFilesAdded = null): BackupService
    {
        return new BackupService($this->lusterDb(), $this->base, '', static fn(): PDO => $pdo, $write, $afterFilesAdded);
    }

    /** Where the backup notes go (BackupRecord): Luster's own connection, not the export one. */
    private ?TracingPdo $notes = null;

    private function lusterDb(): Database
    {
        if ($this->notes === null) {
            $this->notes = TracingPdo::memory();
            $this->notes->exec('CREATE TABLE lstr_site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL)');
            $this->notes->upsertKey = 'setting_key';
        }
        $db = SqliteDatabase::make('');
        (new \ReflectionProperty(Database::class, 'pdo'))->setValue($db, $this->notes);
        return $db;
    }

    /** @return array<string, array{at:int, bytes:int}> the backups noted so far */
    private function noted(): array
    {
        return (new BackupRecord(new SiteSettingsRepo($this->lusterDb())))->made();
    }

    /** @return array<string,string> every entry in the ZIP => its contents */
    private static function entries(string $zipPath): array
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name           = (string) $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        ksort($entries);
        return $entries;
    }

    /** @return list<string> */
    private function leftInCache(): array
    {
        return array_values(array_map('basename', glob($this->base . '/storage/cache/*') ?: []));
    }

    // -----------------------------------------------------------------------
    // What's in it
    // -----------------------------------------------------------------------

    public function testADatabaseBackupHoldsEveryTableButTheStagingOnesAndChecksOut(): void
    {
        mkdir($this->base . '/src', 0777, true);
        file_put_contents($this->base . '/src/App.php', '<?php'); // a file the database profile leaves out

        $backup  = $this->service(self::luster())->createZip('database');
        $entries = self::entries($backup['path']);

        self::assertSame(['BACKUP-NOTES.txt', BackupService::SQL_ENTRY], array_keys($entries), 'The database profile has no files');
        $sql = $entries[BackupService::SQL_ENTRY];
        foreach (['`lstr_site_settings`', '`lstr_tmp_notes`', '`moon`', '`owned`'] as $table) {
            self::assertStringContainsString('DROP TABLE IF EXISTS ' . $table . ';', $sql);
        }
        self::assertStringNotContainsString('lstr_tmp_0123456789abcdef', $sql, 'The import\'s staging table is left out');
        self::assertStringNotContainsString('oldhash', $sql);
        self::assertStringContainsString("INSERT INTO `moon` (`email`, `name`) VALUES ('b@fans.test', NULL);", $sql);
        self::assertStringEndsWith("-- End of Luster backup: 4 tables\n", $sql);
        self::assertStringContainsString('Profile: database', $entries['BACKUP-NOTES.txt']);
        self::assertSame([$backup['filename']], $this->leftInCache(), 'The temporary SQL file is gone');

        // Noted as checked (unit 7-5b), with the ZIP's size, on Luster's own connection.
        $noted = $this->noted();
        self::assertSame(['database'], array_keys($noted));
        self::assertSame(filesize($backup['path']), $noted['database']['bytes']);
        self::assertEqualsWithDelta(time(), $noted['database']['at'], 5);
    }

    public function testEachKindIsNotedAndAFailedBackupIsnt(): void
    {
        $this->service(self::luster())->createZip('complete');
        $this->service(self::luster())->createZip('rollback');
        $pdo         = self::luster();
        $pdo->failOn = '/^SELECT \* FROM `moon`$/';
        try {
            $this->service($pdo)->createZip('database');
            self::fail('A backup missing a table was kept');
        } catch (\Throwable) {
        }

        self::assertSame(['rollback', 'complete'], array_keys($this->noted()), 'Only the ones that checked out (in BackupService::PROFILES order)');
    }

    public function testANoteThatCantBeSavedStillHandsTheBackupOver(): void
    {
        $this->lusterDb();
        $this->notes->exec('DROP TABLE lstr_site_settings');
        $log = ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'lstr_log'));
        try {
            $backup = $this->service(self::luster())->createZip('database');
            self::assertFileExists($backup['path']);
            self::assertStringContainsString("A database backup was made, but Luster couldn't note it", (string) file_get_contents((string) ini_get('error_log')));
        } finally {
            unlink((string) ini_get('error_log'));
            ini_set('error_log', (string) $log);
        }
    }

    public function testEveryTableIsReadAtOneMomentOnSqlite(): void
    {
        // The MyISAM case (tables listed) is the real-database check's.
        self::assertSame([], $this->service(self::luster())->tablesOutsideTheSnapshot());
    }

    public function testCompleteAndRollbackBackupsStillHoldTheirFiles(): void
    {
        mkdir($this->base . '/src', 0777, true);
        mkdir($this->base . '/public/uploads', 0777, true);
        mkdir($this->base . '/vendor', 0777, true);
        file_put_contents($this->base . '/src/App.php', '<?php');
        file_put_contents($this->base . '/public/uploads/badge.png', 'png');
        file_put_contents($this->base . '/vendor/autoload.php', '<?php');

        $complete = array_keys(self::entries($this->service(self::luster())->createZip('complete')['path']));
        $rollback = array_keys(self::entries($this->service(self::luster())->createZip('rollback')['path']));

        self::assertContains('files/public/uploads/badge.png', $complete);
        self::assertNotContains('files/vendor/autoload.php', $complete);
        self::assertContains('files/vendor/autoload.php', $rollback);
        self::assertNotContains('files/public/uploads/badge.png', $rollback);
        foreach ([$complete, $rollback] as $names) {
            self::assertContains('files/src/App.php', $names);
            self::assertContains(BackupService::SQL_ENTRY, $names);
        }
    }

    public function testAMemberTableWrittenWithCapitalsIsBackedUpWhereTheDatabaseIgnoresThem(): void
    {
        // SQLite ignores capitals in table names, as MySQL and MariaDB do unless
        // lower_case_table_names is 0: the listing works, so its members are backed up.
        $pdo = self::luster();
        $pdo->exec("UPDATE owned SET dbtable = 'Moon'");

        $sql = self::entries($this->service($pdo)->createZip('database')['path'])[BackupService::SQL_ENTRY];

        self::assertStringContainsString("INSERT INTO `moon` (`email`, `name`) VALUES ('a@fans.test', 'A');", $sql);
        self::assertStringEndsWith("-- End of Luster backup: 4 tables\n", $sql);
    }

    public function testAnUnknownProfileIsAMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service(self::luster())->createZip('everything');
    }

    // -----------------------------------------------------------------------
    // Never a backup that isn't whole
    // -----------------------------------------------------------------------

    public function testARegistryThatCantBeReadStopsTheBackup(): void
    {
        $pdo         = self::luster();
        $pdo->failOn = '/^SELECT `dbtable` FROM `owned`$/';

        try {
            $this->service($pdo)->createZip('database');
            self::fail('A backup without the member tables was made');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("Luster couldn't list your member tables", $e->getMessage());
        }
        self::assertSame([], $this->leftInCache());
    }

    public function testAMissingRegistryStopsTheBackup(): void
    {
        // The registry gone (or hidden from this connection) while moon is still there:
        // a backup would leave every member table out and still check out.
        $pdo = self::luster();
        $pdo->exec('DROP TABLE owned');

        try {
            $this->service($pdo)->createZip('database');
            self::fail('A backup without the registry and its member tables was made');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("Luster couldn't find its list of listings (owned)", $e->getMessage());
        }
        self::assertSame([], $this->leftInCache());
    }

    public function testAFailureWhileTheZipIsOpenLeavesNoZipEvenAfterwards(): void
    {
        // An open ZipArchive writes its archive when it's thrown away, which can be
        // later than the clean-up, so the cache is checked again once the exception is let go.
        // The failure comes with the notes and a file already in the archive.
        mkdir($this->base . '/src', 0777, true);
        file_put_contents($this->base . '/src/App.php', '<?php');
        $boom = static function (): void {
            throw new \RuntimeException('Something went wrong while the files were going in');
        };
        try {
            $this->service(self::luster(), null, $boom)->createZip('complete');
            self::fail('The backup went on');
        } catch (\RuntimeException $e) {
            self::assertSame('Something went wrong while the files were going in', $e->getMessage());
        }
        unset($e);
        gc_collect_cycles();

        self::assertSame([], $this->leftInCache());
    }

    public function testAShortWriteMidRowEndsTheSnapshot(): void
    {
        $pdo   = self::luster();
        $write = static fn($handle, string $data) => str_starts_with($data, 'INSERT INTO') ? 0 : fwrite($handle, $data);

        try {
            $this->service($pdo, $write)->createZip('database');
            self::fail('A backup with a short write was kept');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("couldn't write the database to the backup", $e->getMessage());
        }
        self::assertFalse($pdo->inTransaction(), 'Its snapshot ended');
        self::assertSame([], $this->leftInCache());
    }

    public function testAShortWriteStopsTheBackupAndLeavesNothing(): void
    {
        $writes = 0;
        $write  = static function ($handle, string $data) use (&$writes) {
            $writes++;
            return $writes === 3 ? fwrite($handle, substr($data, 0, -1)) : fwrite($handle, $data);
        };

        try {
            $this->service(self::luster(), $write)->createZip('database');
            self::fail('A backup with a short write was kept');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("couldn't write the database to the backup", $e->getMessage());
        }
        self::assertSame([], $this->leftInCache());
    }

    public function testATableThatCantBeReadStopsTheBackupAndLeavesNothing(): void
    {
        $pdo         = self::luster();
        $pdo->failOn = '/^SELECT \* FROM `moon`$/';

        try {
            $this->service($pdo)->createZip('database');
            self::fail('A backup missing a table was kept');
        } catch (\Throwable $e) {
            self::assertStringContainsString('moon', $e->getMessage());
        }
        self::assertSame([], $this->leftInCache());
        self::assertFalse($pdo->inTransaction(), 'Its snapshot ended');
    }

    public function testAZipThatCantBeWrittenStopsTheBackupAndLeavesNothing(): void
    {
        // A file added to the ZIP goes missing before the ZIP is written (libzip reads
        // it then), so writing it fails.
        mkdir($this->base . '/src', 0777, true);
        file_put_contents($this->base . '/src/App.php', '<?php');
        $gone = function (): void {
            unlink($this->base . '/src/App.php');
        };
        set_error_handler(static fn(): bool => true); // ZipArchive::close() warns as it fails
        try {
            $this->service(self::luster(), null, $gone)->createZip('complete');
            self::fail('A ZIP that could not be written was handed over');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("couldn't finish writing the backup ZIP", $e->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $this->leftInCache());
    }

    public function testCorruptionThatKeepsTheSizeAndTheClosingLineIsCaught(): void
    {
        $backup  = $this->service(self::luster())->createZip('database');
        $sql     = self::entries($backup['path'])[BackupService::SQL_ENTRY];
        $written = ['bytes' => strlen($sql), 'crc' => hash('crc32b', $sql), 'tables' => 4];

        // One letter changed in the middle: same size, same closing line.
        $middle  = intdiv(strlen($sql), 2);
        $damaged = substr($sql, 0, $middle) . ($sql[$middle] === 'x' ? 'y' : 'x') . substr($sql, $middle + 1);
        $zip     = new ZipArchive();
        $zip->open($backup['path']);
        $zip->addFromString(BackupService::SQL_ENTRY, $damaged);
        $zip->close();

        $check = new \ReflectionMethod(BackupService::class, 'checkZip');
        $check->setAccessible(true);
        $service = $this->service(self::luster());
        try {
            $check->invoke($service, $backup['path'], $written);
            self::fail('A damaged backup checked out');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("isn't what was written", $e->getMessage());
        }

        // The same file with what was really written passes; a wrong table count doesn't.
        $zip->open($backup['path']);
        $zip->addFromString(BackupService::SQL_ENTRY, $sql);
        $zip->close();
        $check->invoke($service, $backup['path'], $written);
        $this->expectExceptionMessage("doesn't end the way it should");
        $check->invoke($service, $backup['path'], ['tables' => 5] + $written);
    }
}
