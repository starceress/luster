<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ListingController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ListingRepo;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTableRename;
use Luster\Support\MemberTableRenameRefused;
use Luster\Support\MemberTablesBusy;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Change Table Prefix: ListingRepo::renameMemberTable() checks and renames under the
 * member-table lock, never undoes anything on a guess, and the page only calls a
 * rename a success when it's confirmed.
 *
 * The real repository and controller run on in-memory SQLite. TracingPdo makes a
 * statement fail before it runs (failOn/failWhen), or do its work and then fail
 * (beforeStatement runs it quietly first), the two ways a database error can go.
 * SQLite takes ALTER TABLE ... RENAME TO like MySQL; a NOCASE registry column stands
 * in for the installer's case-insensitive one (MySQL's own run is in
 * tests/RealDatabase/ChangeTablePrefixCheck.php).
 */
final class ChangeTablePrefixTest extends TestCase
{
    private const EDIT = 'https://luster.test/admin/listings/1/edit';

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private string $errorLog = '';

    private string|false $errorLogBefore = false;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        // Every failure here is on purpose, so it doesn't belong in the test output.
        $this->errorLog       = (string) tempnam(sys_get_temp_dir(), 'lstr_prefix_log_');
        $this->errorLogBefore = ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLogBefore);
        if (is_file($this->errorLog)) {
            unlink($this->errorLog);
        }
        if ($this->sessionBefore === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionBefore;
        }
    }

    // -------------------------------------------------------------------------
    // Fixture
    // -------------------------------------------------------------------------

    /** @return array{0: Application, 1: TracingPdo} */
    private function fixture(string $enthPrefix = '', bool $caseInsensitiveRegistry = false): array
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_prefix_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => $enthPrefix, 'app_url' => 'https://luster.test', 'db_name' => 'luster_test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $pdo  = TracingPdo::memory();
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $pdo);

        $nocase = $caseInsensitiveRegistry ? ' COLLATE NOCASE' : '';
        $pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, imagefile TEXT NULL,
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, dbtable TEXT NULL DEFAULT ''{$nocase},
            dbserver TEXT NOT NULL DEFAULT '', dbuser TEXT NOT NULL DEFAULT '', dbpassword TEXT NOT NULL DEFAULT '',
            dbdatabase TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
        $pdo->quiet("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT ''{$nocase},
            additional_info TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, upcoming INTEGER NOT NULL DEFAULT 0,
            trouble INTEGER NOT NULL DEFAULT 0, opened TEXT NULL)");
        $pdo->quiet("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->quiet("CREATE TABLE lstr_fanlisting_settings (
            fanlisting_id INTEGER PRIMARY KEY, listing_type TEXT NULL, description TEXT NULL, image TEXT NULL,
            form_url_join TEXT NOT NULL DEFAULT '', form_url_update TEXT NOT NULL DEFAULT '', form_url_reset TEXT NOT NULL DEFAULT '',
            form_url_codes_submit TEXT NOT NULL DEFAULT '', codes_submit_enabled INTEGER NOT NULL DEFAULT 1,
            db_host TEXT NOT NULL DEFAULT '', db_name TEXT NOT NULL DEFAULT '', db_user TEXT NOT NULL DEFAULT '', db_pass TEXT NOT NULL DEFAULT '')");
        $pdo->quiet("CREATE TABLE lstr_listing_lifecycle (
            fanlisting_id INTEGER PRIMARY KEY, lifecycle_status TEXT NOT NULL, archived_at TEXT NULL,
            legacy_upcoming INTEGER NOT NULL DEFAULT 0, legacy_trouble INTEGER NOT NULL DEFAULT 0,
            adopted_to_name TEXT NULL, adopted_to_url TEXT NULL, archive_note TEXT NULL)");
        $pdo->quiet("CREATE TABLE lstr_activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_user_id INTEGER NULL,
            action TEXT NOT NULL, description TEXT NOT NULL, ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NULL)");
        $pdo->statements = [];

        return [$app, $pdo];
    }

    private function enth(Application $app): bool
    {
        return (string) $app->getConfig()->get('enth_table_prefix', '') !== '';
    }

    /** A listing row; on the unprefixed layout $prefix is the table, on enth_ the table is $prefix . 'members'. */
    private function listing(Application $app, TracingPdo $pdo, string $prefix, string $title = 'Moon'): int
    {
        $sql = $this->enth($app)
            ? 'INSERT INTO enth_fanlistings (name, subject, dbprefix) VALUES (?, ?, ?)'
            : 'INSERT INTO owned (title, subject, dbtable) VALUES (?, ?, ?)';
        $pdo->prepare($sql)->execute([$title, $title, $prefix]);
        $id = (int) $pdo->lastInsertId();
        $pdo->statements = [];

        return $id;
    }

    /** A member table holding one fan, so a rename can be seen to keep them. */
    private static function memberTable(TracingPdo $pdo, string $table): void
    {
        // Both layouts' status columns, for the admin layout's pending count.
        $pdo->quiet("CREATE TABLE `{$table}` (id INTEGER PRIMARY KEY, email TEXT NOT NULL, pending INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 1)");
        $pdo->quiet("INSERT INTO `{$table}` (email) VALUES ('fan@example.test')");
    }

    /** @return list<string> Every table, sorted. */
    private static function tables(TracingPdo $pdo): array
    {
        $names = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);

        return array_map('strval', $names);
    }

    private function registry(Application $app, TracingPdo $pdo, int $id = 1): mixed
    {
        $sql = $this->enth($app)
            ? "SELECT dbprefix FROM enth_fanlistings WHERE id = {$id}"
            : "SELECT dbtable FROM owned WHERE listingid = {$id}";
        $row = $pdo->query($sql)->fetch(\PDO::FETCH_NUM);

        return $row === false ? false : $row[0];
    }

    private static function fans(TracingPdo $pdo, string $table): int
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }

    private function repo(Application $app): ListingRepo
    {
        return new ListingRepo($app->getDatabase(), $app->getConfig());
    }

    private function lockName(Application $app): string
    {
        return MemberTableClaims::for($app->getDatabase(), $app->getConfig())->lockName();
    }

    private function refusal(Application $app, int $id, string $expected, string $new): string
    {
        try {
            $this->repo($app)->renameMemberTable($id, $expected, $new);
        } catch (MemberTableRenameRefused $e) {
            return $e->getMessage();
        }
        self::fail('The rename should have been refused');
    }

    /** The registry's UPDATE, as ListingRepo prepares it. */
    private const SAVE = '/^UPDATE owned SET `dbtable` = :new/';

    private const RENAME = '/^ALTER TABLE `moon` RENAME TO `moon2`/';

    private const RENAME_BACK = '/^ALTER TABLE `moon2` RENAME TO `moon`/';

    private const EXISTS_CHECK = '/^SELECT 1 FROM `moon2?` LIMIT 0/';

    /** Only a rename confirmed done, or confirmed not done, gets those words. */
    private static function assertUnresolved(MemberTableRename $outcome): void
    {
        self::assertSame(MemberTableRename::NEEDS_ATTENTION, $outcome->outcome);
        $all = implode(' ', $outcome->lines);
        self::assertStringNotContainsString('Nothing was changed', $all);
        self::assertStringNotContainsString('is now `moon2` (it was', $all);
        self::assertStringContainsString('should be in `moon` or `moon2`', $all);
    }

    // -------------------------------------------------------------------------
    // Renaming
    // -------------------------------------------------------------------------

    public function testTheUnprefixedLayoutRenamesItsTableAndRecordsItUnderTheLock(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $lock    = $this->lockName($app);
        $whileHeld = [];
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $lock, &$whileHeld): void {
            if (preg_match('/^(SELECT `dbtable` FROM owned|SELECT 1 FROM|ALTER TABLE|UPDATE owned)/', $sql) === 1) {
                $whileHeld[] = in_array($lock, $pdo->locksHeld, true);
            }
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::RENAMED, $outcome->outcome);
        self::assertSame(['The member table is now `moon2` (it was `moon`).'], $outcome->lines);
        self::assertSame('moon2', $this->registry($app, $pdo));
        self::assertNotContains('moon', self::tables($pdo));
        self::assertSame(1, self::fans($pdo, 'moon2'));
        self::assertNotEmpty($whileHeld);
        self::assertNotContains(false, $whileHeld, 'every read, check, rename and save ran with the lock held');
        self::assertSame([], $pdo->locksHeld, 'and it was let go');
    }

    public function testTheEnthLayoutRenamesThePrefixedTableAndLeavesATableCalledJustThePrefixAlone(): void
    {
        [$app, $pdo] = $this->fixture('enth_');
        $id = $this->listing($app, $pdo, 'fl_');
        self::memberTable($pdo, 'fl_members');
        self::memberTable($pdo, 'fl_');

        $outcome = $this->repo($app)->renameMemberTable($id, 'fl_', 'fl2_');

        self::assertSame(MemberTableRename::RENAMED, $outcome->outcome);
        self::assertSame(['fl_members', 'fl2_members'], [$outcome->oldTable, $outcome->newTable]);
        self::assertSame('fl2_', $this->registry($app, $pdo));
        self::assertContains('fl2_members', self::tables($pdo));
        self::assertContains('fl_', self::tables($pdo));
        self::assertNotContains('fl_members', self::tables($pdo));
    }

    public function testABlankEnthPrefixIsRefusedAndAnUnrelatedMembersTableIsLeftAlone(): void
    {
        [$app, $pdo] = $this->fixture('enth_');
        $id = $this->listing($app, $pdo, '');
        self::memberTable($pdo, 'members');

        self::assertSame('This listing has no member storage name to rename.', $this->refusal($app, $id, '', 'fl2_'));
        self::assertContains('members', self::tables($pdo));
        self::assertNotContains('fl2_members', self::tables($pdo));
        self::assertSame('', $this->registry($app, $pdo));
        self::assertSame([], $pdo->statementsMatching('/ALTER TABLE|UPDATE enth_fanlistings/'));
    }

    /** @return array<string, array{0: \Closure(Application, TracingPdo): void, 1: string, 2: string, 3: string}> */
    public static function refusals(): array
    {
        $nothing = static function (): void {};

        return [
            'the old table is protected' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet("UPDATE owned SET dbtable = 'lstr_activity_log' WHERE listingid = 1");
                },
                'lstr_activity_log', 'moon2', '`lstr_activity_log` is a table Luster or Enthusiast needs',
            ],
            'the new table is protected' => [$nothing, 'moon', 'category', '`category` is a table Luster or Enthusiast needs'],
            'the new table is a staging copy' => [$nothing, 'moon', 'lstr_tmp_moon', '`lstr_tmp_moon` is a table Luster or Enthusiast needs'],
            'the old table is missing' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet('DROP TABLE moon');
                },
                'moon', 'moon2', "There's no member table called `moon`",
            ],
            'another listing shares the old table' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet("INSERT INTO owned (title, subject, dbtable) VALUES ('Moon Too', 'Moon Too', 'MOON')");
                },
                'moon', 'moon2', 'Other listings keep their members in `moon` too (Moon Too)',
            ],
            'the new table exists' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet('CREATE TABLE moon2 (id INTEGER)');
                },
                'moon', 'moon2', 'A table called `moon2` already exists.',
            ],
            'another listing uses the new name in other capitals' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet("INSERT INTO owned (title, subject, dbtable) VALUES ('Star', 'Star', 'Moon2')");
                },
                'moon', 'moon2', 'Another listing already uses the name `moon2`.',
            ],
            'the name changed since the page was opened' => [
                static function (Application $app, TracingPdo $pdo): void {
                    $pdo->quiet("UPDATE owned SET dbtable = 'moon_x' WHERE listingid = 1");
                    $pdo->quiet('CREATE TABLE moon_x (id INTEGER)');
                },
                'moon', 'moon2', 'changed since you opened this page',
            ],
            'a bad new name' => [$nothing, 'moon', 'moon-2', 'only have letters, numbers and underscores'],
            'a new name too long for MySQL' => [$nothing, 'moon', str_repeat('m', 65), 'is too long for a table name'],
            'only the capitals change' => [$nothing, 'moon', 'MOON', 'Only the capital letters would change'],
        ];
    }

    /**
     * @dataProvider refusals
     * @param \Closure(Application, TracingPdo): void $arrange
     */
    public function testEveryRefusalChangesNothing(\Closure $arrange, string $expected, string $new, string $says): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $arrange($app, $pdo);
        $tables   = self::tables($pdo);
        $recorded = $this->registry($app, $pdo);
        $pdo->statements = [];

        self::assertStringContainsString($says, $this->refusal($app, $id, $expected, $new));

        self::assertSame($tables, self::tables($pdo));
        self::assertSame($recorded, $this->registry($app, $pdo));
        self::assertSame([], $pdo->statementsMatching('/ALTER TABLE|UPDATE owned/'));
        self::assertSame([], $pdo->locksHeld);
    }

    public function testAListingThatIsGoneIsRefused(): void
    {
        [$app, $pdo] = $this->fixture();
        self::memberTable($pdo, 'moon');

        self::assertSame("This listing doesn't exist any more, so nothing was renamed.", $this->refusal($app, 7, 'moon', 'moon2'));
        self::assertContains('moon', self::tables($pdo));
    }

    public function testAnAnswerFromBeforeTheLockIsNotUsed(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        self::assertFalse($app->getDatabase()->tableExists('moon2'), 'asked, and kept, before the lock');
        $pdo->quiet('CREATE TABLE moon2 (id INTEGER)');

        self::assertSame('A table called `moon2` already exists.', $this->refusal($app, $id, 'moon', 'moon2'));
        self::assertSame([], $pdo->statementsMatching('/ALTER TABLE/'));
    }

    /** @return array<string, array{0: int|null}> */
    public static function lockRefusals(): array
    {
        return ['it timed out' => [0], 'it errored' => [null]];
    }

    /** @dataProvider lockRefusals */
    public function testWithoutTheLockNothingIsRenamed(?int $answer): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $pdo->lockAnswers[$this->lockName($app)] = $answer;

        try {
            $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');
            self::fail('It should be busy');
        } catch (MemberTablesBusy $e) {
            self::assertSame(MemberTablesBusy::MESSAGE, $e->getMessage());
        }

        self::assertSame([], $pdo->statementsMatching('/SELECT `dbtable`|SELECT 1 FROM|ALTER TABLE|UPDATE owned/'));
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon', self::tables($pdo));
    }

    // -------------------------------------------------------------------------
    // When the rename itself reports a problem
    // -------------------------------------------------------------------------

    /** @return array{0: Application, 1: TracingPdo, 2: int} */
    private function moon(bool $caseInsensitiveRegistry = false): array
    {
        [$app, $pdo] = $this->fixture('', $caseInsensitiveRegistry);
        $id = $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        $pdo->statements = [];

        return [$app, $pdo, $id];
    }

    /** Makes a statement do its work and then fail, once: what a lost reply looks like. */
    private static function succeedThenFail(TracingPdo $pdo, string $pattern, string $doing): void
    {
        $done = false;
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $pattern, $doing, &$done): void {
            if (!$done && preg_match($pattern, $sql) === 1) {
                $done = true;
                $pdo->quiet($doing);
                $pdo->failWhen = static fn(string $again): bool => $again === $sql;
            }
        };
    }

    public function testARenameThatFailsBeforeMovingAnythingChangedNothing(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $pdo->failOn = self::RENAME;

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::NOTHING_CHANGED, $outcome->outcome);
        self::assertSame([
            'The database refused to rename the table.',
            'Nothing was changed: the member table is still `moon`.',
        ], $outcome->lines);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertSame([], $pdo->statementsMatching('/^UPDATE owned/'));
    }

    public function testARenameThatWorkedButReportedAnErrorIsRecorded(): void
    {
        [$app, $pdo, $id] = $this->moon();
        self::succeedThenFail($pdo, self::RENAME, 'ALTER TABLE moon RENAME TO moon2');

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::RENAMED, $outcome->outcome);
        self::assertSame('moon2', $this->registry($app, $pdo));
        self::assertSame(1, self::fans($pdo, 'moon2'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unclearRenames(): array
    {
        return [
            'both tables afterwards' => ['CREATE TABLE moon2 (id INTEGER)', 'found `moon` and found `moon2`'],
            'neither table afterwards' => ['DROP TABLE moon', "didn't find `moon` and didn't find `moon2`"],
        ];
    }

    /** @dataProvider unclearRenames */
    public function testARenameErrorThatLeavesAnUnclearStateIsReportedAndNothingElseIsTried(string $doing, string $saw): void
    {
        [$app, $pdo, $id] = $this->moon();
        self::succeedThenFail($pdo, self::RENAME, $doing);

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString($saw, $outcome->lines[0]);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertSame([], $pdo->statementsMatching('/^UPDATE owned|' . substr(self::RENAME_BACK, 2, -1) . '/'));
    }

    public function testARenameErrorThatCantBeCheckedIsReported(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $renameSeen = false;
        $pdo->failWhen = static function (string $sql) use (&$renameSeen): bool {
            if (preg_match(self::RENAME, $sql) === 1) {
                $renameSeen = true;
                return true;
            }
            return $renameSeen && preg_match(self::EXISTS_CHECK, $sql) === 1;
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString("couldn't check `moon` and couldn't check `moon2`", $outcome->lines[0]);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertSame([], $pdo->statementsMatching('/^UPDATE owned/'));
    }

    // -------------------------------------------------------------------------
    // When recording the new name reports a problem
    // -------------------------------------------------------------------------

    public function testASaveThatWorkedButReportedAnErrorIsNotUndone(): void
    {
        [$app, $pdo, $id] = $this->moon();
        self::succeedThenFail($pdo, self::SAVE, "UPDATE owned SET dbtable = 'moon2' WHERE listingid = 1");

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::RENAMED, $outcome->outcome);
        self::assertSame('moon2', $this->registry($app, $pdo));
        self::assertContains('moon2', self::tables($pdo));
        self::assertSame([], $pdo->statementsMatching(self::RENAME_BACK));
    }

    public function testASaveThatDidNothingRenamesTheTableBackAndChecks(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $pdo->failOn = self::SAVE;

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::NOTHING_CHANGED, $outcome->outcome);
        self::assertSame([
            "Luster couldn't save the new name on the listing, so it renamed the table back.",
            'Nothing was changed: the member table is still `moon`.',
        ], $outcome->lines);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertSame(1, self::fans($pdo, 'moon'));
        self::assertNotContains('moon2', self::tables($pdo));
    }

    public function testAListingRemovedBeforeTheSaveLeavesTheTableWhereItIs(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (preg_match(self::SAVE, $sql) === 1) {
                $pdo->quiet('DELETE FROM owned WHERE listingid = 1');
            }
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString('the listing is gone', $outcome->lines[0]);
        self::assertContains('moon2', self::tables($pdo));
        self::assertSame([], $pdo->statementsMatching(self::RENAME_BACK));
    }

    /** @return array<string, array{0: bool, 1: string}> */
    public static function otherWriters(): array
    {
        return [
            'another name' => [false, 'moon_elsewhere'],
            'only other capitals, on a case-insensitive column' => [true, 'MOON'],
        ];
    }

    /** @dataProvider otherWriters */
    public function testANameChangedByAnotherWriterBeforeTheSaveIsKept(bool $caseInsensitive, string $theirs): void
    {
        [$app, $pdo, $id] = $this->moon($caseInsensitive);
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $theirs): void {
            if (preg_match(self::SAVE, $sql) === 1) {
                $pdo->quiet("UPDATE owned SET dbtable = '{$theirs}' WHERE listingid = 1");
            }
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString("the listing's member storage name is now `{$theirs}`", $outcome->lines[0]);
        self::assertSame($theirs, $this->registry($app, $pdo), 'their value is kept, byte for byte');
        self::assertContains('moon2', self::tables($pdo));
        self::assertSame([], $pdo->statementsMatching(self::RENAME_BACK));
    }

    public function testASaveErrorWhoseResultCantBeReadBackIsReportedAndNotUndone(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $saveSeen = false;
        $pdo->failWhen = static function (string $sql) use (&$saveSeen): bool {
            if (preg_match(self::SAVE, $sql) === 1) {
                $saveSeen = true;
                return true;
            }
            return $saveSeen && str_starts_with($sql, 'SELECT `dbtable` FROM owned');
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString("couldn't read the listing's member storage name back", $outcome->lines[0]);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon2', self::tables($pdo));
        self::assertSame([], $pdo->statementsMatching(self::RENAME_BACK));
    }

    // -------------------------------------------------------------------------
    // When renaming back reports a problem
    // -------------------------------------------------------------------------

    public function testARenameBackThatFailsIsReported(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $pdo->failWhen = static fn(string $sql): bool => preg_match(self::SAVE, $sql) === 1 || preg_match(self::RENAME_BACK, $sql) === 1;

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString("didn't find `moon` and found `moon2`", $outcome->lines[0]);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon2', self::tables($pdo));
    }

    public function testARenameBackThatWorkedButReportedAnErrorIsCheckedAndSaysNothingChanged(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $pdo->failOn = self::SAVE;
        self::succeedThenFail($pdo, self::RENAME_BACK, 'ALTER TABLE moon2 RENAME TO moon');

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::NOTHING_CHANGED, $outcome->outcome);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertSame(1, self::fans($pdo, 'moon'));
    }

    public function testARenameBackThatCantBeCheckedIsReported(): void
    {
        [$app, $pdo, $id] = $this->moon();
        $backSeen = false;
        $pdo->failWhen = static function (string $sql) use (&$backSeen): bool {
            if (preg_match(self::SAVE, $sql) === 1) {
                return true;
            }
            if (preg_match(self::RENAME_BACK, $sql) === 1) {
                $backSeen = true;
                return false;
            }
            return $backSeen && preg_match(self::EXISTS_CHECK, $sql) === 1;
        };

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertUnresolved($outcome);
        self::assertStringContainsString("couldn't check `moon` and couldn't check `moon2`", $outcome->lines[0]);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon', self::tables($pdo));
    }

    public function testAfterARenameThatReportedAnErrorTheRenameBackIsCheckedFreshly(): void
    {
        [$app, $pdo, $id] = $this->moon();
        // The first rename works but reports an error (so the tables are looked at
        // then), the save fails, and the rename back works: what's there at the end
        // has to be looked at again, not remembered from the first look.
        $renamed = false;
        $pdo->beforeStatement = static function (string $sql) use ($pdo, &$renamed): void {
            if (!$renamed && preg_match(self::RENAME, $sql) === 1) {
                $renamed = true;
                $pdo->quiet('ALTER TABLE moon RENAME TO moon2');
            }
        };
        $pdo->failWhen = static fn(string $sql): bool => preg_match(self::RENAME, $sql) === 1 || preg_match(self::SAVE, $sql) === 1;

        $outcome = $this->repo($app)->renameMemberTable($id, 'moon', 'moon2');

        self::assertSame(MemberTableRename::NOTHING_CHANGED, $outcome->outcome);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon', self::tables($pdo));
        self::assertNotContains('moon2', self::tables($pdo));
    }

    // -------------------------------------------------------------------------
    // The page
    // -------------------------------------------------------------------------

    private static function defineBase(): void
    {
        if (!defined('LUSTER_BASE')) {
            define('LUSTER_BASE', dirname(__DIR__, 2));
        }
    }

    /** @param array<string, string> $post */
    private function post(Application $app, array $post, int $id = 1): Response
    {
        return (new ListingController($app))->editPrefix(new Request([], $post + [
            'new_prefix' => 'moon2', 'confirm_prefix' => 'moon2', 'expected_prefix' => 'moon',
        ], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []), ['id' => (string) $id]);
    }

    private function show(Application $app, int $id = 1): Response
    {
        return (new ListingController($app))->editPrefix(new Request([], [], ['REQUEST_METHOD' => 'GET'], [], []), ['id' => (string) $id]);
    }

    /** @return list<array{0: string, 1: string}> action, description */
    private static function activity(TracingPdo $pdo): array
    {
        return array_map(
            static fn(array $r): array => [(string) $r[0], (string) $r[1]],
            $pdo->query('SELECT action, description FROM lstr_activity_log ORDER BY id')->fetchAll(\PDO::FETCH_NUM),
        );
    }

    private static function text(Response $response): string
    {
        return html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testARenameDoneGoesBackToEditWithTheTablesNamedAndLogged(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();

        $response = $this->post($app, []);

        self::assertSame(self::EDIT, $response->getRedirectUrl());
        self::assertSame('The member table is now "moon2" (it was "moon").', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame([['listing.prefix_changed', 'Renamed the member table for listing #1: moon → moon2']], self::activity($pdo));
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testNothingChangedShowsTheFormAgainWithoutSuccess(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->failOn = self::SAVE;

        $response = $this->post($app, []);
        $text     = self::text($response);

        self::assertNull($response->getRedirectUrl());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame([], self::activity($pdo));
        self::assertStringContainsString("The table wasn't renamed.", $text);
        self::assertStringContainsString('Nothing was changed: the member table is still `moon`.', $text);
        self::assertStringContainsString('value="moon2"', $response->getBody(), 'what was typed stays');
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testNeedsAttentionShowsWhatWasSeenAndIsLoggedButNeverAsASuccess(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (preg_match(self::SAVE, $sql) === 1) {
                $pdo->quiet("UPDATE owned SET dbtable = 'moon_elsewhere' WHERE listingid = 1");
            }
        };

        $response = $this->post($app, []);
        $text     = self::text($response);

        self::assertNull($response->getRedirectUrl());
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertStringContainsString("Luster couldn't confirm what happened.", $text);
        self::assertStringContainsString("the listing's member storage name is now `moon_elsewhere`", $text);
        self::assertStringNotContainsString('Nothing was changed', $text);
        $activity = self::activity($pdo);
        self::assertCount(1, $activity);
        self::assertSame('listing.prefix_change_unresolved', $activity[0][0]);
        self::assertStringContainsString('(moon → moon2) needs a look', $activity[0][1]);
        self::assertStringContainsString('value="moon_elsewhere"', $response->getBody(), 'the page shows the name as it is now');
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testWhatToCheckIsShownEvenWhenTheActivityLogCantBeWritten(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->failWhen = static fn(string $sql): bool => preg_match(self::SAVE, $sql) === 1
            || preg_match(self::RENAME_BACK, $sql) === 1
            || str_starts_with(ltrim($sql), 'INSERT INTO lstr_activity_log');

        $response = $this->post($app, []);
        $text     = self::text($response);

        self::assertSame(200, $response->getStatus());
        self::assertStringContainsString("Luster couldn't confirm what happened.", $text);
        self::assertStringContainsString("didn't find `moon` and found `moon2`", $text);
        self::assertStringContainsString('should be in `moon` or `moon2`', $text);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertContains('moon2', self::tables($pdo));
        self::assertStringContainsString("the Activity Log line couldn't be saved", (string) file_get_contents($this->errorLog));
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testARenameDoneIsStillReportedWhenTheActivityLogCantBeWritten(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->failWhen = static fn(string $sql): bool => str_starts_with(ltrim($sql), 'INSERT INTO lstr_activity_log');

        $response = $this->post($app, []);

        self::assertSame(self::EDIT, $response->getRedirectUrl());
        self::assertSame('The member table is now "moon2" (it was "moon").', $_SESSION['lstr_flash_success'] ?? null);
        self::assertSame('moon2', $this->registry($app, $pdo));
        self::assertStringContainsString('Renamed the member table for listing #1: moon → moon2', (string) file_get_contents($this->errorLog));
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testAnUnexpectedErrorSaysNothingWasChecked(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->failWhen = static fn(string $sql): bool => str_starts_with($sql, 'SELECT `dbtable` FROM owned');

        $text = self::text($this->post($app, []));

        self::assertStringContainsString("Something went wrong while renaming, and Luster couldn't check what happened.", $text);
        self::assertStringNotContainsString('Nothing was changed', $text);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame([], self::activity($pdo));
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testBusyAndRefusedShowTheirMessageWithWhatWasTyped(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->moon();
        $pdo->lockAnswers[$this->lockName($app)] = 0;

        $busy = $this->post($app, []);

        self::assertStringContainsString(MemberTablesBusy::MESSAGE, self::text($busy));
        self::assertStringContainsString('value="moon2"', $busy->getBody());

        $pdo->lockAnswers = [];
        $refused = $this->post($app, ['expected_prefix' => 'something_else']);

        self::assertStringContainsString("This listing's member storage name changed since you opened this page.", self::text($refused));
        self::assertSame('moon', $this->registry($app, $pdo));
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
        self::assertSame([], self::activity($pdo));
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testThePageSendsTheNameItShowsAndWarnsAboutAMissingTable(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->fixture();
        $this->listing($app, $pdo, 'moon');

        $body = $this->show($app)->getBody();

        self::assertStringContainsString('name="expected_prefix" value="moon"', $body);
        self::assertStringContainsString('the member table', $body);
        self::assertStringContainsString('<code>moon</code>', $body);
        self::assertStringContainsString('could not be found', $body);
        self::assertWarningStays($body, 'callout-err', 'the member table <code>moon</code> could not be found, so there\'s nothing to rename.');

        self::memberTable($pdo, 'moon');
        self::assertStringNotContainsString('could not be found', $this->show($app)->getBody());
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testTheEnthPageNamesThePrefixedTable(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->fixture('enth_');
        $this->listing($app, $pdo, 'fl_');
        self::memberTable($pdo, 'members');

        $body = $this->show($app)->getBody();

        self::assertStringContainsString('<code>fl_members</code>', $body);
        self::assertStringContainsString('could not be found', $body, 'the table called members is not this listing\'s');
        self::assertStringContainsString('makes the table <code>fl2_members</code>', $body);

        self::memberTable($pdo, 'fl_members');
        $body = $this->show($app)->getBody();
        self::assertStringNotContainsString('could not be found', $body);
        self::assertStringContainsString('Its member table is <code>fl_members</code>', $body);
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testTheEnthPageForABlankPrefixSaysThereIsNoName(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->fixture('enth_');
        $this->listing($app, $pdo, '');
        self::memberTable($pdo, 'members');

        $body = html_entity_decode($this->show($app)->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertStringContainsString("this listing has no member storage name, so there's no member table to rename.", $body);
        self::assertStringNotContainsString('could not be found', $body, 'the table called members is not this listing\'s');
        self::assertStringNotContainsString('Its member table is', $body);
        self::assertWarningStays($body, 'callout-err', "this listing has no member storage name, so there's no member table to rename.");
    }

    /** @runInSeparateProcess The admin layout needs LUSTER_BASE. */
    public function testThePageSaysWhenItCouldntCheckForTheTable(): void
    {
        self::defineBase();
        [$app, $pdo] = $this->fixture();
        $this->listing($app, $pdo, 'moon');
        self::memberTable($pdo, 'moon');
        // The page's own check fails; the admin layout's, after it, works.
        $pdo->failOn    = '/^SELECT 1 FROM `moon`/';
        $pdo->failTimes = 1;

        $body = html_entity_decode($this->show($app)->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertWarningStays($body, 'callout-warn', "Luster couldn't check whether the member table <code>moon</code> is there.");
        self::assertStringNotContainsString('could not be found', $body, 'not a guess that it\'s missing');
    }

    /**
     * The warning about the member table is a callout that stays on the page, never an
     * .alert (admin.js turns those into a toast that fades away).
     */
    private static function assertWarningStays(string $body, string $kind, string $words): void
    {
        self::assertMatchesRegularExpression(
            '#<div class="callout ' . $kind . '" role="status">\s*<svg\b.*?</svg>\s*<div><strong>Warning:</strong> ' . preg_quote($words, '#') . '</div>#s',
            $body,
        );
        self::assertStringNotContainsString('class="alert', $body);
    }
}
