<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\AddressMatcher;
use Luster\Import\ImportFailure;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AddressMatcher (Fanatically Phase 7, unit 7-4a): whether an address is in a member
 * table the way the database's own `=` says, counting the ones a Preview pretends to
 * add, in temporary tables nobody else sees. On SQLite the comparison is byte for
 * byte; the real-database check proves MySQL's and MariaDB's collations
 * (ImportCheck::previewMatchesRun()). The column copy MySQL needs is checked here
 * through reflection.
 */
final class AddressMatcherTest extends TestCase
{
    /** Luster's database with one member table, fans, holding a@fans.test. */
    private function luster(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE fans (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO fans (email) VALUES ('a@fans.test')");
        $pdo->exec("CREATE TABLE more_fans (email TEXT NOT NULL PRIMARY KEY)");
        return $pdo;
    }

    private static function temporaryTables(PDO $pdo): int
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'table'")->fetchColumn();
    }

    public function testAnAddressInTheRealTableIsFound(): void
    {
        $matcher = new AddressMatcher($this->luster());
        $matcher->track('fans');

        self::assertTrue($matcher->has('fans', 'a@fans.test'));
        self::assertFalse($matcher->has('fans', 'b@fans.test'));
    }

    public function testAnAddedAddressCountsFromThenOnAndTheRealTableIsNeverWritten(): void
    {
        $pdo     = $this->luster();
        $matcher = new AddressMatcher($pdo);
        $matcher->track('fans');

        $matcher->add('fans', 'b@fans.test');

        self::assertTrue($matcher->has('fans', 'b@fans.test'));
        self::assertSame(['a@fans.test'], $pdo->query('SELECT email FROM fans')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testATableTheImportWillCreateHasOnlyWhatWasAdded(): void
    {
        $matcher = new AddressMatcher($this->luster());
        $matcher->trackNew('moon', 'varchar', 255, 'utf8mb4', 'utf8mb4_unicode_ci'); // no such table: it's never asked

        self::assertTrue($matcher->tracks('moon'));
        self::assertFalse($matcher->has('moon', 'a@fans.test'));
        $matcher->add('moon', 'a@fans.test');
        self::assertTrue($matcher->has('moon', 'a@fans.test'));
    }

    public function testEachTableKeepsItsOwnAddresses(): void
    {
        $matcher = new AddressMatcher($this->luster());
        $matcher->track('fans');
        $matcher->track('more_fans');

        $matcher->add('more_fans', 'c@fans.test');

        self::assertTrue($matcher->has('more_fans', 'c@fans.test'));
        self::assertFalse($matcher->has('fans', 'c@fans.test'));
        self::assertFalse($matcher->has('more_fans', 'a@fans.test'), "fans' own member isn't more_fans'");
    }

    public function testEverySpellingOfOneTableIsOneSet(): void
    {
        // SQLite ignores capitals in table names, as MySQL does with lower_case_table_names 1 or 2.
        $pdo     = $this->luster();
        $matcher = new AddressMatcher($pdo);
        $matcher->track('fans');
        $matcher->track('FANS');

        $matcher->add('Fans', 'b@fans.test');

        self::assertTrue($matcher->tracks('FaNs'));
        self::assertTrue($matcher->has('fans', 'b@fans.test'), 'Added through one spelling, there through another');
        self::assertTrue($matcher->has('FANS', 'a@fans.test'));
        self::assertSame(1, self::temporaryTables($pdo), 'One temporary table for the one table');
    }

    public function testTrackingATableTwiceKeepsWhatWasAdded(): void
    {
        $matcher = new AddressMatcher($this->luster());
        $matcher->track('fans');
        $matcher->add('fans', 'b@fans.test');

        $matcher->track('fans');

        self::assertTrue($matcher->has('fans', 'b@fans.test'));
    }

    public function testCloseDropsItsTemporaryTablesAndNothingElse(): void
    {
        $pdo     = $this->luster();
        $matcher = new AddressMatcher($pdo);
        $matcher->track('fans');
        $matcher->trackNew('moon', 'varchar', 255, 'utf8mb4', 'utf8mb4_unicode_ci');
        self::assertSame(2, self::temporaryTables($pdo));

        $matcher->close();

        self::assertSame(0, self::temporaryTables($pdo));
        self::assertFalse($matcher->tracks('fans'));
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM fans')->fetchColumn());
    }

    public function testTwoMatchersOnOneConnectionDontShare(): void
    {
        $pdo   = $this->luster();
        $one   = new AddressMatcher($pdo);
        $other = new AddressMatcher($pdo);
        $one->track('fans');
        $other->track('fans');

        $one->add('fans', 'b@fans.test');

        self::assertFalse($other->has('fans', 'b@fans.test'));
        $one->close();
        self::assertSame(1, self::temporaryTables($pdo), "Closing one leaves the other's");
    }

    public function testAScopedSetKeepsEachNumbersAddressesApartAndNeverAsksTheRealTable(): void
    {
        // Shaped like fans.email, which holds a@: the real table isn't part of a scoped set.
        $pdo     = $this->luster();
        $matcher = new AddressMatcher($pdo);
        $matcher->trackScoped('queued', 'fans', 'email');

        self::assertFalse($matcher->hasIn('queued', 1, 'a@fans.test'), "The real table's rows aren't the set's");
        $matcher->addIn('queued', 1, 'b@fans.test');
        self::assertTrue($matcher->hasIn('queued', 1, 'b@fans.test'));
        self::assertFalse($matcher->hasIn('queued', 2, 'b@fans.test'), "Another listing's");
        $matcher->addIn('queued', -3, 'b@fans.test');
        self::assertTrue($matcher->hasIn('queued', -3, 'b@fans.test'), 'A listing the import would create has a number below 0');

        $matcher->trackScoped('queued', 'fans', 'email');
        self::assertTrue($matcher->hasIn('queued', 1, 'b@fans.test'), 'Tracking it again keeps what was added');
        self::assertSame(['a@fans.test'], $pdo->query('SELECT email FROM fans')->fetchAll(PDO::FETCH_COLUMN));

        $matcher->close();
        self::assertSame(0, self::temporaryTables($pdo));
    }

    public function testCloseDropsAMemberTablesAndAScopedSetsTablesEvenWithOneName(): void
    {
        $pdo = $this->luster();
        $pdo->exec('CREATE TABLE queued (email TEXT NOT NULL PRIMARY KEY)');
        $matcher = new AddressMatcher($pdo);
        $matcher->track('queued');
        $matcher->trackScoped('queued', 'queued', 'email');
        self::assertSame(2, self::temporaryTables($pdo));

        $matcher->close();

        self::assertSame(0, self::temporaryTables($pdo));
    }

    public function testAskingAboutAScopedSetItIsntTrackingIsAMistake(): void
    {
        $this->expectException(\LogicException::class);
        (new AddressMatcher($this->luster()))->hasIn('queued', 1, 'a@fans.test');
    }

    public function testAskingAboutATableItIsntTrackingIsAMistake(): void
    {
        $this->expectException(\LogicException::class);
        (new AddressMatcher($this->luster()))->has('fans', 'a@fans.test');
    }

    public function testANameThatIsntLettersDigitsAndUnderscoresIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new AddressMatcher($this->luster()))->track('fans`; DROP TABLE fans; --');
    }

    // -----------------------------------------------------------------------
    // MySQL and MariaDB: the temporary column is a copy of the email column
    // -----------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?int, 2: ?string, 3: ?string, 4: string, 5: string}> */
    public static function columnProvider(): array
    {
        return [
            'a member table Luster makes' => ['varchar', 255, 'utf8mb4', 'utf8mb4_unicode_ci', 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', '(191)'],
            'a NO PAD collation'          => ['varchar', 255, 'utf8mb4', 'utf8mb4_0900_ai_ci', 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci', '(191)'],
            'short enough for a whole index' => ['varchar', 100, 'latin1', 'latin1_swedish_ci', 'VARCHAR(100) CHARACTER SET latin1 COLLATE latin1_swedish_ci', ''],
            'CHAR keeps being CHAR'       => ['char', 191, 'utf8mb4', 'utf8mb4_bin', 'CHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', ''],
            'TEXT only takes a prefix'    => ['text', 65535, 'utf8mb3', 'utf8mb3_general_ci', 'TEXT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci', '(191)'],
            'a binary column'             => ['varbinary', 255, null, null, 'VARBINARY(255)', ''],
            'a BLOB'                      => ['blob', 65535, null, null, 'BLOB', '(767)'],
        ];
    }

    #[DataProvider('columnProvider')]
    public function testTheTemporaryColumnCopiesTheEmailColumn(string $type, ?int $length, ?string $charset, ?string $collation, string $definition, string $index): void
    {
        self::assertSame([$definition, $index], self::copyOf($type, $length, $charset, $collation));
    }

    /** @return array<string, array{0: string, 1: ?int, 2: ?string, 3: ?string}> */
    public static function uncopyableProvider(): array
    {
        return [
            'not a text column'          => ['int', null, null, null],
            'an ENUM'                    => ['enum', null, 'utf8mb4', 'utf8mb4_unicode_ci'],
            'a VARCHAR with no length'   => ['varchar', null, 'utf8mb4', 'utf8mb4_unicode_ci'],
            'no collation'               => ['varchar', 255, 'utf8mb4', null],
            'a collation that isn\'t one' => ['varchar', 255, 'utf8mb4', 'utf8mb4_unicode_ci; DROP TABLE owned'],
        ];
    }

    #[DataProvider('uncopyableProvider')]
    public function testAColumnItCantCopyIsRefused(string $type, ?int $length, ?string $charset, ?string $collation): void
    {
        $this->expectException(ImportFailure::class);
        self::copyOf($type, $length, $charset, $collation);
    }

    /** @return array{0: string, 1: string} */
    private static function copyOf(string $type, ?int $length, ?string $charset, ?string $collation): array
    {
        $copy = new \ReflectionMethod(AddressMatcher::class, 'copyOf');
        $copy->setAccessible(true);
        return $copy->invoke(null, $type, $length, $charset, $collation, 'fans');
    }
}
