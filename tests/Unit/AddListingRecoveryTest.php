<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Admin\ListingController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ListingLifecycleRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\MemberRepo;
use Luster\Support\MemberStorageUnavailable;
use Luster\Support\MemberTableClaims;
use Luster\Support\MemberTablesBusy;
use Luster\Support\MemberTableSetup;
use Luster\Support\NewListingSetup;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * A listing that Add Listing couldn't finish gets finished, not undone: every step
 * still runs, Luster reads back what it meant to save, and the owner lands on Edit
 * with one line per missing piece and a way to make the member table.
 *
 * The real controller and repositories run on in-memory SQLite, with TracingPdo
 * failing each step in turn. Field names and table names are the same on MySQL; the
 * MySQL-only upsert is run as SQLite's.
 */
final class AddListingRecoveryTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const REPORT   = 'lstr_flash_listing_setup:1';
    private const EDIT     = 'https://luster.test/admin/listings/1/edit';
    private const LISTINGS = 'https://luster.test/admin/listings';

    /** @var array<string,mixed>|null */
    private ?array $sessionBefore = null;

    private string $errorLog = '';

    private string|false $errorLogBefore = false;

    protected function setUp(): void
    {
        $this->sessionBefore = $_SESSION ?? null;
        $_SESSION = ['lstr_admin_id' => 1];

        // Every failure here is on purpose, so it doesn't belong in the test output.
        $this->errorLog       = (string) tempnam(sys_get_temp_dir(), 'lstr_add_recovery_log_');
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

    /** @return array{0: Application, 1: TracingPdo} */
    private function fixture(string $enthPrefix = ''): array
    {
        $cfgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_add_recovery_' . uniqid('', true) . '.php';
        file_put_contents($cfgPath, '<?php return ' . var_export(['enth_table_prefix' => $enthPrefix, 'app_url' => 'https://luster.test'], true) . ';');
        $app = new Application(dirname(__DIR__, 2), $cfgPath);
        unlink($cfgPath);

        $pdo = TracingPdo::memory();
        $pdo->upsertKey = 'fanlisting_id';
        $prop = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($app->getDatabase(), $pdo);

        // dbtable allows NULL here because some older installs' does.
        $pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, imagefile TEXT NULL,
            catid TEXT NOT NULL DEFAULT '', category_id INTEGER NULL, opened TEXT NULL, dbtable TEXT NULL DEFAULT '',
            dbserver TEXT NOT NULL DEFAULT '', dbuser TEXT NOT NULL DEFAULT '', dbpassword TEXT NOT NULL DEFAULT '',
            dbdatabase TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT '')");
        $pdo->quiet("CREATE TABLE enth_fanlistings (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', dbprefix TEXT NOT NULL DEFAULT '',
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

    private function listingRepo(Application $app): ListingRepo
    {
        return new ListingRepo($app->getDatabase(), $app->getConfig());
    }

    /** A listing row with no setup done. Pass null for a NULL dbtable. */
    private function listing(TracingPdo $pdo, string $subject = 'Moon', ?string $dbtable = ''): int
    {
        $pdo->prepare('INSERT INTO owned (title, subject, dbtable) VALUES (?, ?, ?)')->execute([$subject, $subject, $dbtable]);
        $id = (int) $pdo->lastInsertId();
        $pdo->statements = [];
        return $id;
    }

    /** @param list<string> $names */
    private function defineFields(Application $app, int $id, array $names): void
    {
        (new FieldRepo($app->getDatabase(), $app->getConfig()))->saveFields($id, array_map(
            static fn(string $name): array => ['name' => $name, 'label' => $name, 'type' => 'text', 'required' => false, 'options' => ''],
            $names,
        ));
    }

    /** @return list<string> */
    private function tableColumns(TracingPdo $pdo, string $table): array
    {
        return array_column($pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll(), 'name');
    }

    private function dbtable(TracingPdo $pdo, int $id = 1): mixed
    {
        $row = $pdo->query("SELECT dbtable FROM owned WHERE listingid = {$id}")->fetch();
        return $row === false ? false : $row['dbtable'];
    }

    private function tableExists(TracingPdo $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** Nothing was dropped, which is the rule whichever way an attempt goes. */
    private static function assertNoDrops(TracingPdo $pdo): void
    {
        self::assertSame([], $pdo->statementsMatching('/\bDROP\b/i'));
    }

    // -------------------------------------------------------------------------
    // Provisioning: the name, and never taking over a table
    // -------------------------------------------------------------------------

    public function testAnotherListingsRecordedNameIsNotReusedEvenIfItsTableIsGone(): void
    {
        [$app, $pdo] = $this->fixture();
        $other = $this->listing($pdo, 'Other', 'moon');
        $new   = $this->listing($pdo);

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame('moon_2', $setup->madeTable);
        self::assertSame(MemberTableSetup::MADE, $setup->outcome);
        self::assertSame('moon', $this->dbtable($pdo, $other), 'the other listing keeps its name');
        self::assertSame('moon_2', $this->dbtable($pdo, $new));
        self::assertFalse($this->tableExists($pdo, 'moon'), "a table was not made under the other listing's name");
    }

    public function testATableThatDiffersOnlyInCaseIsNeverTakenOver(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->quiet("CREATE TABLE Moon (email TEXT PRIMARY KEY)");
        $pdo->quiet("INSERT INTO Moon (email) VALUES ('fan@x.test')");
        $new = $this->listing($pdo);

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'moon');

        self::assertSame('moon_2', $setup->madeTable);
        self::assertSame([], $pdo->statementsMatching('/CREATE TABLE `moon`/'), 'not even tried, for a server that keeps the two apart');
        self::assertSame(['email'], $this->tableColumns($pdo, 'Moon'), 'the old table is as it was');
        self::assertSame('fan@x.test', $pdo->query('SELECT email FROM Moon')->fetchColumn());
    }

    public function testAnotherListingsNameInOtherCapitalsIsAlsoClaimed(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo, 'Other', 'MOON');
        $new = $this->listing($pdo);

        self::assertSame('moon_2', $this->listingRepo($app)->provisionMemberTable($new, 'Moon')->madeTable);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function protectedNames(): array
    {
        return [
            'Enthusiast settings' => ['settings', 'settings_2'],
            "Enthusiast's registry" => ['Owned', 'owned_2'],
            "Luster's own, where a number can't help" => ['lstr admin', 'listing_lstr_admin'],
        ];
    }

    /** @dataProvider protectedNames */
    public function testAProtectedNameIsNeverUsed(string $subject, string $expected): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo, $subject);

        self::assertSame($expected, $this->listingRepo($app)->provisionMemberTable($new, $subject)->madeTable);
        self::assertTrue($this->tableExists($pdo, $expected));
    }

    /** @return array<string, array{0: string}> */
    public static function earlyReads(): array
    {
        return [
            'the list of tables'   => ['/sqlite_master/'],
            'the recorded names'   => ['/SELECT dbtable FROM owned WHERE dbtable IS NOT NULL/'],
            "the listing's fields" => ['/AS field_info/'],
        ];
    }

    /** @dataProvider earlyReads */
    public function testAFailedReadBeforeCreatingMakesNothing(string $failing): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->failOn = $failing;

        try {
            $this->listingRepo($app)->provisionMemberTable($new, 'Moon');
            self::fail('It should refuse');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Simulated failure', $e->getMessage());
        }

        self::assertSame([], $pdo->statementsMatching('/CREATE TABLE/'));
        self::assertSame([], $pdo->statementsMatching('/UPDATE owned/'));
        self::assertSame('', $this->dbtable($pdo, $new));
    }

    public function testANameTakenAtTheLastMomentPicksAgain(): void
    {
        [$app, $pdo] = $this->fixture();
        $new  = $this->listing($pdo);
        $done = false;
        $pdo->beforeStatement = static function (string $sql) use ($pdo, &$done): void {
            if (!$done && str_contains($sql, 'CREATE TABLE `moon`')) {
                $done = true;
                $pdo->quiet("CREATE TABLE moon (email TEXT PRIMARY KEY)");
                $pdo->quiet("INSERT INTO moon (email) VALUES ('raced@x.test')");
            }
        };

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame('moon_2', $setup->madeTable);
        self::assertSame('moon_2', $this->dbtable($pdo, $new));
        self::assertSame('raced@x.test', $pdo->query('SELECT email FROM moon')->fetchColumn(), 'never adopted');
        self::assertSame(['email'], $this->tableColumns($pdo, 'moon'));
    }

    public function testACreateNeverUsesIfNotExists(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listingRepo($app)->provisionMemberTable($this->listing($pdo), 'Moon');

        self::assertCount(1, $pdo->statementsMatching('/CREATE TABLE/'));
        self::assertSame([], $pdo->statementsMatching('/IF NOT EXISTS/'));
    }

    public function testACreateThatFailsForAnotherReasonStopsAndRecordsNothing(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->failOn = '/CREATE TABLE/';

        try {
            $this->listingRepo($app)->provisionMemberTable($new, 'Moon');
            self::fail('It should refuse');
        } catch (\RuntimeException) {
        }

        self::assertCount(1, $pdo->statementsMatching('/CREATE TABLE/'), 'not retried under another name');
        self::assertSame('', $this->dbtable($pdo, $new));
    }

    public function testOnTheEnthLayoutItDoesNothing(): void
    {
        [$app, $pdo] = $this->fixture('enth_');

        self::assertNull($this->listingRepo($app)->provisionMemberTable(1, 'Moon'));
        self::assertSame([], $pdo->statements);
    }

    // -------------------------------------------------------------------------
    // Provisioning: the lock shared with imports
    // -------------------------------------------------------------------------

    private function claimsLock(Application $app): string
    {
        return MemberTableClaims::for($app->getDatabase(), $app->getConfig())->lockName();
    }

    public function testPickingCreatingAndRecordingAllHappenUnderTheLock(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $this->defineFields($app, $new, ['fave']);
        $lock = $this->claimsLock($app);
        $pdo->statements = [];
        $seen = [];
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $lock, &$seen): void {
            foreach (['sqlite_master', 'SELECT dbtable FROM owned WHERE dbtable', 'CREATE TABLE', 'ADD COLUMN', 'UPDATE owned SET dbtable'] as $step) {
                if (str_contains($sql, $step)) {
                    $seen[$step] = in_array($lock, $pdo->locksHeld, true);
                }
            }
        };

        $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(array_fill_keys(['sqlite_master', 'SELECT dbtable FROM owned WHERE dbtable', 'CREATE TABLE', 'ADD COLUMN', 'UPDATE owned SET dbtable'], true), $seen);
        self::assertSame([], $pdo->locksHeld, 'let go afterwards');
    }

    public function testTheLockIsLetGoWhenSomethingFails(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->failOn = '/CREATE TABLE/';

        try {
            $this->listingRepo($app)->provisionMemberTable($new, 'Moon');
            self::fail('It should refuse');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $pdo->locksHeld);
    }

    /** @return array<string, array{0: ?int}> */
    public static function lockRefusals(): array
    {
        return ['it timed out' => [0], 'it errored' => [null]];
    }

    /** @dataProvider lockRefusals */
    public function testWithoutTheLockNothingIsMade(?int $answer): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->lockAnswers[$this->claimsLock($app)] = $answer;

        try {
            $this->listingRepo($app)->provisionMemberTable($new, 'Moon');
            self::fail('It should refuse');
        } catch (MemberTablesBusy $e) {
            self::assertSame(MemberTablesBusy::MESSAGE, $e->getMessage());
        }

        self::assertSame([], $pdo->statementsMatching('/sqlite_master|CREATE TABLE|UPDATE owned/'));
    }

    public function testFinishWhileSomethingElseHasTheLockSaysToTryAgain(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);
        $pdo->lockAnswers[$this->claimsLock($app)] = 0;

        self::assertSame(self::EDIT, $this->finish($app)->getRedirectUrl());
        self::assertSame(MemberTablesBusy::MESSAGE, $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame('', $this->dbtable($pdo));
    }

    public function testAddListingWhileSomethingElseHasTheLockStillAddsTheListing(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->lockAnswers[$this->claimsLock($app)] = 0;

        self::assertLandedOnEditWithReport($this->addListing($app), [NewListingSetup::NO_TABLE]);
        self::assertSame(['listing_type' => 'clique', 'description' => 'All about the moon'], $this->settingsRow($pdo));
    }

    public function testTwoInstallsOnOneServerHaveTheirOwnLock(): void
    {
        [$app] = $this->fixture();
        $db    = $app->getDatabase();

        self::assertNotSame((new MemberTableClaims($db, 'one'))->lockName(), (new MemberTableClaims($db, 'two'))->lockName());
    }

    // -------------------------------------------------------------------------
    // Provisioning: the fields the listing already has
    // -------------------------------------------------------------------------

    public function testFieldsGetTheColumnsTheMapWillGiveThem(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $this->defineFields($app, $new, ['fave', 'name', '123']);

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertTrue($setup->isComplete());
        self::assertSame(['fave', 'additional_name', '123'], array_slice($this->tableColumns($pdo, 'moon'), 9));
        $fields = new FieldRepo($app->getDatabase(), $app->getConfig());
        self::assertSame(
            ['fave' => 'fave', 'name' => 'additional_name', '123' => '123'],
            $fields->fieldColumns('moon', $fields->getFieldsForListing($new)),
            'the same answer Join and the Members page get',
        );
    }

    /** @return array<string, array{0: list<string>, 1: list<string>, 2: list<string>}> */
    public static function collidingFields(): array
    {
        return [
            'name beside additional_name'   => [['name', 'additional_name'], ['additional_name'], ['name']],
            'Fave beside fave'              => [['Fave', 'fave', 'colour'], ['colour'], ['Fave', 'fave']],
        ];
    }

    /**
     * @dataProvider collidingFields
     * @param list<string> $fields
     * @param list<string> $columns
     * @param list<string> $left
     */
    public function testACollisionIsPartialSetupAndKeepsEveryDefinition(array $fields, array $columns, array $left): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $this->defineFields($app, $new, $fields);

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame($columns, array_slice($this->tableColumns($pdo, 'moon'), 9));
        self::assertSame($left, $setup->fieldsWithoutColumn);
        self::assertFalse($setup->isComplete());
        self::assertSame('The member table was made, but setup is only partly finished.', $setup->summary());
        self::assertStringContainsString('These fields have nowhere to save answers: ' . implode(', ', $left) . '.', implode(' ', $setup->lines()));
        self::assertSame($fields, array_column(
            array_map(static fn($f): array => ['name' => $f->name], (new FieldRepo($app->getDatabase(), $app->getConfig()))->getFieldsForListing($new)),
            'name',
        ), 'every definition is still there');
    }

    public function testAColumnThatFailsIsReportedAndTheRestStillGetTheirs(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $this->defineFields($app, $new, ['fave', 'colour']);
        $pdo->statements = [];
        $pdo->failOn = '/ADD COLUMN `fave`/';

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::MADE, $setup->outcome);
        self::assertSame(['fave'], $setup->fieldsWithoutColumn);
        self::assertSame(['colour'], array_slice($this->tableColumns($pdo, 'moon'), 9));
        self::assertSame('moon', $this->dbtable($pdo, $new));
        self::assertStringContainsString("the field 'fave' failed", $setup->logLines[0]);
    }

    public function testJoinWithAnswersWorksAfterFinishingSetup(): void
    {
        $fields = serialize([
            ['name' => 'fave', 'label' => 'Fave', 'type' => 'text', 'required' => false, 'options' => ''],
            ['name' => 'name', 'label' => 'Nickname', 'type' => 'text', 'required' => false, 'options' => ''],
        ]);

        $r = $this->runOne([
            'layout' => 'owned',
            'steps'  => [
                ['do' => 'sql', 'sql' => "UPDATE owned SET additional = '" . $fields . "' WHERE listingid = 1"],
                ['do' => 'blank_member_table'],
                ['do' => 'finish_setup'],
                ['do' => 'read', 'sql' => 'SELECT dbtable FROM owned WHERE listingid = 1'],
                ['do' => 'join', 'email' => 'new@x.test', 'post' => ['field_fave' => 'Blue', 'field_name' => 'Moony']],
                ['do' => 'read', 'sql' => 'SELECT email, fave, additional_name FROM the_moon_fl'],
            ],
        ]);

        self::assertNull($r['error']);
        self::assertSame([['dbtable' => 'the_moon_fl']], $r['reads'][0]);
        self::assertSame([['email' => 'new@x.test', 'fave' => 'Blue', 'additional_name' => 'Moony']], $r['reads'][1]);
    }

    // -------------------------------------------------------------------------
    // Provisioning: recording it
    // -------------------------------------------------------------------------

    public function testANullDbtableIsTreatedLikeABlankOne(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo, 'Moon', null);

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::MADE, $setup->outcome);
        self::assertSame('moon', $this->dbtable($pdo, $new));
    }

    public function testAnAttemptThatLosesKeepsItsTableAndNamesBoth(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $new): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet("UPDATE owned SET dbtable = 'winner' WHERE listingid = {$new}");
            }
        };

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::LOST, $setup->outcome);
        self::assertSame('winner', $this->dbtable($pdo, $new), 'the listing points at one table');
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertNoDrops($pdo);
        self::assertSame('Another attempt finished first, so this listing uses winner.', $setup->summary());
        self::assertSame(["The table this attempt made, moon, isn't used by anything and has been left in place."], $setup->lines());
    }

    public function testAFailedReadAfterRecordingIsCouldntVerifyAndNeverLost(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->failOn = '/SELECT dbtable FROM owned WHERE listingid/';

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::UNVERIFIED, $setup->outcome);
        self::assertSame('moon', $setup->madeTable);
        self::assertNoDrops($pdo);
        $said = $setup->summary() . ' ' . implode(' ', $setup->lines());
        self::assertSame("Luster made the member table moon, but couldn't read this listing back to check that it's using it. Please reload this listing to check.", $said);
        self::assertStringNotContainsString('Another attempt', $said);
    }

    public function testASaveThatThrowsAfterLandingCountsAsSaved(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $new): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet("UPDATE owned SET dbtable = 'moon' WHERE listingid = {$new}");
            }
        };
        $pdo->failOn = '/UPDATE owned SET dbtable/';

        self::assertSame(MemberTableSetup::MADE, $this->listingRepo($app)->provisionMemberTable($new, 'Moon')->outcome);
    }

    public function testASaveThatFailsLeavesTheTableAndSaysSo(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->failOn = '/UPDATE owned SET dbtable/';

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::NOT_RECORDED, $setup->outcome);
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertNoDrops($pdo);
        self::assertStringContainsString('Click Finish setting up to try again. ' . MemberTableSetup::HOST_HINT, implode(' ', $setup->lines()));
    }

    public function testAListingDeletedPartWayKeepsTheTable(): void
    {
        [$app, $pdo] = $this->fixture();
        $new = $this->listing($pdo);
        $pdo->beforeStatement = static function (string $sql) use ($pdo, $new): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet("DELETE FROM owned WHERE listingid = {$new}");
            }
        };

        $setup = $this->listingRepo($app)->provisionMemberTable($new, 'Moon');

        self::assertSame(MemberTableSetup::LISTING_GONE, $setup->outcome);
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertNoDrops($pdo);
    }

    // -------------------------------------------------------------------------
    // Add Listing
    // -------------------------------------------------------------------------

    private function addListing(Application $app, array $over = []): Response
    {
        return (new ListingController($app))->add(new Request([], $over + [
            'title' => 'Moon FL', 'subject' => 'Moon', 'url' => 'https://fans.test/moon/', 'email' => 'owner@x.test',
            'status' => 'current', 'listing_type' => 'clique', 'description' => 'All about the moon',
        ], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [], []), []);
    }

    private const CLOSED = ['status' => 'closed', 'archived_at_unknown' => '1'];

    /** @return array<string, mixed> */
    private function settingsRow(TracingPdo $pdo): array
    {
        return (array) $pdo->query('SELECT listing_type, description FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetch();
    }

    /** @return list<string> */
    private static function reportLines(): array
    {
        return (array) ($_SESSION[self::REPORT]['lines'] ?? []);
    }

    private static function assertLandedOnEditWithReport(Response $response, array $lines): void
    {
        self::assertSame(self::EDIT, $response->getRedirectUrl());
        self::assertSame("This listing was added. Here's what needs a look:", $_SESSION[self::REPORT]['summary'] ?? null);
        self::assertSame($lines, self::reportLines());
    }

    private static function assertLandedOnEditClean(Response $response): void
    {
        self::assertSame(self::EDIT, $response->getRedirectUrl());
        self::assertSame('Listing added.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertArrayNotHasKey(self::REPORT, $_SESSION);
    }

    public function testEverythingSavedGoesToTheNewListingsEditPage(): void
    {
        [$app, $pdo] = $this->fixture();

        self::assertLandedOnEditClean($this->addListing($app));
        self::assertSame('moon', $this->dbtable($pdo));
        self::assertSame(['listing_type' => 'clique', 'description' => 'All about the moon'], $this->settingsRow($pdo));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function memberTableFailures(): array
    {
        return [
            'the table list' => ['/sqlite_master/', NewListingSetup::NO_TABLE],
            'the CREATE'     => ['/CREATE TABLE/', NewListingSetup::NO_TABLE],
            'the dbtable save' => ['/UPDATE owned SET dbtable/',
                "Luster made the table moon, but couldn't connect it to this listing. The table this attempt made, moon, isn't used by anything and has been left in place. Click Finish setting up to try again. " . MemberTableSetup::HOST_HINT],
        ];
    }

    /** @dataProvider memberTableFailures */
    public function testAMemberTableFailureStillFinishesEverythingElse(string $failing, string $line): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = $failing;

        self::assertLandedOnEditWithReport($this->addListing($app), [$line]);
        self::assertSame('', $this->dbtable($pdo));
        self::assertSame('Moon FL', $pdo->query('SELECT title FROM owned WHERE listingid = 1')->fetchColumn());
        self::assertSame(['listing_type' => 'clique', 'description' => 'All about the moon'], $this->settingsRow($pdo));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function settingsFailures(): array
    {
        return [
            'the type'        => ['/\(fanlisting_id, listing_type\)/', [sprintf(NewListingSetup::SET_AGAIN, 'type')]],
            'the description' => ['/\(fanlisting_id, description\)/', [sprintf(NewListingSetup::SET_AGAIN, 'description')]],
            'both'            => ['/\(fanlisting_id, (listing_type|description)\)/', [sprintf(NewListingSetup::SET_AGAIN, 'type'), sprintf(NewListingSetup::SET_AGAIN, 'description')]],
        ];
    }

    /**
     * @dataProvider settingsFailures
     * @param list<string> $lines
     */
    public function testASettingThatDidntSaveIsNamedAndTheRestStillRun(string $failing, array $lines): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = $failing;

        self::assertLandedOnEditWithReport($this->addListing($app), $lines);
        self::assertSame('moon', $this->dbtable($pdo));
    }

    public function testTheDefaultTypeIsntReportedWhenNoRowWasSaved(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = '/INSERT INTO lstr_fanlisting_settings/';

        self::assertLandedOnEditClean($this->addListing($app, ['listing_type' => 'listing', 'description' => '']));
    }

    public function testASettingThatThrowsAfterLandingIsntReported(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->noTransactions = true;
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_contains($sql, '(fanlisting_id, listing_type)')) {
                $pdo->quiet("INSERT INTO lstr_fanlisting_settings (fanlisting_id, listing_type) VALUES (1, 'clique')
                             ON CONFLICT (fanlisting_id) DO UPDATE SET listing_type = 'clique'");
            }
        };
        $pdo->failOn = '/\(fanlisting_id, listing_type\)/';

        self::assertLandedOnEditClean($this->addListing($app));
    }

    public function testAnEmbedSettingsFailureStopsNothingAndIsntReported(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = '/form_url_join/';

        self::assertLandedOnEditClean($this->addListing($app));
        self::assertSame(['listing_type' => 'clique', 'description' => 'All about the moon'], $this->settingsRow($pdo));
    }

    public function testAddListingKeepsTheWarningWhenAnotherAttemptWins(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet('CREATE TABLE moon_2 (email TEXT PRIMARY KEY)');
                $pdo->quiet("UPDATE owned SET dbtable = 'moon_2' WHERE listingid = 1");
            }
        };

        self::assertLandedOnEditWithReport($this->addListing($app), [
            "Another attempt finished first, so this listing uses moon_2. The table this attempt made, moon, isn't used by anything and has been left in place.",
        ]);
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertNoDrops($pdo);
    }

    public function testAClosedListingThatDidntSaveAsClosedSaysItsPending(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = '/REPLACE INTO lstr_listing_lifecycle/';

        self::assertLandedOnEditWithReport($this->addListing($app, self::CLOSED), [NewListingSetup::SHOWING_PENDING]);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM lstr_activity_log')->fetchColumn(), 'nothing logged as archived');
    }

    public function testAClosedListingSavesItsStatusAndLogsIt(): void
    {
        [$app, $pdo] = $this->fixture();

        self::assertLandedOnEditClean($this->addListing($app, self::CLOSED));
        self::assertSame('closed', $pdo->query('SELECT lifecycle_status FROM lstr_listing_lifecycle WHERE fanlisting_id = 1')->fetchColumn());
        self::assertSame('Archived new listing #1 (Moon FL) as Closed', $pdo->query('SELECT description FROM lstr_activity_log')->fetchColumn());
    }

    public function testAnActivityLogFailureIsntTheOwnersProblem(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = '/INSERT INTO lstr_activity_log/';

        self::assertLandedOnEditClean($this->addListing($app, self::CLOSED));
        self::assertSame('closed', $pdo->query('SELECT lifecycle_status FROM lstr_listing_lifecycle WHERE fanlisting_id = 1')->fetchColumn());
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string}> */
    public static function verificationReads(): array
    {
        return [
            'the member table' => ['/SELECT dbtable FROM owned WHERE listingid/', [], NewListingSetup::COULDNT_CHECK_TABLE],
            'the settings'     => ['/SELECT listing_type, description, image/', [], NewListingSetup::COULDNT_CHECK_SETTINGS],
            'the status'       => ['/SELECT lifecycle_status FROM lstr_listing_lifecycle WHERE/', self::CLOSED, NewListingSetup::COULDNT_CHECK_STATUS],
        ];
    }

    /**
     * @dataProvider verificationReads
     * @param array<string, string> $over
     */
    public function testAFailedCheckSaysCouldntCheckNeverMissingNeverFine(string $failing, array $over, string $line): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->failOn = $failing;

        self::assertLandedOnEditWithReport($this->addListing($app, $over), [$line]);
    }

    public function testAMissingNamedTableIsDescribedInsteadOfOfferingFinish(): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_contains($sql, 'INTO lstr_fanlisting_settings')) {
                $pdo->quiet('DROP TABLE IF EXISTS moon');
            }
        };

        self::assertLandedOnEditWithReport($this->addListing($app), [MemberStorageUnavailable::describe('moon')]);
    }

    public function testAFailedLogWriteDoesntStopTheNextStep(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($pdo);
        $pdo->failOn = '/CREATE TABLE/';
        $db = $app->getDatabase();

        $lines = (new NewListingSetup(
            $this->listingRepo($app),
            new ListingSettingsRepo($db),
            new ListingLifecycleRepo($db),
            new MemberRepo($db, $app->getConfig()),
            new ActivityRepo($db),
            static function (string $message): void {
                throw new \RuntimeException('The log is broken too');
            },
        ))->run($id, [
            'title' => 'Moon', 'subject' => 'Moon', 'type' => 'clique', 'description' => 'Still saved', 'image' => null,
            'status' => 'current', 'adopted_to_name' => null, 'adopted_to_url' => null, 'archive_note' => null,
            'archived_at' => '', 'admin_id' => 1, 'ip' => '',
        ]);

        self::assertSame([NewListingSetup::NO_TABLE], $lines);
        self::assertSame(['listing_type' => 'clique', 'description' => 'Still saved'], $this->settingsRow($pdo));
    }

    public function testAnImageSettingThatDidntSaveIsNamed(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($pdo);
        $pdo->failOn = '/\(fanlisting_id, image\)/';
        $db = $app->getDatabase();

        $lines = (new NewListingSetup(
            $this->listingRepo($app),
            new ListingSettingsRepo($db),
            new ListingLifecycleRepo($db),
            new MemberRepo($db, $app->getConfig()),
            new ActivityRepo($db),
            static function (string $message): void {},
        ))->run($id, [
            'title' => 'Moon', 'subject' => 'Moon', 'type' => 'listing', 'description' => '', 'image' => 'fl_x.png',
            'status' => 'current', 'adopted_to_name' => null, 'adopted_to_url' => null, 'archive_note' => null,
            'archived_at' => '', 'admin_id' => 1, 'ip' => '',
        ]);

        self::assertSame([sprintf(NewListingSetup::SET_AGAIN, 'image')], $lines);
    }

    /**
     * Rule 6: the listings image folder is made through the guard that blocks scripts.
     * Separate process for LUSTER_BASE and the stand-ins for PHP's upload checks.
     *
     * @runInSeparateProcess
     */
    public function testTheImageFolderIsMadeWithItsScriptBlock(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_add_upload_' . uniqid('', true);
        mkdir($base . '/public/uploads', 0777, true);
        define('LUSTER_BASE', $base);
        eval(<<<'PHP'
            namespace Luster\Controllers\Admin;
            function is_uploaded_file(string $f): bool { return is_file($f); }
            function move_uploaded_file(string $from, string $to): bool { return copy($from, $to); }
            PHP);

        $upload = (string) tempnam(sys_get_temp_dir(), 'lstr_banner_');
        // A real 1x1 PNG, because the type and dimensions are both checked.
        file_put_contents($upload, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        [$app, $pdo] = $this->fixture();
        $response = (new ListingController($app))->add(new Request([], [
            'title' => 'Moon FL', 'subject' => 'Moon', 'url' => 'https://fans.test/moon/', 'email' => 'owner@x.test', 'status' => 'current',
        ], ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1'], [
            'image' => ['name' => 'banner.png', 'type' => 'image/png', 'tmp_name' => $upload, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($upload)],
        ], []), []);
        unlink($upload);

        self::assertSame(self::EDIT, $response->getRedirectUrl());
        $folder = $base . '/public/uploads/listings';
        self::assertFileExists($folder . '/.htaccess');
        $saved = (string) $pdo->query('SELECT image FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn();
        self::assertMatchesRegularExpression('/^fl_[0-9a-f]{16}\.png$/', $saved);
        self::assertFileExists($folder . '/' . $saved);

        foreach ([$folder . '/' . $saved, $folder . '/.htaccess'] as $file) {
            unlink($file);
        }
        rmdir($folder);
        rmdir($base . '/public/uploads');
        rmdir($base . '/public');
        rmdir($base);
    }

    // -------------------------------------------------------------------------
    // Finish setting up
    // -------------------------------------------------------------------------

    private function finish(Application $app, int $id = 1): Response
    {
        return (new ListingController($app))->finishSetup(new Request([], [], ['REQUEST_METHOD' => 'POST'], [], []), ['id' => (string) $id]);
    }

    public function testFinishGivesABlankListingATable(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);

        self::assertSame(self::EDIT, $this->finish($app)->getRedirectUrl());
        self::assertSame('moon', $this->dbtable($pdo));
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertSame('The member table is set up, so this listing is ready for members.', $_SESSION['lstr_flash_success'] ?? null);
        self::assertArrayNotHasKey(self::REPORT, $_SESSION);
    }

    public function testFinishAcceptsANullDbtable(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo, 'Moon', null);

        $this->finish($app);

        self::assertSame('moon', $this->dbtable($pdo));
    }

    /** @return array<string, array{0: string}> */
    public static function namedTables(): array
    {
        return ['a table that exists' => ['fl_real'], 'a table that is missing' => ['fl_gone']];
    }

    /** @dataProvider namedTables */
    public function testFinishRefusesAListingThatNamesATable(string $name): void
    {
        [$app, $pdo] = $this->fixture();
        $pdo->quiet('CREATE TABLE fl_real (email TEXT PRIMARY KEY)');
        $this->listing($pdo, 'Moon', $name);

        self::assertSame(self::EDIT, $this->finish($app)->getRedirectUrl());
        self::assertSame('This listing already has a member table, so nothing was changed.', $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame($name, $this->dbtable($pdo));
        self::assertSame([], $pdo->statementsMatching('/^\s*(CREATE|UPDATE|ALTER|INSERT|DELETE|DROP)\b/i'));
    }

    public function testFinishRefusesTheEnthLayout(): void
    {
        [$app, $pdo] = $this->fixture('enth_');

        self::assertSame(self::EDIT, $this->finish($app)->getRedirectUrl());
        self::assertStringContainsString("Luster can't make a member table on that layout. Nothing was changed.", (string) ($_SESSION['lstr_flash_error'] ?? ''));
        self::assertSame([], $pdo->statements);
    }

    public function testFinishOnAListingThatIsntThereIsNotFound(): void
    {
        [$app] = $this->fixture();

        self::assertNull($this->finish($app, 99)->getRedirectUrl());
    }

    public function testFinishWithAFailedReadChangesNothing(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);
        $pdo->failOn = '/SELECT dbtable FROM owned WHERE listingid/';

        $this->finish($app);

        self::assertSame(MemberStorageUnavailable::CHECK_FAILED, $_SESSION['lstr_flash_error'] ?? null);
        self::assertSame([], $pdo->statementsMatching('/CREATE TABLE/'));
    }

    public function testFinishThatCantCreateSaysWhatToAskTheHost(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);
        $pdo->failOn = '/CREATE TABLE/';

        $this->finish($app);

        self::assertSame(
            "Couldn't make this listing's member table because of a database error. Nothing was changed. If it fails again, ask your host whether your database login is allowed to create tables.",
            $_SESSION['lstr_flash_error'] ?? null,
        );
        self::assertSame('', $this->dbtable($pdo));
    }

    public function testFinishReportsPartialSetup(): void
    {
        [$app, $pdo] = $this->fixture();
        $id = $this->listing($pdo);
        $this->defineFields($app, $id, ['Fave', 'fave', 'colour']);

        self::assertSame(self::EDIT, $this->finish($app)->getRedirectUrl());
        self::assertSame('The member table was made, but setup is only partly finished.', $_SESSION[self::REPORT]['summary']);
        self::assertStringContainsString('Fave, fave', self::reportLines()[0]);
        self::assertArrayNotHasKey('lstr_flash_success', $_SESSION);
    }

    public function testTwoFinishesAtOnceLeaveOneTableInUseAndBothNamed(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet('CREATE TABLE moon_other (email TEXT PRIMARY KEY)');
                $pdo->quiet("UPDATE owned SET dbtable = 'moon_other' WHERE listingid = 1");
            }
        };

        $this->finish($app);

        self::assertSame('moon_other', $this->dbtable($pdo));
        self::assertTrue($this->tableExists($pdo, 'moon'));
        self::assertNoDrops($pdo);
        self::assertSame('Another attempt finished first, so this listing uses moon_other.', $_SESSION[self::REPORT]['summary']);
        self::assertSame(["The table this attempt made, moon, isn't used by anything and has been left in place."], self::reportLines());
    }

    public function testFinishOnAListingDeletedPartWayGoesToTheList(): void
    {
        [$app, $pdo] = $this->fixture();
        $this->listing($pdo);
        $pdo->beforeStatement = static function (string $sql) use ($pdo): void {
            if (str_contains($sql, 'UPDATE owned SET dbtable')) {
                $pdo->quiet('DELETE FROM owned WHERE listingid = 1');
            }
        };

        self::assertSame(self::LISTINGS, $this->finish($app)->getRedirectUrl());
        self::assertStringContainsString('This listing no longer exists.', (string) ($_SESSION['lstr_flash_error'] ?? ''));
    }

    // -------------------------------------------------------------------------
    // What the owner sees
    // -------------------------------------------------------------------------

    private static function draw(string $template, array $vars): string
    {
        return (static function (string $lusterTemplate, array $lusterVars): string {
            extract($lusterVars);
            ob_start();
            include $lusterTemplate;
            return (string) ob_get_clean();
        })(dirname(__DIR__, 2) . '/templates/admin/' . $template, $vars);
    }

    public function testTheReportEscapesEveryLineAndStaysOnThePage(): void
    {
        $html = self::draw('listings/_setup-report.php', [
            'listing_setup_report' => ['summary' => 'Added <b>', 'lines' => ["It's <i>", 'Second']],
        ]);

        self::assertStringContainsString('callout callout-warn', $html, 'admin.js fades an .alert away');
        self::assertStringNotContainsString('class="alert', $html);
        self::assertStringContainsString('Added &lt;b&gt;', $html);
        self::assertStringContainsString('<li>It&#039;s &lt;i&gt;</li>', $html);
        self::assertStringContainsString('<li>Second</li>', $html);
        self::assertSame('', trim(self::draw('listings/_setup-report.php', ['listing_setup_report' => []])));
    }

    /**
     * Defined here too because the partial includes by LUSTER_BASE.
     *
     * @runInSeparateProcess
     */
    public function testTheBannerOffersFinishOnlyWhenItApplies(): void
    {
        define('LUSTER_BASE', dirname(__DIR__, 2));

        $with = self::draw('_member-storage-alert.php', [
            'member_storage_problem' => 'None set up.',
            'finish_setup_action'    => 'https://luster.test/admin/listings/1/finish-setup',
            'csrf_token'             => 'tok&en',
        ]);
        self::assertStringContainsString('action="https://luster.test/admin/listings/1/finish-setup"', $with);
        self::assertStringContainsString('name="_csrf" value="tok&amp;en"', $with);
        self::assertStringContainsString('Finish setting up', $with);

        $without = self::draw('_member-storage-alert.php', ['member_storage_problem' => 'Missing.', 'finish_setup_action' => '']);
        self::assertStringContainsString('Missing.', $without);
        self::assertStringNotContainsString('<form', $without);
    }
}
