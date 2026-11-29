<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportKeep;
use Luster\Import\ImportKeeps;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * What a finished import keeps for its 2 hours (plan E, S5 = A), on a folder and a
 * SQLite database of the test's own, with a clock it moves: what a record holds, who
 * may use a keep and when, and that nothing removes one in use, someone else's, or
 * anything a record names that the wizard never made.
 */
final class ImportKeepsTest extends TestCase
{
    private const PREFIX = 'lstr_tmp_0123456789abcdef_';
    private const ZIP    = 'import_zip_00112233445566aa.zip';
    private const NEWZIP = 'import_zip_ffeeddccbbaa9988.zip';
    private const BB     = 'import_bb_approved_0011223344556677.txt';

    private string $dir = '';
    private int $now = 0;
    private TracingPdo $pdo;

    /** PHP's error log before the test: a record that can't be written is noted there. */
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog = ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_keeps_log_' . bin2hex(random_bytes(6)));
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_keeps_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->now = time();

        $this->pdo = new TracingPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['owned', 'moon'] as $table) {
            $this->pdo->exec('CREATE TABLE ' . self::PREFIX . $table . ' (id INTEGER)');
        }
        $this->pdo->exec('CREATE TABLE lstr_tmp_ffffffffffffffff_owned (id INTEGER)');
        foreach ([self::ZIP, self::NEWZIP, self::BB] as $name) {
            file_put_contents($this->dir . '/' . $name, 'x');
        }
    }

    protected function tearDown(): void
    {
        $this->pdo->failRollBack = false;
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        gc_collect_cycles(); // a keep left unreleased lets go of its lock file
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        $log = (string) ini_get('error_log');
        ini_set('error_log', (string) $this->errorLog);
        if (is_file($log)) {
            unlink($log);
        }
    }

    /** What the test wrote to PHP's error log so far. */
    private static function logged(): string
    {
        $log = (string) ini_get('error_log');
        return is_file($log) ? (string) file_get_contents($log) : '';
    }

    private function keeps(): ImportKeeps
    {
        return new ImportKeeps($this->dir, fn(): int => $this->now, 0);
    }

    /** @return array{files: list<string>, prefix: ?string, tables: list<string>} */
    private static function things(array $files = [self::ZIP, self::BB]): array
    {
        return ['files' => $files, 'prefix' => self::PREFIX, 'tables' => ['owned', 'moon']];
    }

    /** A new keep for admin 7's Enthusiast import, let go of, belonging to run 4. */
    private function kept(): string
    {
        $keep = $this->keeps()->make(7, 'enthusiast', 'sql_file', self::things(), $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        self::assertTrue($this->keeps()->handOn($keep, 4));
        $keep->release();
        return $keep->handle;
    }

    /** @return list<string> the staging tables still there, with this prefix */
    private function tables(): array
    {
        $names = $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'lstr_tmp_0123%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        return array_map('strval', $names);
    }

    /** @return list<string> the keep files in the folder */
    private function keepFiles(): array
    {
        return array_map('basename', glob($this->dir . '/import_keep_*') ?: []);
    }

    private function assertEverythingThere(string $why): void
    {
        self::assertSame([self::PREFIX . 'moon', self::PREFIX . 'owned'], $this->tables(), $why);
        self::assertFileExists($this->dir . '/' . self::ZIP, $why);
        self::assertFileExists($this->dir . '/' . self::BB, $why);
    }

    private function assertAllGone(string $why): void
    {
        self::assertSame([], $this->tables(), $why);
        self::assertFileDoesNotExist($this->dir . '/' . self::ZIP, $why);
        self::assertFileDoesNotExist($this->dir . '/' . self::BB, $why);
        self::assertSame([], $this->keepFiles(), $why . ': the record and its lock too');
    }

    public function testAKeepNamesWhatItHoldsAndNeverHowItConnects(): void
    {
        $handle = $this->kept();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $handle);
        $record = json_decode((string) file_get_contents($this->dir . '/import_keep_' . $handle . '.json'), true);
        self::assertSame(['admin', 'source', 'run', 'connection', 'made', 'expires', 'files', 'prefix', 'tables'], array_keys($record));
        self::assertSame([7, 'enthusiast', 4, 'sql_file'], [$record['admin'], $record['source'], $record['run'], $record['connection']]);
        self::assertSame($this->now + ImportKeeps::KEEP_SECONDS, $record['expires']);
        self::assertSame(self::things(), ['files' => $record['files'], 'prefix' => $record['prefix'], 'tables' => $record['tables']]);
        self::assertFileExists($this->dir . '/import_keep_' . $handle . '.lock');
        $this->assertEverythingThere('making a keep removes nothing');
    }

    public function testOnlyTheWizardsOwnUploadsAndTablesCanBeKept(): void
    {
        foreach ([
            'a file of the site'    => ['files' => ['app.php'], 'prefix' => null, 'tables' => []],
            'a path out'            => ['files' => ['../import_zip_00112233445566aa.zip'], 'prefix' => null, 'tables' => []],
            'another prefix'        => ['files' => [], 'prefix' => 'lstr_', 'tables' => ['members']],
            'a table name with SQL' => ['files' => [], 'prefix' => self::PREFIX, 'tables' => ['owned`; DROP TABLE x; --']],
            'tables with no prefix' => ['files' => [], 'prefix' => null, 'tables' => ['owned']],
        ] as $why => $things) {
            self::assertNull($this->keeps()->make(7, 'enthusiast', 'sql_file', $things, $this->pdo), $why);
        }
        self::assertSame([], $this->keepFiles());

        $live = $this->keeps()->make(7, 'enthusiast', 'live', ['files' => [], 'prefix' => null, 'tables' => []], $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $live, 'a live connection keeps nothing but itself');
    }

    public function testAKeepIsMadeOnlyWithTheListToItselfAndAllItWouldHoldThere(): void
    {
        // Another request holds the keeps' list: a sweep at work.
        $other = fopen($this->dir . '/import_keeps.lock', 'cb');
        self::assertTrue(flock($other, LOCK_EX));
        $ran = false;
        try {
            self::assertSame(ImportKeeps::BUSY, $this->keeps()->make(7, 'enthusiast', 'sql_file', self::things(), $this->pdo));
            self::assertNull($this->keeps()->withNoneMade(static function () use (&$ran): bool {
                $ran = true;
                return true;
            }));
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
        self::assertFalse($ran, 'nothing is removed while the list is someone else\'s');
        self::assertSame([], $this->keepFiles());

        // A sweep got to part of the upload first.
        unlink($this->dir . '/' . self::BB);
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->make(7, 'enthusiast', 'sql_file', self::things(), $this->pdo), 'a file gone');
        file_put_contents($this->dir . '/' . self::BB, 'x');
        $this->pdo->exec('DROP TABLE ' . self::PREFIX . 'moon');
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->make(7, 'enthusiast', 'sql_file', self::things(), $this->pdo), 'a table gone');
        self::assertSame([], $this->keepFiles(), 'and nothing was made');
    }

    public function testWhileARemovalLooksAtWhatsKeptNoKeepIsMade(): void
    {
        $this->kept();

        $seen = $this->keeps()->withNoneMade(function (array $kept): array {
            return [
                'kept' => $kept,
                // A run starting in another request meanwhile.
                'make' => $this->keeps()->make(8, 'codesort', 'live', ['files' => [self::NEWZIP], 'prefix' => null, 'tables' => []], $this->pdo),
            ];
        });

        self::assertSame(['files' => [self::ZIP, self::BB], 'prefixes' => [self::PREFIX]], $seen['kept']);
        self::assertSame(ImportKeeps::BUSY, $seen['make'], 'it waits for the removal to finish');
        self::assertInstanceOf(ImportKeep::class, $this->keeps()->make(8, 'codesort', 'live', ['files' => [self::NEWZIP], 'prefix' => null, 'tables' => []], $this->pdo), 'then it\'s made');
    }

    public function testARecordThatCantBeSavedKeepsWhatItPromised(): void
    {
        $handle  = $this->kept();
        $blocker = $this->dir . '/import_keep_' . $handle . '.json.tmp';
        self::assertTrue(mkdir($blocker));
        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            $keep = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
            self::assertInstanceOf(ImportKeep::class, $keep);
            self::assertFalse($this->keeps()->handOn($keep, 5), 'a run can\'t take it on');
            self::assertFalse($this->keeps()->keepAfterRun($keep, 5, self::things([self::NEWZIP, self::BB]), $this->pdo));
        } finally {
            restore_error_handler();
            rmdir($blocker);
        }

        self::assertFileExists($this->dir . '/' . self::ZIP, 'the ZIP its record names stays');
        $record = $this->keeps()->read($handle);
        self::assertSame([4, [self::ZIP, self::BB]], [$record['run'], $record['files']], 'and so does its record');
        self::assertInstanceOf(ImportKeep::class, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo), 'it\'s still whole');
        self::assertStringContainsString("couldn't be handed to this import", self::logged());
        self::assertStringContainsString('so it keeps what it held before', self::logged());
    }

    public function testARunAlsoHoldsWhatItReadsBeforeItStarts(): void
    {
        $handle = $this->kept();
        $keep   = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);

        self::assertTrue($this->keeps()->alsoHold($keep, self::things([self::NEWZIP, self::BB]), $this->pdo));
        self::assertSame([self::ZIP, self::BB, self::NEWZIP], $this->keeps()->read($handle)['files'], 'a ZIP uploaded since, with what it held');
        self::assertSame([self::ZIP, self::BB, self::NEWZIP], $this->keeps()->stillKept()['files'], 'so a sweep leaves it');

        $other = ['files' => [], 'prefix' => 'lstr_tmp_ffffffffffffffff_', 'tables' => ['owned']];
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->alsoHold($keep, $other, $this->pdo), 'another upload\'s tables');

        unlink($this->dir . '/' . self::NEWZIP);
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->alsoHold($keep, self::things([self::NEWZIP]), $this->pdo), 'a file a sweep removed');

        $sweep = fopen($this->dir . '/import_keeps.lock', 'cb');
        self::assertTrue(flock($sweep, LOCK_EX));
        try {
            self::assertSame(ImportKeeps::BUSY, $this->keeps()->alsoHold($keep, self::things(), $this->pdo));
        } finally {
            flock($sweep, LOCK_UN);
            fclose($sweep);
        }

        $blocker = $this->dir . '/import_keep_' . $handle . '.json.tmp';
        self::assertTrue(mkdir($blocker));
        set_error_handler(static fn(): bool => true, E_WARNING); // file_put_contents()'s warning; the failure is what's tested
        try {
            self::assertFalse($this->keeps()->alsoHold($keep, self::things(), $this->pdo), 'a record that can\'t be written');
        } finally {
            restore_error_handler();
            rmdir($blocker);
        }
        $keep->release();

        file_put_contents($this->dir . '/' . self::NEWZIP, 'x'); // it holds that one now
        $shared = $this->keeps()->use($handle, 7, 'enthusiast', null, $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $shared);
        self::assertFalse($this->keeps()->alsoHold($shared, self::things(), $this->pdo), 'only a run, holding it exclusively');
    }

    public function testARunThatCantHaveTheListKeepsWhatItHeld(): void
    {
        $handle = $this->kept();
        $keep   = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        $sweep = fopen($this->dir . '/import_keeps.lock', 'cb');
        self::assertTrue(flock($sweep, LOCK_EX));
        try {
            self::assertTrue($this->keeps()->keepAfterRun($keep, 5, self::things([self::NEWZIP, self::BB]), $this->pdo));
        } finally {
            flock($sweep, LOCK_UN);
            fclose($sweep);
        }

        $record = $this->keeps()->read($handle);
        self::assertSame([5, $this->now + ImportKeeps::KEEP_SECONDS], [$record['run'], $record['expires']], 'its run and time still change');
        self::assertSame([self::ZIP, self::BB], $record['files'], 'but not what it holds');
        self::assertFileExists($this->dir . '/' . self::ZIP);
    }

    public function testARunTakesItOnlyWhenItsThisAdminsWholeAndInTime(): void
    {
        $handle = $this->kept();

        self::assertSame(ImportKeeps::NOT_YOURS, $this->keeps()->takeForRun($handle, 8, 'enthusiast', $this->pdo), 'another admin');
        self::assertSame(ImportKeeps::NOT_YOURS, $this->keeps()->takeForRun($handle, 7, 'fanatically', $this->pdo), 'another source');
        self::assertSame(ImportKeeps::GONE, $this->keeps()->takeForRun(str_repeat('a', 32), 7, 'enthusiast', $this->pdo), 'no such keep');
        self::assertSame(ImportKeeps::GONE, $this->keeps()->takeForRun('../x', 7, 'enthusiast', $this->pdo), 'not a handle');

        $keep = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        self::assertTrue($keep->exclusive);
        self::assertSame(ImportKeeps::BUSY, $this->keeps()->use($handle, 7, 'enthusiast', null, $this->pdo), 'nothing else uses it while a run holds it');
        $keep->release();

        $this->now += ImportKeeps::KEEP_SECONDS;
        self::assertSame(ImportKeeps::EXPIRED, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo), 'its 2 hours are up');
    }

    public function testAKeepMissingAnythingItNamesIsntUsed(): void
    {
        $handle = $this->kept();
        $this->pdo->exec('DROP TABLE ' . self::PREFIX . 'moon');
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo), 'a table gone');

        $this->pdo->exec('CREATE TABLE ' . self::PREFIX . 'moon (id INTEGER)');
        unlink($this->dir . '/' . self::BB);
        self::assertSame(ImportKeeps::MISSING, $this->keeps()->use($handle, 7, 'enthusiast', 4, $this->pdo), 'a file gone');
    }

    public function testCompareIsRefusedForAnotherAdminSourceOrRun(): void
    {
        $handle = $this->kept();

        self::assertSame(ImportKeeps::NOT_YOURS, $this->keeps()->use($handle, 8, 'enthusiast', 4, $this->pdo));
        self::assertSame(ImportKeeps::NOT_YOURS, $this->keeps()->use($handle, 7, 'codesort', 4, $this->pdo));
        self::assertSame(ImportKeeps::OTHER_RUN, $this->keeps()->use($handle, 7, 'enthusiast', 3, $this->pdo), 'run 3\'s Compare');

        $one = $this->keeps()->use($handle, 7, 'enthusiast', 4, $this->pdo);
        $two = $this->keeps()->use($handle, 7, 'enthusiast', 4, $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $one);
        self::assertInstanceOf(ImportKeep::class, $two, 'two users at once');
        self::assertFalse($one->exclusive);
        self::assertSame(ImportKeeps::BUSY, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo), 'a run waits for them');
        $one->release();
        $two->release();
    }

    public function testExpiryPassingWhileItsUsedRemovesNothingUntilItsDone(): void
    {
        $handle = $this->kept();
        $using  = $this->keeps()->use($handle, 7, 'enthusiast', 4, $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $using);

        $this->now += ImportKeeps::KEEP_SECONDS + 60;
        self::assertTrue($this->keeps()->hasExpired());
        $this->keeps()->removeExpired($this->pdo);
        $this->assertEverythingThere('still in use');
        self::assertSame([self::ZIP, self::BB], $this->keeps()->stillKept()['files'], 'and the sweeps leave it');
        self::assertSame(ImportKeeps::BUSY, $this->keeps()->forget($handle, 7, $this->pdo));

        $using->release();
        $this->keeps()->removeExpired($this->pdo);
        $this->assertAllGone('once it\'s let go of');
        self::assertFalse($this->keeps()->hasExpired());
        self::assertSame(['files' => [], 'prefixes' => []], $this->keeps()->stillKept());
        self::assertSame(['lstr_tmp_ffffffffffffffff_owned'], $this->pdo->query("SELECT name FROM sqlite_master WHERE name LIKE 'lstr_tmp_ffff%'")->fetchAll(PDO::FETCH_COLUMN), 'another upload\'s table stays');
        self::assertFileExists($this->dir . '/' . self::NEWZIP, 'a file it doesn\'t name stays');
    }

    public function testAKeepInTimeStaysThroughTheSweep(): void
    {
        $this->kept();
        $this->now += ImportKeeps::KEEP_SECONDS - 1;

        self::assertFalse($this->keeps()->hasExpired());
        $this->keeps()->removeExpired($this->pdo);
        $this->assertEverythingThere('a second to go');
        self::assertSame(['files' => [self::ZIP, self::BB], 'prefixes' => [self::PREFIX]], $this->keeps()->stillKept());
    }

    public function testForgetRemovesOnlyThisAdminsKeep(): void
    {
        $handle = $this->kept();

        self::assertSame(ImportKeeps::NOT_YOURS, $this->keeps()->forget($handle, 8, $this->pdo));
        $this->assertEverythingThere('another admin\'s Forget');

        self::assertSame(ImportKeeps::REMOVED, $this->keeps()->forget($handle, 7, $this->pdo));
        $this->assertAllGone('Forget');
        self::assertSame(ImportKeeps::GONE, $this->keeps()->forget($handle, 7, $this->pdo), 'nothing left');
        self::assertSame([], $this->keepFiles(), 'and no lock file made for it');
    }

    public function testNothingIsRemovedWhileASaveIsLeftOpen(): void
    {
        $handle = $this->kept();
        $this->pdo->beginTransaction();
        $this->pdo->failRollBack = true;

        self::assertSame(ImportKeeps::SAVE_OPEN, $this->keeps()->forget($handle, 7, $this->pdo));
        $this->now += ImportKeeps::KEEP_SECONDS;
        $this->keeps()->removeExpired($this->pdo);
        $this->assertEverythingThere('a DROP TABLE would commit the save');

        $this->now -= ImportKeeps::KEEP_SECONDS;
        $keep = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        self::assertTrue($this->keeps()->keepAfterRun($keep, 5, self::things([self::NEWZIP, self::BB]), $this->pdo));
        $this->assertEverythingThere('the replaced ZIP waits too');
        $record = $this->keeps()->read($handle);
        self::assertSame([self::ZIP, self::BB], $record['files'], 'so the record still names it');
        self::assertSame(5, $record['run']);
    }

    public function testARunHandsItOnAndItsTimeStartsAgainFromTheEnd(): void
    {
        $handle = $this->kept();
        $this->now += 3600;

        $keep = $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo);
        self::assertInstanceOf(ImportKeep::class, $keep);
        self::assertTrue($this->keeps()->handOn($keep, 9));
        self::assertSame(9, $this->keeps()->read($handle)['run'], 'it\'s the new run\'s from its start');

        $this->now += 600; // the run takes 10 minutes
        self::assertTrue($this->keeps()->keepAfterRun($keep, 9, self::things([self::NEWZIP, self::BB]), $this->pdo));
        self::assertFalse($keep->held(), 'its lock is let go of');

        $record = $this->keeps()->read($handle);
        self::assertSame(9, $record['run']);
        self::assertSame($this->now + ImportKeeps::KEEP_SECONDS, $record['expires']);
        self::assertSame([self::NEWZIP, self::BB], $record['files']);
        self::assertFileDoesNotExist($this->dir . '/' . self::ZIP, 'the ZIP it replaced is removed');
        self::assertFileExists($this->dir . '/' . self::NEWZIP);
        self::assertSame([self::PREFIX . 'moon', self::PREFIX . 'owned'], $this->tables());
        self::assertInstanceOf(ImportKeep::class, $this->keeps()->use($handle, 7, 'enthusiast', 9, $this->pdo));
        self::assertSame(ImportKeeps::OTHER_RUN, $this->keeps()->use($handle, 7, 'enthusiast', 4, $this->pdo), 'the old run\'s Compare can\'t use it now');
    }

    public function testARecordNamingAnythingElseIsNeverUsedOrFollowed(): void
    {
        file_put_contents($this->dir . '/secret.txt', 'keep me');
        $handle = str_repeat('b', 32);
        $record = ['admin' => 7, 'source' => 'enthusiast', 'run' => 4, 'connection' => 'sql_file', 'made' => $this->now,
            'expires' => $this->now - 1, 'files' => ['secret.txt'], 'prefix' => 'lstr_', 'tables' => ['admin_users']];
        file_put_contents($this->dir . '/import_keep_' . $handle . '.json', json_encode($record));
        file_put_contents($this->dir . '/import_keep_' . $handle . '.lock', '');
        $this->pdo->exec('CREATE TABLE lstr_admin_users (id INTEGER)');

        self::assertNull($this->keeps()->read($handle));
        self::assertSame(ImportKeeps::GONE, $this->keeps()->takeForRun($handle, 7, 'enthusiast', $this->pdo));
        self::assertSame(['files' => [], 'prefixes' => []], $this->keeps()->stillKept());
        self::assertSame(ImportKeeps::GONE, $this->keeps()->forget($handle, 7, $this->pdo));

        self::assertFileExists($this->dir . '/secret.txt');
        self::assertSame(['lstr_admin_users'], $this->pdo->query("SELECT name FROM sqlite_master WHERE name = 'lstr_admin_users'")->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([], $this->keepFiles(), 'only the record and its lock went');
    }

    public function testAdminPagesAndTheScheduledTaskRemoveWhatsRunOut(): void
    {
        // Application::removeExpiredImportKeeps(), as runAdmin() and public/cron.php run it,
        // on a site folder whose storage/cache is this test's own.
        $base  = $this->dir . DIRECTORY_SEPARATOR . 'site';
        $cache = $base . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
        mkdir($cache, 0777, true);
        $config = $base . DIRECTORY_SEPARATOR . 'app.php';
        file_put_contents($config, '<?php return [];');
        try {
            foreach ([self::ZIP, self::NEWZIP] as $name) {
                file_put_contents($cache . DIRECTORY_SEPARATOR . $name, 'x');
            }
            $then = $this->now - ImportKeeps::KEEP_SECONDS - 60;
            (new ImportKeeps($cache, static fn(): int => $then))->make(7, 'enthusiast', 'sql_file', self::things([self::ZIP]), $this->pdo)?->release();
            (new ImportKeeps($cache, fn(): int => $this->now))->make(7, 'codesort', 'live', ['files' => [self::NEWZIP], 'prefix' => null, 'tables' => []], $this->pdo)?->release();

            $app = new \Luster\Core\Application($base, $config);
            (new \ReflectionProperty(\Luster\Core\Database::class, 'pdo'))->setValue($app->getDatabase(), $this->pdo);
            $app->removeExpiredImportKeeps();

            self::assertSame([], $this->tables(), 'the run-out keep\'s tables');
            self::assertFileDoesNotExist($cache . DIRECTORY_SEPARATOR . self::ZIP);
            self::assertFileExists($cache . DIRECTORY_SEPARATOR . self::NEWZIP, 'a keep in its 2 hours stays');
            self::assertCount(2, glob($cache . DIRECTORY_SEPARATOR . 'import_keep_*') ?: []);

            // With nothing run out it never asks for the database: a site whose database is
            // down still shows its admin pages.
            $down = new \Luster\Core\Application($base, $config);
            $down->removeExpiredImportKeeps();
            self::assertFileExists($cache . DIRECTORY_SEPARATOR . self::NEWZIP);
        } finally {
            foreach (glob($cache . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            unlink($config);
            rmdir($cache);
            rmdir(dirname($cache));
            rmdir($base);
        }
    }

    public function testLeftoversGoOnlyOnceTheyreOld(): void
    {
        $handle = str_repeat('c', 32);
        $lock   = $this->dir . '/import_keep_' . $handle . '.lock';
        $half   = $this->dir . '/import_keep_' . $handle . '.json.tmp';
        file_put_contents($lock, '');
        file_put_contents($half, '{"adm');

        self::assertFalse($this->keeps()->hasExpired(), 'a keep being made right now');
        $this->keeps()->removeExpired($this->pdo);
        self::assertFileExists($lock);

        touch($lock, $this->now - 25 * 3600);
        touch($half, $this->now - 25 * 3600);
        self::assertTrue($this->keeps()->hasExpired());
        $this->keeps()->removeExpired($this->pdo);
        self::assertSame([], $this->keepFiles());
        $this->assertEverythingThere('a leftover names nothing');
    }
}
