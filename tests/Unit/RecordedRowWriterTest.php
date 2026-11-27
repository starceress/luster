<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\RecordedRowWriter;
use Luster\Repositories\ImportRecordRepo;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A row and its import record are saved together, and a failed save is put back
 * by its kind: a new row removed, an overwritten one set back (never deleted),
 * a claimed one never touched. A table that can't roll back is put right by hand.
 */
final class RecordedRowWriterTest extends TestCase
{
    private const RECORD = ['source' => 'fanatically:a', 'entity' => 'wishlist', 'external_id' => '7', 'placement' => '', 'fingerprint' => null];

    private function pdo(): TracingPdo
    {
        $pdo = TracingPdo::memory();
        $pdo->exec("CREATE TABLE lstr_import_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
            placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
            UNIQUE (source, entity, external_id, placement))");
        $pdo->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO lstr_wishlist (subject, url) VALUES ('Moon', 'https://moon.test')");
        return $pdo;
    }

    private static function writer(PDO $pdo): RecordedRowWriter
    {
        return new RecordedRowWriter($pdo, new ImportRecordRepo($pdo));
    }

    /** @return list<array<string,mixed>> */
    private static function wishes(PDO $pdo): array
    {
        return $pdo->query('SELECT * FROM lstr_wishlist ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<string> */
    private static function records(PDO $pdo): array
    {
        return array_map(static fn(array $r): string => "{$r['external_id']}={$r['target_id']}",
            $pdo->query('SELECT external_id, target_id FROM lstr_import_records ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testEachKindOfSaveWritesItsRowAndRecord(): void
    {
        $pdo = $this->pdo();

        $new = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);
        self::assertSame([RecordedRowWriter::SAVED, 2], [$new['outcome'], $new['id']]);

        $over = self::writer($pdo)->save('lstr_wishlist', 1, ['subject' => 'Moon II'], ['external_id' => '8'] + self::RECORD);
        $claim = self::writer($pdo)->save('lstr_wishlist', 2, null, ['external_id' => '9'] + self::RECORD);
        self::assertSame([RecordedRowWriter::SAVED, RecordedRowWriter::SAVED], [$over['outcome'], $claim['outcome']]);

        self::assertSame(['Moon II', 'Sun'], array_column(self::wishes($pdo), 'subject'));
        self::assertSame(['7=2', '8=1', '9=2'], self::records($pdo));
    }

    /** @return array<string, array{0: bool}> */
    public static function engineProvider(): array
    {
        return ['a table that rolls back' => [false], 'a table that can\'t (MyISAM)' => [true]];
    }

    /** @dataProvider engineProvider */
    public function testANewRowWhoseRecordFailsIsRemoved(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = $myisam;
        $pdo->failOn         = '/INSERT INTO `lstr_import_records`/';

        $result = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::NOT_SAVED, $result['outcome']);
        self::assertCount(1, self::wishes($pdo), 'The new wish is gone again');
        self::assertSame([], self::records($pdo));
    }

    /** @dataProvider engineProvider */
    public function testAnOverwrittenRowWhoseRecordFailsGetsItsOldValuesBack(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = $myisam;
        $before              = self::wishes($pdo);
        $pdo->failOn         = '/INSERT INTO `lstr_import_records`/';

        $result = self::writer($pdo)->save('lstr_wishlist', 1, ['subject' => 'Moon II', 'url' => 'https://moon2.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::NOT_SAVED, $result['outcome']);
        self::assertSame($before, self::wishes($pdo), 'Set back, not deleted');
        self::assertSame([], $pdo->statementsMatching('/DELETE FROM `lstr_wishlist`/'));
    }

    /** @dataProvider engineProvider */
    public function testAClaimWhoseRecordFailsLeavesTheRowAlone(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = $myisam;
        $before              = self::wishes($pdo);
        $pdo->failOn         = '/INSERT INTO `lstr_import_records`/';

        $result = self::writer($pdo)->save('lstr_wishlist', 1, null, self::RECORD);

        self::assertSame(RecordedRowWriter::NOT_SAVED, $result['outcome']);
        self::assertSame($before, self::wishes($pdo));
        self::assertSame([], $pdo->statementsMatching('/(UPDATE|DELETE FROM) `lstr_wishlist`/'), 'The row is never written');
    }

    public function testARowAndRecordThatCantBeRolledBackArePutBackByHand(): void
    {
        $pdo = $this->pdo();
        (new ImportRecordRepo($pdo))->save('fanatically:a', 'wishlist', '8', '', 1);
        $before              = self::wishes($pdo);
        $pdo->noTransactions = true;
        $pdo->failCommit     = true;

        // Both writes land, then the commit fails: the new record is removed, the
        // repointed one points back, and the row has its old values again.
        $new  = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);
        $pdo->failCommit = true;
        $over = self::writer($pdo)->save('lstr_wishlist', 1, ['subject' => 'Moon II'], ['external_id' => '8'] + self::RECORD);
        $pdo->failCommit = true;
        $claim = self::writer($pdo)->save('lstr_wishlist', 1, null, ['external_id' => '8'] + self::RECORD);

        self::assertSame(
            [RecordedRowWriter::NOT_SAVED, RecordedRowWriter::NOT_SAVED, RecordedRowWriter::NOT_SAVED],
            [$new['outcome'], $over['outcome'], $claim['outcome']]
        );
        self::assertSame($before, self::wishes($pdo));
        self::assertSame(['8=1'], self::records($pdo));
    }

    public function testANewRowThatCantBeRemovedStopsAndSaysWhere(): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = true;
        $pdo->failOn         = '/INSERT INTO `lstr_import_records`|DELETE FROM `lstr_wishlist`/';

        $result = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::STOP, $result['outcome']);
        self::assertStringStartsWith("Luster couldn't remove the new row again (a database error; reference ", $result['left'][0]);
        self::assertStringEndsWith(": it's still there as #2", $result['left'][0]);
    }

    public function testAnOverwrittenRowThatCantBePutBackStopsAndIsNeverDeleted(): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = true;
        $sets                = 0;
        $pdo->failWhen       = static function (string $sql) use (&$sets): bool {
            return str_contains($sql, 'INSERT INTO `lstr_import_records`')
                || (str_starts_with($sql, 'UPDATE `lstr_wishlist`') && ++$sets === 2);
        };

        $result = self::writer($pdo)->save('lstr_wishlist', 1, ['subject' => 'Moon II'], self::RECORD);

        self::assertSame(RecordedRowWriter::STOP, $result['outcome']);
        self::assertStringEndsWith(': it has the new details', $result['left'][0]);
        self::assertSame(['Moon II'], array_column(self::wishes($pdo), 'subject'));
    }

    public function testARowThatCantBeCheckedStops(): void
    {
        $pdo                 = $this->pdo();
        $pdo->noTransactions = true;
        $pdo->failOn         = '/INSERT INTO `lstr_import_records`|SELECT `id` FROM `lstr_wishlist`/';

        $result = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::STOP, $result['outcome']);
        self::assertStringStartsWith("Luster couldn't check row #2 afterwards", $result['left'][0]);
    }

    public function testARollbackThatLeavesATransactionOpenSaysSo(): void
    {
        $pdo               = $this->pdo();
        $pdo->failOn       = '/INSERT INTO `lstr_import_records`/';
        $pdo->failRollBack = true;

        $result = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::LEFT_OPEN, $result['outcome']);
        self::assertTrue($pdo->inTransaction());
        $pdo->failRollBack = false;
        $pdo->rollBack();
    }

    public function testARecordThatCantBeReadSavesNothing(): void
    {
        $pdo         = $this->pdo();
        $pdo->failOn = '/SELECT id, external_id, placement, target_id, fingerprint FROM `lstr_import_records`/';

        $result = self::writer($pdo)->save('lstr_wishlist', null, ['subject' => 'Sun', 'url' => 'https://sun.test'], self::RECORD);

        self::assertSame(RecordedRowWriter::NOT_SAVED, $result['outcome']);
        self::assertCount(1, self::wishes($pdo));
        self::assertSame([], $pdo->statementsMatching('/INSERT INTO `lstr_wishlist`/'));
    }
}
