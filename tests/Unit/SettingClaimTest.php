<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Database;
use Luster\Support\SettingClaim;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

/**
 * SettingClaim, moved out of ScheduledChecks for Check Now. ScheduledChecksTest still
 * covers it through the runner; these check it on its own.
 */
final class SettingClaimTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = SqliteDatabase::make('CREATE TABLE lstr_site_settings (setting_key VARCHAR(100) NOT NULL PRIMARY KEY, setting_value TEXT NULL)');
    }

    public function testReadTellsAMissingRowFromANullOne(): void
    {
        self::assertSame(['exists' => false, 'value' => null], SettingClaim::read($this->db, 'timer'));

        $this->db->pdo()->exec("INSERT INTO lstr_site_settings VALUES ('timer', NULL)");
        self::assertSame(['exists' => true, 'value' => null], SettingClaim::read($this->db, 'timer'));

        $this->db->pdo()->exec("UPDATE lstr_site_settings SET setting_value = '100' WHERE setting_key = 'timer'");
        self::assertSame(['exists' => true, 'value' => '100'], SettingClaim::read($this->db, 'timer'));
    }

    public function testNoRowIsClaimedByInsertingIt(): void
    {
        self::assertTrue(SettingClaim::take($this->db, 'timer', ['exists' => false, 'value' => null], '200'));
        self::assertSame('200', SettingClaim::read($this->db, 'timer')['value']);
    }

    public function testSomeoneElseInsertingFirstMeansNotOurs(): void
    {
        $this->db->pdo()->exec("INSERT INTO lstr_site_settings VALUES ('timer', '150')");

        self::assertFalse(SettingClaim::take($this->db, 'timer', ['exists' => false, 'value' => null], '200'));
        self::assertSame('150', SettingClaim::read($this->db, 'timer')['value']);
    }

    public function testAValueIsClaimedOnlyWhileItIsStillTheOneRead(): void
    {
        $this->db->pdo()->exec("INSERT INTO lstr_site_settings VALUES ('timer', '100')");
        $seen = SettingClaim::read($this->db, 'timer');

        self::assertTrue(SettingClaim::take($this->db, 'timer', $seen, '200'));
        self::assertFalse(SettingClaim::take($this->db, 'timer', $seen, '300'), 'moved on since it was read');
        self::assertSame('200', SettingClaim::read($this->db, 'timer')['value']);
    }

    public function testANullRowIsClaimedWithIsNull(): void
    {
        $this->db->pdo()->exec("INSERT INTO lstr_site_settings VALUES ('timer', NULL)");

        self::assertTrue(SettingClaim::take($this->db, 'timer', ['exists' => true, 'value' => null], '200'));
        self::assertFalse(SettingClaim::take($this->db, 'timer', ['exists' => true, 'value' => null], '300'));
    }

    public function testTheSameValueIsNeverAClaim(): void
    {
        $this->db->pdo()->exec("INSERT INTO lstr_site_settings VALUES ('timer', '100')");

        self::assertFalse(SettingClaim::take($this->db, 'timer', ['exists' => true, 'value' => '100'], '100'));
    }

    public function testAnotherInsertFailureIsThrown(): void
    {
        $this->db->pdo()->exec("CREATE TRIGGER refuse BEFORE INSERT ON lstr_site_settings BEGIN SELECT RAISE(ABORT, 'disk full'); END");

        $this->expectException(\PDOException::class);
        SettingClaim::take($this->db, 'timer', ['exists' => false, 'value' => null], '200');
    }

    public function testDuplicateKeysOnBothServers(): void
    {
        self::assertTrue(SettingClaim::isDuplicateKey(self::pdoError(['23000', 1062, "Duplicate entry 'timer' for key 'PRIMARY'"])));
        self::assertTrue(SettingClaim::isDuplicateKey(self::pdoError(['23000', 19, 'UNIQUE constraint failed: lstr_site_settings.setting_key'])));
        self::assertFalse(SettingClaim::isDuplicateKey(self::pdoError(['23000', 1452, 'Cannot add or update a child row'])));
        self::assertFalse(SettingClaim::isDuplicateKey(self::pdoError(['HY000', 2006, 'MySQL server has gone away'])));
        self::assertFalse(SettingClaim::isDuplicateKey(new \PDOException('no info')));
    }

    /** @param array{0: string, 1: int, 2: string} $info */
    private static function pdoError(array $info): \PDOException
    {
        $e = new \PDOException($info[2]);
        $e->errorInfo = $info;

        return $e;
    }
}
