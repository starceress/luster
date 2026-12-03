<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Import\MemberFileImport;
use Luster\Models\AdditionalField;
use Luster\Models\Listing;
use Luster\Repositories\FieldRepo;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberStorageUnavailable;
use Luster\Tests\Unit\Support\SqliteDatabase;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;

/**
 * Import Members reads Enthusiast (either layout) and Listing Admin member tables, and
 * saves into the listing's own layout: the right table, the right status columns, an
 * address already there left alone, and old links at a new member's address cleared.
 */
final class MemberFileImportTest extends TestCase
{
    private const HANDOVER_TABLES = "
        CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, member_email TEXT NOT NULL, changes TEXT NOT NULL DEFAULT '', submitted_at TEXT NULL);
        CREATE TABLE lstr_fan_password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, email TEXT NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NULL);
        CREATE TABLE lstr_collective_update_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, email TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT NULL, created_at TEXT NULL)";

    /** The layout with no prefix: the table is the listing's dbtable, email is the key, `pending` holds the status. */
    private const OWNED_TABLE = "
        CREATE TABLE fl_moon (
            email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '' CHECK (length(url) < 40), pending INTEGER NOT NULL DEFAULT 0,
            password TEXT NOT NULL DEFAULT '', showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 0,
            added TEXT NULL, mood TEXT NOT NULL DEFAULT '')";

    /** The enth_ layout: {dbprefix}members, an id, nothing stopping a repeated email, `approved` holds the status. */
    private const ENTH_TABLE = "
        CREATE TABLE fl_moon_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '',
            country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', approved INTEGER NOT NULL DEFAULT 0,
            password TEXT NOT NULL DEFAULT '', showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 0,
            added TEXT NULL, updated TEXT NULL, additional_mood TEXT NOT NULL DEFAULT '')";

    // -----------------------------------------------------------------------
    // Reading the file
    // -----------------------------------------------------------------------

    public function testAnEnthusiastTableWithAPendingColumn(): void
    {
        $found = MemberFileImport::detect(['email', 'name', 'country', 'url', 'pending', 'password', 'showemail', 'showurl', 'added', 'mood']);

        self::assertSame('enthusiast', $found['format'] ?? null);
        self::assertSame(['email' => 'email', 'name' => 'name', 'country' => 'country', 'url' => 'url', 'password' => 'password',
            'showemail' => 'showemail', 'showurl' => 'showurl', 'added' => 'added'], $found['columns']);
        self::assertSame(['column' => 'pending', 'means' => MemberFileImport::PENDING], $found['status']);
    }

    /** An enth_ layout file has `approved`, not `pending`. Its preview used to show 0 members. */
    public function testAnEnthusiastTableWithAnApprovedColumn(): void
    {
        $found = MemberFileImport::detect(['id', 'email', 'name', 'approved', 'updated', 'additional_mood']);

        self::assertSame('enthusiast', $found['format'] ?? null);
        self::assertSame(['column' => 'approved', 'means' => MemberFileImport::APPROVED], $found['status']);
    }

    /** Listing Admin's real names are mURL, mVisible and mAdd; any capitals match. */
    public function testAListingAdminTableUsesItsRealColumnNames(): void
    {
        $found = MemberFileImport::detect(['mID', 'fNiq', 'MEMAIL', 'mName', 'mCountry', 'mURL', 'mPassword', 'mVisible', 'mPending', 'mAdd', 'mExtra']);

        self::assertSame('listing_admin', $found['format'] ?? null);
        self::assertSame(['email' => 'MEMAIL', 'name' => 'mName', 'country' => 'mCountry', 'url' => 'mURL', 'password' => 'mPassword',
            'showemail' => 'mVisible', 'added' => 'mAdd'], $found['columns']);
        self::assertSame(['column' => 'mPending', 'means' => MemberFileImport::PENDING], $found['status']);
    }

    public function testATableWithoutAnEmailAndANameIsntAMemberTable(): void
    {
        self::assertNull(MemberFileImport::detect(['affiliateid', 'url', 'title', 'email']));
        self::assertNull(MemberFileImport::detect([]));
    }

    public function testATableWithNoStatusColumnIsAllApproved(): void
    {
        $found = MemberFileImport::detect(['email', 'name']);

        self::assertNotNull($found);
        self::assertArrayHasKey('status', $found);
        self::assertNull($found['status']);
        self::assertSame(MemberFileImport::APPROVED, MemberFileImport::statusFrom(null, null));
    }

    /**
     * Listing Admin's central members table marks each member with its listing (fNiq):
     * the preview asks which listing's members to bring over, so detect() names that
     * column, and it isn't listed as "not brought over". Enthusiast has none.
     */
    public function testListingAdminsListingColumnIsFound(): void
    {
        $file = ['mID', 'FNIQ', 'mEmail', 'mName', 'mPending', 'mExtra'];
        $found = MemberFileImport::detect($file);

        self::assertSame('FNIQ', $found['listing_column'] ?? null, 'In the file\'s own capitals');
        $enthusiast = MemberFileImport::detect(['email', 'name', 'fniq']);
        self::assertArrayHasKey('listing_column', $enthusiast);
        self::assertNull($enthusiast['listing_column'], 'An Enthusiast table has no listing column');

        $plan = MemberFileImport::planFields([], [], $found, $file);
        self::assertSame(['mExtra'], $plan['left_out'], 'fNiq picks the rows, so it isn\'t left out');
    }

    /** A KIM table has an email and a name too: the members table is the first guess. */
    public function testTheLikeliestMembersTableIsNotAKimTable(): void
    {
        self::assertSame('fl_moon', MemberFileImport::likeliestMembersTable(['KIM_members', 'fl_moon', 'fl_sun']));
        self::assertSame('members', MemberFileImport::likeliestMembersTable(['members', 'kim']));
        self::assertSame('lakim', MemberFileImport::likeliestMembersTable(['lakim', 'enth_kim']), 'Only KIM-looking tables: the first');
        // An all-digit name is a number once it's been an array key: it still comes back a name.
        self::assertSame('123', MemberFileImport::likeliestMembersTable(array_keys(['kim' => 1, '123' => 1])));
        self::assertSame('456', MemberFileImport::likeliestMembersTable([456]));
    }

    public function testStatusFromEachKindOfColumn(): void
    {
        $pending  = ['column' => 'pending', 'means' => MemberFileImport::PENDING];
        $approved = ['column' => 'approved', 'means' => MemberFileImport::APPROVED];

        self::assertSame(MemberFileImport::APPROVED, MemberFileImport::statusFrom('0', $pending));
        self::assertSame(MemberFileImport::PENDING, MemberFileImport::statusFrom(1, $pending));
        self::assertSame(MemberFileImport::REJECTED, MemberFileImport::statusFrom('2', $pending));
        self::assertSame(MemberFileImport::PENDING, MemberFileImport::statusFrom(null, $pending));
        self::assertSame(MemberFileImport::APPROVED, MemberFileImport::statusFrom('1', $approved));
        self::assertSame(MemberFileImport::PENDING, MemberFileImport::statusFrom('0', $approved));
        self::assertSame(MemberFileImport::PENDING, MemberFileImport::statusFrom('', $approved));
    }

    public function testExtraFieldsInAnEnthFileAreTheAdditionalColumnsAndTheRestIsListed(): void
    {
        $fields = [new AdditionalField('mood', 'Mood', 'text', false), new AdditionalField('colour', 'Favourite Colour', 'text', false),
                   new AdditionalField('song', 'Song', 'text', false)];
        $file   = ['id', 'email', 'name', 'approved', 'updated', 'additional_mood', 'ADDITIONAL_Colour', 'hobby', 'mExtra'];

        $plan = MemberFileImport::planFields($fields, ['mood' => 'mood', 'colour' => null, 'song' => 'song'], MemberFileImport::detect($file), $file);

        self::assertSame(['mood' => ['source' => 'additional_mood', 'target' => 'mood', 'label' => 'Mood']], $plan['fields']);
        self::assertSame(['Favourite Colour'], $plan['no_column'], 'answers with nowhere to go are named');
        self::assertSame(['hobby', 'mExtra'], $plan['left_out'], 'id and updated hold nothing to bring; the status column is used');
    }

    public function testExtraFieldsInAFileWithNoPrefixAreTheBareColumns(): void
    {
        $fields = [new AdditionalField('mood', 'Mood', 'text', false), new AdditionalField('country', 'Country Again', 'text', false)];
        $file   = ['email', 'name', 'country', 'pending', 'mood'];

        $plan = MemberFileImport::planFields($fields, ['mood' => 'additional_mood', 'country' => 'additional_country'], MemberFileImport::detect($file), $file);

        self::assertSame(['mood' => ['source' => 'mood', 'target' => 'additional_mood', 'label' => 'Mood']], $plan['fields']);
        self::assertSame([], $plan['left_out'], "a field named like a member detail never takes that detail's column");
    }

    /**
     * A field "fave" falls back to additional_fave only when no field is called that,
     * so a field "additional_fave" keeps its own column whichever order they're in.
     * In an enth_ file every field's column has the prefix, so there it's the other way round.
     *
     * @return array<string, array{0: list<string>, 1: list<string>, 2: array<string, string>}> field order, file columns, field => file column
     */
    public static function collidingFieldsProvider(): array
    {
        $noPrefixOneColumn  = ['email', 'name', 'pending', 'additional_fave'];
        $noPrefixTwoColumns = ['email', 'name', 'pending', 'fave', 'additional_fave'];
        $enthFile           = ['id', 'email', 'name', 'approved', 'additional_fave', 'additional_additional_fave'];

        return [
            'no prefix, fave first'               => [['fave', 'additional_fave'], $noPrefixOneColumn, ['additional_fave' => 'additional_fave']],
            'no prefix, additional_fave first'    => [['additional_fave', 'fave'], $noPrefixOneColumn, ['additional_fave' => 'additional_fave']],
            'no prefix, both columns'             => [['fave', 'additional_fave'], $noPrefixTwoColumns, ['fave' => 'fave', 'additional_fave' => 'additional_fave']],
            'no prefix, both columns, other order' => [['additional_fave', 'fave'], $noPrefixTwoColumns, ['additional_fave' => 'additional_fave', 'fave' => 'fave']],
            'enth_ file, fave first'              => [['fave', 'additional_fave'], $enthFile, ['fave' => 'additional_fave', 'additional_fave' => 'additional_additional_fave']],
            'enth_ file, additional_fave first'   => [['additional_fave', 'fave'], $enthFile, ['additional_fave' => 'additional_additional_fave', 'fave' => 'additional_fave']],
        ];
    }

    /**
     * @dataProvider collidingFieldsProvider
     * @param list<string>          $order
     * @param list<string>          $file
     * @param array<string, string> $expected
     */
    public function testAFieldsFallbackNeverTakesAnotherFieldsColumn(array $order, array $file, array $expected): void
    {
        $fields  = array_map(static fn(string $name): AdditionalField => new AdditionalField($name, $name, 'text', false), $order);
        $targets = array_combine($order, $order);

        $plan = MemberFileImport::planFields($fields, $targets, MemberFileImport::detect($file), $file);

        self::assertSame($expected, array_map(static fn(array $field): string => $field['source'], $plan['fields']));
        self::assertSame([], $plan['left_out']);
    }

    // -----------------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------------

    /** An enth_ layout file into a listing on the layout with no prefix. */
    public function testSavingOnTheLayoutWithNoPrefix(): void
    {
        [$db, $config, $import] = $this->make('', self::OWNED_TABLE);
        $pdo = $db->pdo();
        $pdo->exec("INSERT INTO fl_moon (email, name, pending) VALUES ('cara@example.com', 'Cara Before', 1)");
        // Links left at Bo's address by someone who had it before, and some of Cara's.
        foreach (['bo@example.com', 'cara@example.com'] as $email) {
            $pdo->exec("INSERT INTO lstr_pending_updates (fanlisting_id, member_email) VALUES (1, '{$email}')");
            $pdo->exec("INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at) VALUES (1, '{$email}', 'h', '2099-01-01')");
            $pdo->exec("INSERT INTO lstr_collective_update_tokens (token_hash, email, expires_at) VALUES ('h', '{$email}', '2099-01-01')");
        }

        $file     = ['id', 'email', 'name', 'country', 'url', 'approved', 'password', 'added', 'updated', 'additional_mood'];
        $detected = MemberFileImport::detect($file);
        $rows = [
            ['id' => 1, 'email' => ' Ann@Example.com ', 'name' => ' Ann ', 'country' => 'Norway', 'url' => 'https://ann.test/', 'approved' => 1, 'password' => 'md5hash', 'added' => '2009-05-00', 'updated' => null, 'additional_mood' => 'Happy'],
            ['id' => 2, 'email' => 'bo@example.com', 'name' => 'Bo', 'country' => '', 'url' => '', 'approved' => 0, 'password' => '', 'added' => '2010-02-03', 'updated' => null, 'additional_mood' => ''],
            ['id' => 3, 'email' => 'cara@example.com', 'name' => 'Cara After', 'country' => '', 'url' => '', 'approved' => 1, 'password' => '', 'added' => null, 'updated' => null, 'additional_mood' => 'Sad'],
            ['id' => 4, 'email' => '', 'name' => 'Nobody', 'country' => '', 'url' => '', 'approved' => 1, 'password' => '', 'added' => null, 'updated' => null, 'additional_mood' => ''],
            ['id' => 5, 'email' => 'ann@example.com', 'name' => 'Ann Again', 'country' => '', 'url' => '', 'approved' => 1, 'password' => '', 'added' => null, 'updated' => null, 'additional_mood' => ''],
            ['id' => 6, 'email' => 'long@example.com', 'name' => 'Long', 'country' => '', 'url' => 'https://far-too-long.example.com/a/very/long/path', 'approved' => 1, 'password' => '', 'added' => null, 'updated' => null, 'additional_mood' => ''],
        ];

        // The refused row is logged; keep that line out of the test output.
        $log    = tempnam(sys_get_temp_dir(), 'lstr_mfi_log_');
        $oldLog = ini_set('error_log', (string) $log);
        try {
            $counts = $import->run($this->listing(''), $detected, $this->plan($db, $config, '', 'fl_moon', $detected, $file), $rows);
        } finally {
            ini_set('error_log', (string) $oldLog);
            $logged = (string) file_get_contents((string) $log);
            unlink((string) $log);
        }

        self::assertSame(['imported' => 2, 'existing' => 2, 'no_email' => 1, 'rejected' => 0, 'busy' => 0, 'failed' => 1], $counts);
        self::assertStringContainsString('Import Members: saving long@example.com to listing #1 failed', $logged);

        $members = [];
        foreach ($pdo->query('SELECT * FROM fl_moon ORDER BY email')->fetchAll() as $row) {
            $members[$row['email']] = $row;
        }
        self::assertSame(['ann@example.com', 'bo@example.com', 'cara@example.com'], array_keys($members));

        self::assertSame(['Ann', 'Norway', 'https://ann.test/', 0, 'md5hash', null, 'Happy'],
            [$members['ann@example.com']['name'], $members['ann@example.com']['country'], $members['ann@example.com']['url'],
             (int) $members['ann@example.com']['pending'], $members['ann@example.com']['password'], $members['ann@example.com']['added'],
             $members['ann@example.com']['mood']]);
        self::assertSame(0, (int) $members['ann@example.com']['showemail'], 'no choice in the file means hidden');
        self::assertSame(1, (int) $members['ann@example.com']['showurl'], 'no choice in the file means shown, as the import wizard does');
        self::assertSame(1, (int) $members['bo@example.com']['pending'], 'approved = 0 in the file is pending here');
        self::assertSame('2010-02-03', $members['bo@example.com']['added']);
        self::assertSame(['Cara Before', 1], [$members['cara@example.com']['name'], (int) $members['cara@example.com']['pending']], 'a member already here is left alone');

        // Bo's old links are gone; Cara, who was already a member, keeps hers.
        foreach (['lstr_pending_updates' => 'member_email', 'lstr_fan_password_resets' => 'email', 'lstr_collective_update_tokens' => 'email'] as $table => $column) {
            self::assertSame(['cara@example.com'], $pdo->query("SELECT {$column} FROM {$table}")->fetchAll(\PDO::FETCH_COLUMN), $table);
        }
    }

    /** A file from the layout with no prefix into an enth_ listing, where only the address lock stops a repeat. */
    public function testSavingOnTheEnthLayout(): void
    {
        [$db, $config, $import] = $this->make('enth_', self::ENTH_TABLE);
        $pdo = $db->pdo();

        $file     = ['email', 'name', 'country', 'url', 'pending', 'password', 'showemail', 'showurl', 'added', 'mood'];
        $detected = MemberFileImport::detect($file);
        $row      = static fn(string $email, int $pending, string $mood = ''): array => [
            'email' => $email, 'name' => ucfirst(strtok($email, '@')), 'country' => 'Peru', 'url' => '', 'pending' => $pending,
            'password' => '', 'showemail' => 1, 'showurl' => 0, 'added' => '0000-00-00', 'mood' => $mood,
        ];
        $rows = [$row('ann@example.com', 0, 'Happy'), $row('bo@example.com', 1), $row('rex@example.com', 2), $row('ann@example.com', 1)];

        $counts = $import->run($this->listing('fl_moon_'), $detected, $this->plan($db, $config, 'enth_', 'fl_moon_', $detected, $file), $rows);

        self::assertSame(['imported' => 2, 'existing' => 1, 'no_email' => 0, 'rejected' => 1, 'busy' => 0, 'failed' => 0], $counts);

        $members = $pdo->query('SELECT email, approved, updated, showemail, showurl, added, additional_mood FROM fl_moon_members ORDER BY email')->fetchAll();
        self::assertSame(['ann@example.com', 'bo@example.com'], array_column($members, 'email'), 'one Ann, and the rejected member stays out');
        self::assertSame([1, 0], array_map('intval', array_column($members, 'approved')));
        self::assertNotNull($members[0]['updated'], 'the enth_ layout stamps updated, as Add Member does');
        self::assertSame([1, 0, null, 'Happy'], [(int) $members[0]['showemail'], (int) $members[0]['showurl'], $members[0]['added'], $members[0]['additional_mood']]);
    }

    /** Enthusiast listed England, Scotland, Wales and Northern Ireland, and no United Kingdom: they come in as United Kingdom. */
    public function testThePartsOfTheUnitedKingdomComeInAsUnitedKingdom(): void
    {
        [$db, $config, $import] = $this->make('enth_', self::ENTH_TABLE);

        $file     = ['email', 'name', 'country'];
        $detected = MemberFileImport::detect($file);
        $rows     = [
            ['email' => 'a@example.com', 'name' => 'A', 'country' => 'England'],
            ['email' => 'b@example.com', 'name' => 'B', 'country' => 'northern ireland'],
            ['email' => 'c@example.com', 'name' => 'C', 'country' => 'Peru'],
            ['email' => 'd@example.com', 'name' => 'D', 'country' => 'New England'],
        ];

        $import->run($this->listing('fl_moon_'), $detected, $this->plan($db, $config, 'enth_', 'fl_moon_', $detected, $file), $rows);

        self::assertSame(
            ['United Kingdom', 'United Kingdom', 'Peru', 'New England'],
            $db->pdo()->query('SELECT country FROM fl_moon_members ORDER BY email')->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    /** Listing Admin's URL, join date and email choice used to be looked for under the wrong names. */
    public function testAListingAdminFileBringsItsUrlDateAndEmailChoice(): void
    {
        [$db, $config, $import] = $this->make('', self::OWNED_TABLE);

        $file     = ['mID', 'fNiq', 'mEmail', 'mName', 'mCountry', 'mURL', 'mPassword', 'mVisible', 'mPending', 'mAdd', 'mExtra'];
        $detected = MemberFileImport::detect($file);
        $rows = [['mID' => 7, 'fNiq' => 2, 'mEmail' => 'la@example.com', 'mName' => 'La', 'mCountry' => 'Chile', 'mURL' => 'https://la.test/',
                  'mPassword' => 'x', 'mVisible' => 1, 'mPending' => 1, 'mAdd' => '2008-07-09', 'mExtra' => 'a|b']];

        $counts = $import->run($this->listing(''), $detected, $this->plan($db, $config, '', 'fl_moon', $detected, $file), $rows);

        self::assertSame(1, $counts['imported']);
        $member = $db->pdo()->query('SELECT * FROM fl_moon')->fetch();
        self::assertSame(['https://la.test/', '2008-07-09', 1, 1], [$member['url'], $member['added'], (int) $member['showemail'], (int) $member['pending']]);
    }

    /** An older table missing a column still takes members: only columns it has are written. */
    public function testATableMissingAColumnStillTakesMembers(): void
    {
        [$db, , $import] = $this->make('', "CREATE TABLE fl_moon (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0)");

        $detected = MemberFileImport::detect(['email', 'name', 'country', 'showurl', 'added']);
        $counts   = $import->run($this->listing(''), $detected, [], [['email' => 'a@example.com', 'name' => 'A', 'country' => 'Fiji', 'showurl' => 1, 'added' => '2001-01-01']]);

        self::assertSame(1, $counts['imported']);
        self::assertSame([['email' => 'a@example.com', 'name' => 'A', 'pending' => 0]], $db->pdo()->query('SELECT * FROM fl_moon')->fetchAll());
    }

    public function testNothingIsSavedWithoutAMemberTable(): void
    {
        [, , $import] = $this->make('', 'CREATE TABLE unrelated (id INTEGER)');

        $this->expectException(MemberStorageUnavailable::class);
        $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], [['email' => 'a@example.com', 'name' => 'A']]);
    }

    // -----------------------------------------------------------------------
    // Under the address lock, the same rules as the import wizard's members steps
    // -----------------------------------------------------------------------

    public function testABusyAddressCostsThatRowOnly(): void
    {
        [$db, , $import, $pdo] = $this->makeTracing('', self::OWNED_TABLE);
        $this->leaveSomethingAt($pdo, 'bo@example.com');
        $busy = (new MemberAddressLock($db, 'test'))->nameFor(1, 'bo@example.com');
        $pdo->lockAnswers[$busy] = 0;
        $rows = [['email' => 'ann@example.com', 'name' => 'Ann'], ['email' => 'bo@example.com', 'name' => 'Bo']];

        $counts = $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], $rows);

        self::assertSame([1, 1], [$counts['imported'], $counts['busy']]);
        self::assertSame(['ann@example.com'], $pdo->query('SELECT email FROM fl_moon')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['resets' => 1, 'waiting' => 1, 'tokens' => 1], $this->leftAt($pdo, 'bo@example.com'), 'nothing cleared at a busy address');

        // Once it's free, the next run adds them, once, and leaves the other one alone.
        $pdo->lockAnswers = [];
        $again = $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], $rows);
        self::assertSame([1, 1, 0], [$again['imported'], $again['existing'], $again['busy']]);
    }

    public function testAFailedLookCostsThatRowOnly(): void
    {
        [, , $import, $pdo] = $this->makeTracing('', self::OWNED_TABLE);
        $this->leaveSomethingAt($pdo, 'ann@example.com');
        // The first "is this member here?" read fails once. A failed read never counts as
        // "not there", so nothing is cleared or added for that row.
        $failed = false;
        $pdo->failWhen = static function (string $sql) use (&$failed): bool {
            if (!$failed && str_contains($sql, 'WHERE email = :email LIMIT 1')) {
                $failed = true;
                return true;
            }
            return false;
        };
        $rows = [['email' => 'ann@example.com', 'name' => 'Ann'], ['email' => 'bo@example.com', 'name' => 'Bo']];

        $log    = tempnam(sys_get_temp_dir(), 'lstr_mfi_log_');
        $oldLog = ini_set('error_log', (string) $log);
        try {
            $counts = $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], $rows);
        } finally {
            ini_set('error_log', (string) $oldLog);
            $pdo->failWhen = null;
            unlink((string) $log);
        }

        self::assertSame([1, 1], [$counts['imported'], $counts['failed']]);
        self::assertSame(['bo@example.com'], $pdo->query('SELECT email FROM fl_moon')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['resets' => 1, 'waiting' => 1, 'tokens' => 1], $this->leftAt($pdo, 'ann@example.com'), 'nothing cleared for that row');
    }

    public function testANewMembersHeldRequestStays(): void
    {
        [, , $import, $pdo] = $this->makeTracing('', self::OWNED_TABLE);
        $pdo->exec('ALTER TABLE lstr_pending_updates ADD COLUMN review_state TEXT NULL');
        $pdo->exec("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (1, 'new@example.com', 'waiting')");
        $pdo->exec("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state) VALUES (1, 'new@example.com', 'held', 'address_moved')");

        $counts = $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], [['email' => 'new@example.com', 'name' => 'New']]);

        self::assertSame(1, $counts['imported']);
        self::assertSame(['held'], $pdo->query('SELECT changes FROM lstr_pending_updates')->fetchAll(\PDO::FETCH_COLUMN), 'only the held request is left');
    }

    public function testANewMemberFillsARequiredColumnTheTableHas(): void
    {
        [, , $import, $pdo] = $this->makeTracing('', "CREATE TABLE fl_moon (
            email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, oldfield TEXT NOT NULL)");

        $counts = $import->run($this->listing(''), MemberFileImport::detect(['email', 'name']), [], [['email' => 'a@example.com', 'name' => 'A']]);

        self::assertSame([1, 0], [$counts['imported'], $counts['failed']]);
        self::assertSame('', $pdo->query("SELECT oldfield FROM fl_moon WHERE email = 'a@example.com'")->fetchColumn());
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @return array{0: Database, 1: Config, 2: MemberFileImport} */
    private function make(string $enthTablePrefix, string $memberTable): array
    {
        $db  = SqliteDatabase::make(self::HANDOVER_TABLES . ';' . $memberTable);
        $pdo = $db->pdo();

        // The address lock checks each lock is still this connection's.
        $held = new \ArrayObject();
        $pdo->sqliteCreateFunction('GET_LOCK', static function (string $name, mixed $timeout) use ($held): int {
            $held[$name] = true;
            return 1;
        });
        $pdo->sqliteCreateFunction('RELEASE_LOCK', static function (string $name) use ($held): ?int {
            if (!isset($held[$name])) {
                return null;
            }
            unset($held[$name]);
            return 1;
        });
        $pdo->sqliteCreateFunction('IS_USED_LOCK', static fn(string $name): ?int => isset($held[$name]) ? 1 : null);
        $pdo->sqliteCreateFunction('CONNECTION_ID', static fn(): int => 1);

        $config = $this->config($enthTablePrefix);

        return [$db, $config, new MemberFileImport($db, $config, new MemberAddressLock($db, 'test'))];
    }

    /**
     * As make(), on a TracingPdo whose named locks, failures and statements a test can
     * script (lockAnswers, failWhen).
     *
     * @return array{0: Database, 1: Config, 2: MemberFileImport, 3: TracingPdo}
     */
    private function makeTracing(string $enthTablePrefix, string $memberTable): array
    {
        $pdo = TracingPdo::memory();
        $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        foreach (array_filter(array_map('trim', explode(';', self::HANDOVER_TABLES . ';' . $memberTable))) as $sql) {
            $pdo->exec($sql);
        }

        $config = $this->config($enthTablePrefix);
        $db     = new Database($config);
        $prop   = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($db, $pdo);

        return [$db, $config, new MemberFileImport($db, $config, new MemberAddressLock($db, 'test')), $pdo];
    }

    /** What's left at an address in listing 1: a reset link, a waiting request, a Collective Update link. */
    private function leaveSomethingAt(TracingPdo $pdo, string $email): void
    {
        $pdo->quiet("INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at) VALUES (1, '{$email}', 'h', '2099-01-01')");
        $pdo->quiet("INSERT INTO lstr_pending_updates (fanlisting_id, member_email) VALUES (1, '{$email}')");
        $pdo->quiet("INSERT INTO lstr_collective_update_tokens (token_hash, email, expires_at) VALUES ('h', '{$email}', '2099-01-01')");
    }

    /** @return array{resets: int, waiting: int, tokens: int} */
    private function leftAt(\PDO $pdo, string $email): array
    {
        $count = static function (string $sql) use ($pdo, $email): int {
            $st = $pdo->prepare($sql);
            $st->execute([$email]);
            return (int) $st->fetchColumn();
        };

        return [
            'resets'  => $count('SELECT COUNT(*) FROM lstr_fan_password_resets WHERE email = ?'),
            'waiting' => $count('SELECT COUNT(*) FROM lstr_pending_updates WHERE member_email = ?'),
            'tokens'  => $count('SELECT COUNT(*) FROM lstr_collective_update_tokens WHERE email = ?'),
        ];
    }

    /**
     * The field plan the controller would make for a listing with one extra field, Mood.
     *
     * @param list<string> $file
     * @return array<string, array{source: string, target: string, label: string}>
     */
    private function plan(Database $db, Config $config, string $enthTablePrefix, string $dbprefix, ?array $detected, array $file): array
    {
        self::assertNotNull($detected);
        $fields = [new AdditionalField('mood', 'Mood', 'text', false)];
        $plan   = MemberFileImport::planFields($fields, (new FieldRepo($db, $config))->fieldColumns($dbprefix, $fields), $detected, $file);

        // A file with a mood column fills each layout's own column for it.
        $fileHasMood = array_intersect(['mood', 'additional_mood'], $file) !== [];
        self::assertSame($fileHasMood ? ($enthTablePrefix === '' ? 'mood' : 'additional_mood') : null, $plan['fields']['mood']['target'] ?? null);

        return $plan['fields'];
    }

    private function listing(string $dbprefix): Listing
    {
        return Listing::fromRow([
            'listingid' => 1, 'title' => 'Moon', 'subject' => 'Moon', 'dbtable' => $dbprefix === '' ? 'fl_moon' : $dbprefix,
            'email' => 'owner@example.com', 'url' => 'https://moon.test/', 'additional' => '', 'status' => 2,
        ]);
    }

    private function config(string $enthTablePrefix): Config
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_member_file_import_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => $enthTablePrefix], true) . ';');
        $config = new Config($path);
        unlink($path);
        return $config;
    }
}
