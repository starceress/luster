<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\BackupRecord;
use Luster\Import\ImportBackup;
use Luster\Import\ImportOptions;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\InMemorySettings;
use PHPUnit\Framework\TestCase;

/**
 * Which backup an import needs (ImportBackup), the record of checked backups
 * (BackupRecord), and which of them counts before Run (Fanatically Phase 7, unit 7-5b;
 * the plan's design D and Star's S3 = A).
 */
final class BackupRecordTest extends TestCase
{
    private const NOW = 1_800_000_000;

    // -----------------------------------------------------------------------
    // Which kind an import needs
    // -----------------------------------------------------------------------

    /** @param array<string,string> $scope */
    private static function kind(string $source, array $scope): string
    {
        return ImportBackup::kindFor($source, ImportOptions::fromPost(['source' => $source] + $scope));
    }

    public function testOnlyAListingAdminOverwriteWithCodesNeedsTheCompleteBackup(): void
    {
        self::assertSame('complete', self::kind('listing-admin', ['conflict_strategy' => 'overwrite', 'import_codes' => '1']));

        self::assertSame('database', self::kind('listing-admin', ['conflict_strategy' => 'skip', 'import_codes' => '1']), 'Skip keeps every file');
        self::assertSame('database', self::kind('listing-admin', ['conflict_strategy' => 'overwrite']), 'No codes, no code pictures');
        foreach (['enthusiast', 'fanatically', 'codesort', 'bellabuffs', 'fanupdate'] as $source) {
            self::assertSame('database', self::kind($source, ['conflict_strategy' => 'overwrite', 'import_codes' => '1']), $source);
        }
        self::assertStringContainsString('uploads', ImportBackup::why('listing-admin', ImportOptions::fromPost(['source' => 'listing-admin', 'conflict_strategy' => 'overwrite', 'import_codes' => '1'])));
    }

    public function testACompleteBackupCoversEveryImportAndTheOthersOnlyADatabaseOne(): void
    {
        self::assertTrue(BackupRecord::covers('complete', 'complete'));
        self::assertTrue(BackupRecord::covers('complete', 'database'));
        self::assertTrue(BackupRecord::covers('database', 'database'));
        self::assertTrue(BackupRecord::covers('rollback', 'database'));
        self::assertFalse(BackupRecord::covers('database', 'complete'), 'A database backup has no uploads');
        self::assertFalse(BackupRecord::covers('rollback', 'complete'), 'The updater\'s backup has no uploads');
        self::assertFalse(BackupRecord::covers('everything', 'database'));
    }

    // -----------------------------------------------------------------------
    // Which backup counts
    // -----------------------------------------------------------------------

    public function testTheNewestCoveringBackupFromTheLast24HoursCounts(): void
    {
        $made = [
            'database' => ['at' => self::NOW - 3600, 'bytes' => 10],
            'rollback' => ['at' => self::NOW - 60, 'bytes' => 20],
            'complete' => ['at' => self::NOW - 7200, 'bytes' => 30],
        ];

        self::assertSame(['profile' => 'rollback', 'at' => self::NOW - 60, 'bytes' => 20], BackupRecord::counting($made, 'database', self::NOW));
        self::assertSame(['profile' => 'complete', 'at' => self::NOW - 7200, 'bytes' => 30], BackupRecord::counting($made, 'complete', self::NOW), 'Only the complete one covers it');
    }

    public function testABackupCountsFor24HoursAndNoLongerOrFromTheFuture(): void
    {
        $at = static fn(int $at): array => ['database' => ['at' => $at, 'bytes' => 1]];

        self::assertNotNull(BackupRecord::counting($at(self::NOW - BackupRecord::COUNTS_FOR_SECONDS), 'database', self::NOW), 'Exactly 24 hours');
        self::assertNull(BackupRecord::counting($at(self::NOW - BackupRecord::COUNTS_FOR_SECONDS - 1), 'database', self::NOW), 'A second more');
        self::assertNull(BackupRecord::counting($at(self::NOW + 1), 'database', self::NOW), 'A note from after now: when was it made?');
        self::assertNull(BackupRecord::counting([], 'database', self::NOW));
        self::assertNull(BackupRecord::counting(['database' => ['at' => self::NOW, 'bytes' => 1], 'rollback' => ['at' => self::NOW, 'bytes' => 1]], 'complete', self::NOW));
    }

    // -----------------------------------------------------------------------
    // The record
    // -----------------------------------------------------------------------

    public function testANoteIsReadBackWithItsTimeAndSize(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'lstr_bk');
        file_put_contents($zip, str_repeat('z', 1234));
        $record = new BackupRecord(new InMemorySettings());

        try {
            self::assertTrue($record->note('database', $zip, self::NOW - 5));
            self::assertTrue($record->note('complete', $zip, self::NOW - 9));
        } finally {
            unlink($zip);
        }

        self::assertSame([
            'complete' => ['at' => self::NOW - 9, 'bytes' => 1234],
            'database' => ['at' => self::NOW - 5, 'bytes' => 1234],
        ], self::sorted($record->made()));
    }

    public function testANoteThatIsntLustersIsLeftOut(): void
    {
        $settings = new InMemorySettings();
        $settings->set('backup_checked_database', 'not json');
        $settings->set('backup_checked_complete', '{"at":"yesterday","bytes":1}');
        $settings->set('backup_checked_rollback', '{"at":' . self::NOW . ',"bytes":-1}');

        self::assertSame([], (new BackupRecord($settings))->made());
    }

    public function testARecordThatCantBeReadSaysSo(): void
    {
        $this->expectException(\PDOException::class);
        (new BackupRecord(self::failingSettings()))->made();
    }

    public function testANoteThatCantBeSavedNeverStopsTheBackup(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'lstr_bk');
        $log = ini_set('error_log', tempnam(sys_get_temp_dir(), 'lstr_log'));
        try {
            self::assertFalse((new BackupRecord(self::failingSettings()))->note('database', $zip, self::NOW));
            self::assertFalse((new BackupRecord(new InMemorySettings()))->note('everything', $zip, self::NOW), 'An unknown kind isn\'t noted');
        } finally {
            unlink((string) ini_get('error_log'));
            ini_set('error_log', (string) $log);
            unlink($zip);
        }
    }

    /** @param array<string, array{at:int, bytes:int}> $made */
    private static function sorted(array $made): array
    {
        ksort($made);
        return $made;
    }

    private static function failingSettings(): SiteSettingsRepo
    {
        return new class extends SiteSettingsRepo {
            public function __construct()
            {
                // No database: every read and write fails.
            }

            public function getStrict(string $key): ?string
            {
                throw new \PDOException('no such table: lstr_site_settings');
            }

            public function setStrict(string $key, ?string $value): void
            {
                throw new \PDOException('no such table: lstr_site_settings');
            }
        };
    }
}
