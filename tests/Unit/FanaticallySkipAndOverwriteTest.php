<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 2C, part 1: Skip means skip, Overwrite means overwrite.
 *
 *  - Skip changes nothing on a listing Luster already has, apart from filling in a
 *    blank opened date or description, and the preview says which (S3).
 *  - Overwrite takes the description from Fanatically, an empty one included.
 *  - A Luster listing several Fanatically listings go into gets its own fields from
 *    the one with the lowest ID, on every import, and only that one gives it its
 *    address (C9).
 *  - Skip never touches or copies a picture; Overwrite only changes one when a new
 *    one was copied.
 */
final class FanaticallySkipAndOverwriteTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';

    /** A real 1x1 PNG, so the image copier's finfo check accepts it. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** Where the Fanatically site's pictures are (image_path). */
    private string $siteDir = '';

    /** Luster's public folder for this test, so copies never land in the real uploads/. */
    private string $publicDir = '';

    protected function setUp(): void
    {
        $base            = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_fn_2c_' . bin2hex(random_bytes(6));
        $this->siteDir   = $base . DIRECTORY_SEPARATOR . 'site';
        $this->publicDir = $base . DIRECTORY_SEPARATOR . 'public';
        foreach (['affiliates', 'joined', 'wishlist'] as $kind) {
            mkdir($this->siteDir . "/images/{$kind}", 0777, true);
        }
        mkdir($this->publicDir . '/uploads', 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeTree(dirname($this->siteDir));
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /** @return array<string, array{0: string}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    /** @param array<string,string> $more */
    private function import(PDO $src, PDO $tgt, string $strategy, array $more = ['import_listings' => '1']): ImportResult
    {
        return $this->runImport($src, $tgt, $this->options($more + ['conflict_strategy' => $strategy]), $this->publicDir);
    }

    /** @return array<string,mixed> */
    private static function listing(PDO $tgt, int $id): array
    {
        $st = $tgt->prepare(
            'SELECT o.title, o.url, o.opened, s.description, s.approved_by, s.last_updated, s.for_adoption
               FROM owned o LEFT JOIN lstr_fanlisting_settings s ON s.fanlisting_id = o.listingid WHERE o.listingid = :id'
        );
        $st->execute(['id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> Fanatically listing id => Luster listing */
    private static function listingRecords(PDO $tgt): array
    {
        $out = [];
        foreach ($tgt->query("SELECT external_id, listing_id FROM lstr_listing_external_refs WHERE source = 'fanatically:test-site'")->fetchAll() as $r) {
            $out[(int) $r['external_id']] = (int) $r['listing_id'];
        }
        ksort($out);
        return $out;
    }

    // ------------------------------------------------------------------
    // Listings shared by several Fanatically listings (C9)
    // ------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testASharedListingTakesItsFieldsFromTheLowestIdEveryTime(string $strategy): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 3, 'Moon Mirror', self::MOON);
        $src->exec("UPDATE listings SET opened_date = '2001-01-01', description = '' WHERE id = 1");
        $src->exec("UPDATE listings SET opened_date = '2003-03-03', description = 'Three', approved_by = 'tfl', for_adoption = 1 WHERE id = 3");
        $tgt  = $this->makeOwnedTarget();
        $note = 'Its title, description, dates, picture and settings come from "Moon" (#1), the one with the lowest ID, every time you import.';

        self::assertSomeWarningContains($this->previewRow($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => $strategy]), 'Owned Listings')['warnings'], $note);
        foreach ([1, 2] as $run) {
            $row = $this->resultRow($this->import($src, $tgt, $strategy), 'Owned Listings');
            self::assertSomeWarningContains($row['warnings'], $note, "Run {$run}");
        }

        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn());
        self::assertSame(
            ['title' => 'Moon', 'url' => self::MOON, 'opened' => '2001-01-01', 'description' => null, 'approved_by' => '', 'last_updated' => null, 'for_adoption' => 0],
            self::listing($tgt, 1),
            "Moon Mirror's fields don't win by coming later, and don't fill Moon's blanks",
        );
        self::assertSame([1 => 1, 3 => 1], self::listingRecords($tgt), 'Both are on record');
    }

    public function testASharedListingAlreadyInLusterTakesTheLowestIdsFieldsUnderOverwrite(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 3, 'Moon Mirror', self::MOON);
        $src->exec("UPDATE listings SET description = 'One' WHERE id = 1");
        $src->exec("UPDATE listings SET description = 'Three' WHERE id = 3");
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("INSERT INTO owned (dbtable, title, subject, url) VALUES ('moon_fl', 'Old', 'Old', 'https://fans.test/moon')");

        $this->import($src, $tgt, 'overwrite');

        self::assertSame(['Moon', 'One'], [self::listing($tgt, 1)['title'], self::listing($tgt, 1)['description']]);
    }

    public function testOnlyTheLowestIdGivesASharedListingItsAddress(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Too', self::MOON);
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, 'skip'); // both on record, in one listing

        // Moon Too moves in Fanatically, and a third listing is at Moon's address.
        $src->exec("UPDATE listings SET url = 'https://fans.test/elsewhere' WHERE id = 2");
        $this->addSourceListing($src, 3, 'Moon Three', self::MOON);
        $this->import($src, $tgt, 'overwrite');

        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'Moon Three goes into Moon, which kept its address');
        self::assertSame(['Moon', self::MOON], [self::listing($tgt, 1)['title'], self::listing($tgt, 1)['url']]);
        self::assertSame([1 => 1, 2 => 1, 3 => 1], self::listingRecords($tgt));
    }

    /** Deletes Fanatically listing #1 once the import has planned where everything goes. */
    private static function deleteListingOneWhileImporting(TracingPdo $src): void
    {
        $reads = 0;
        $src->beforeStatement = static function (string $sql) use ($src, &$reads): void {
            if (str_contains($sql, 'SELECT * FROM `listings` ORDER BY id ASC') && ++$reads === 2) {
                $src->quiet('DELETE FROM listings WHERE id = 1');
            }
        };
    }

    public function testADeletedLeadStopsTheListingsAfterIt(): void
    {
        $src = $this->makeSource($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Too', self::MOON);
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, 'skip'); // both on record, in one listing

        // Moon Too moves, a new listing joins it there, and Moon is deleted after
        // the import planned with it still there: Moon kept the listing at its
        // address, so Moon Three got a new listing of its own.
        $src->exec("UPDATE listings SET url = 'https://fans.test/elsewhere' WHERE id = 2");
        $this->addSourceListing($src, 3, 'Moon Three', 'https://fans.test/elsewhere');
        $this->addSourceMember($src, 3, 'three@fans.test');
        self::deleteListingOneWhileImporting($src);
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_members' => '1']), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertContains(
            "Fanatically listing #1 was deleted in Fanatically while this import was running. The 2 listing(s) after it weren't imported, "
            . 'because where they belong was worked out with it still there. Import again to bring them over.',
            $row['errors'],
        );
        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'No second listing at the new address');
        self::assertSame(['Moon', self::MOON], [self::listing($tgt, 1)['title'], self::listing($tgt, 1)['url']], 'Moon Too took nothing over');
        self::assertSame([1 => 1, 2 => 1], self::listingRecords($tgt));
        $dbtable = (string) $tgt->query('SELECT dbtable FROM owned WHERE listingid = 1')->fetchColumn();
        self::assertSame(0, (int) $tgt->query("SELECT COUNT(*) FROM `{$dbtable}`")->fetchColumn(), "Moon Three's member went nowhere");

        // Importing again plans without Moon: one listing at the new address.
        $this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_members' => '1']);
        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn());
        self::assertSame(['Moon Too', 'https://fans.test/elsewhere'], [self::listing($tgt, 1)['title'], self::listing($tgt, 1)['url']]);
        self::assertSame([1 => 1, 2 => 1, 3 => 1], self::listingRecords($tgt));
        self::assertSame(['three@fans.test'], $tgt->query("SELECT email FROM `{$dbtable}`")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testADeletedLeadThatMovedItsListingStopsTheListingsAfterIt(): void
    {
        $src = $this->makeSource($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, 'skip');

        // Moon moves and a new listing takes its old address. The plan moves Moon's
        // listing away from it, so the new one would be a second listing there
        // once Moon, deleted, never moves.
        $src->exec("UPDATE listings SET url = 'https://fans.test/elsewhere' WHERE id = 1");
        $this->addSourceListing($src, 2, 'New Moon', self::MOON);
        self::deleteListingOneWhileImporting($src);
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertSomeWarningContains($row['errors'], 'Fanatically listing #1 was deleted in Fanatically while this import was running. The 1 listing(s) after it');
        self::assertSame([['Moon', self::MOON]], $tgt->query('SELECT title, url FROM owned')->fetchAll(PDO::FETCH_NUM));
    }

    public function testADeletedListingThatIsntALeadStopsNothing(): void
    {
        $src = $this->makeSource($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $tgt = $this->makeOwnedTarget();
        $this->import($src, $tgt, 'skip');

        // Moon Mirror shares Moon's listing without being its lead, so no other
        // row was planned around it, and deleting it after the plan stops nothing.
        $this->addSourceListing($src, 3, 'Moon Mirror', self::MOON);
        $this->addSourceListing($src, 4, 'Star', 'https://fans.test/star');
        $reads = 0;
        $src->beforeStatement = static function (string $sql) use ($src, &$reads): void {
            if (str_contains($sql, 'SELECT * FROM `listings` ORDER BY id ASC') && ++$reads === 2) {
                $src->quiet('DELETE FROM listings WHERE id = 3');
            }
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertSame([], $row['errors']);
        self::assertSame(['Moon', 'Sun', 'Star'], $tgt->query('SELECT title FROM owned ORDER BY listingid')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([1 => 1, 2 => 2, 4 => 3], self::listingRecords($tgt));
    }

    // ------------------------------------------------------------------
    // Skip only fills blanks (S3); Overwrite overwrites
    // ------------------------------------------------------------------

    private function existingMoon(PDO $tgt, string $opened = 'NULL', string $description = "''"): void
    {
        $tgt->exec("INSERT INTO owned (dbtable, title, subject, url, opened) VALUES ('moon_fl', 'My Moon', 'My Moon', 'https://fans.test/moon', {$opened})");
        $tgt->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, last_updated, approved_by, queue_updates, description, for_adoption)
                    VALUES (1, '2020-01-01', '', 0, {$description}, 0)");
    }

    private function moonFromFanatically(): PDO
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $src->exec("UPDATE listings SET opened_date = '2001-01-01', description = 'From Fanatically', approved_by = 'tfl',
                    last_updated = '2024-02-02 10:00:00', for_adoption = 1 WHERE id = 1");
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('hold_update_for_approval', '1')");
        return $src;
    }

    public function testSkipOnlyFillsBlanksAndThePreviewSaysWhich(): void
    {
        $src = $this->moonFromFanatically();
        $tgt = $this->makeOwnedTarget();
        $this->existingMoon($tgt);
        $note = '"Moon" is already in Luster, so Skip leaves it as it is, apart from filling in its opened date and description, which are blank there.';

        self::assertContains($note, $this->previewRow($src, $tgt, $this->options(['import_listings' => '1']), 'Owned Listings')['warnings']);
        self::assertNotContains($note, $this->previewRow($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite']), 'Owned Listings')['warnings']);

        $row = $this->resultRow($this->import($src, $tgt, 'skip'), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertSame(
            ['title' => 'My Moon', 'url' => self::MOON, 'opened' => '2001-01-01', 'description' => 'From Fanatically', 'approved_by' => '', 'last_updated' => '2020-01-01', 'for_adoption' => 0],
            self::listing($tgt, 1),
        );
        self::assertSame(0, (int) $tgt->query('SELECT queue_updates FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn());
        self::assertSame([1 => 1], self::listingRecords($tgt), 'Its record is still written');

        // Nothing is blank any more, so the preview has nothing to say.
        foreach ($this->previewRow($src, $tgt, $this->options(['import_listings' => '1']), 'Owned Listings')['warnings'] as $warning) {
            self::assertStringNotContainsString('Skip leaves it as it is', $warning);
        }
    }

    public function testSkipLeavesWhatLusterAlreadyHas(): void
    {
        $src = $this->moonFromFanatically();
        $tgt = $this->makeOwnedTarget();
        $this->existingMoon($tgt, "'1999-09-09'", "'Mine'");
        $before = self::listing($tgt, 1);

        $this->import($src, $tgt, 'skip');

        self::assertSame($before, self::listing($tgt, 1));
    }

    public function testABlankSkipCantFillIsReportedAndNothingElseChanges(): void
    {
        $src = $this->moonFromFanatically();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->existingMoon($tgt);
        $tgt->failOn = '/UPDATE lstr_fanlisting_settings SET description/';

        $row = $this->resultRow($this->import($src, $tgt, 'skip'), 'Owned Listings');
        $tgt->failOn = null;

        self::assertCount(1, $row['errors']);
        self::assertStringStartsWith("Listing 'Moon': Skip only fills in what this listing leaves blank in Luster, and Luster couldn't do that for its description", $row['errors'][0]);
        self::assertSame(['2001-01-01', '', '2020-01-01'], [self::listing($tgt, 1)['opened'], self::listing($tgt, 1)['description'], self::listing($tgt, 1)['last_updated']]);
    }

    public function testOverwriteTakesEverythingFromFanatically(): void
    {
        $src = $this->moonFromFanatically();
        $src->exec("UPDATE listings SET description = '' WHERE id = 1");
        $tgt = $this->makeOwnedTarget();
        $this->existingMoon($tgt, "'1999-09-09'", "'Mine'");

        $this->import($src, $tgt, 'overwrite');

        self::assertSame(
            ['title' => 'Moon', 'url' => self::MOON, 'opened' => '2001-01-01', 'description' => null, 'approved_by' => 'tfl', 'last_updated' => '2024-02-02', 'for_adoption' => 1],
            self::listing($tgt, 1),
            'An empty description in Fanatically clears Luster\'s',
        );
        self::assertSame(1, (int) $tgt->query('SELECT queue_updates FROM lstr_fanlisting_settings WHERE fanlisting_id = 1')->fetchColumn());
    }

    // ------------------------------------------------------------------
    // Pictures
    // ------------------------------------------------------------------

    /** A Fanatically site with an affiliate, a joined listing and a wish, each with a picture. */
    private function siteWithPictures(): PDO
    {
        $src = $this->makeSource();
        $src->exec("CREATE TABLE joined (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'current', image_file TEXT NOT NULL DEFAULT '', added_at TEXT NULL,
            category_id INTEGER NULL, link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL,
            link_redirect_url TEXT NOT NULL DEFAULT '')");
        $src->exec('CREATE TABLE joined_categories (joined_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("CREATE TABLE wishlist (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
            image_file TEXT NOT NULL DEFAULT '')");
        $src->exec("INSERT INTO affiliates (id, subject, url, image_file, listing_ids) VALUES (1, 'Friend', 'https://friend.test', 'friend.png', '[0]')");
        $src->exec("INSERT INTO joined (id, subject, url, image_file) VALUES (1, 'Joined', 'https://joined.test', 'joined.png')");
        $src->exec("INSERT INTO wishlist (id, subject, url, image_file) VALUES (1, 'Wish', 'https://wish.test', 'wish.png')");
        return $src;
    }

    private function lusterWithPictureTables(): PDO
    {
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $tgt->exec("CREATE TABLE lstr_joined (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
            category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL)");
        $tgt->exec("CREATE TABLE lstr_wishlist (
            id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted', description TEXT NULL, added_at TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $tgt->exec("INSERT INTO lstr_addons (addon_key) VALUES ('wishlist')");
        return $tgt;
    }

    private const PICTURE_STEPS = ['import_affiliates' => '1', 'import_joined' => '1', 'import_wishlist' => '1'];

    /** @return array<string,string|null> Each kind's picture in Luster */
    private static function pictures(PDO $tgt): array
    {
        return [
            'affiliate' => $tgt->query('SELECT image FROM lstr_affiliates')->fetchColumn(),
            'joined'    => $tgt->query('SELECT image FROM lstr_joined')->fetchColumn(),
            'wish'      => $tgt->query('SELECT image FROM lstr_wishlist')->fetchColumn(),
        ];
    }

    private function putPictures(): void
    {
        foreach (['affiliates' => 'friend.png', 'joined' => 'joined.png', 'wishlist' => 'wish.png'] as $kind => $file) {
            file_put_contents($this->siteDir . "/images/{$kind}/{$file}", base64_decode(self::PNG));
        }
    }

    /** @return list<string> Every file an import copied into this test's uploads folder (they start "fn_") */
    private function copiedFiles(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->publicDir . '/uploads', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_starts_with($file->getFilename(), 'fn_')) {
                $files[] = $file->getFilename();
            }
        }
        return $files;
    }

    private const PICTURE_FOLDERS = ['lstr_affiliates' => 'affiliates', 'lstr_joined' => 'joined', 'lstr_wishlist' => 'wishlist'];

    /** The bytes of each kind's picture in Luster, or null when its file isn't there. @return array<string,?string> */
    private function pictureBytes(PDO $tgt): array
    {
        $bytes = [];
        foreach (self::pictures($tgt) as $kind => $file) {
            $folder       = ['affiliate' => 'affiliates', 'joined' => 'joined', 'wish' => 'wishlist'][$kind];
            $path         = $this->publicDir . "/uploads/{$folder}/" . (string) $file;
            $bytes[$kind] = $file !== null && $file !== '' && is_file($path) ? (string) file_get_contents($path) : null;
        }
        return $bytes;
    }

    /** Imported once with no pictures to find, then given pictures of their own in Luster, really in uploads. */
    private function importedWithOldPictures(PDO $src): PDO
    {
        $tgt = $this->lusterWithPictureTables();
        $this->import($src, $tgt, 'skip', self::PICTURE_STEPS);
        foreach (self::PICTURE_FOLDERS as $table => $folder) {
            $tgt->exec("UPDATE {$table} SET image = 'old.png'");
            if (!is_dir($this->publicDir . "/uploads/{$folder}")) {
                mkdir($this->publicDir . "/uploads/{$folder}", 0777, true);
            }
            file_put_contents($this->publicDir . "/uploads/{$folder}/old.png", 'mine');
        }
        return $tgt;
    }

    /** @return int How many pictures each image row says it kept, added up */
    private static function kept(ImportResult $result): int
    {
        return (int) array_sum(array_column($result->imageRows, 'kept'));
    }

    public function testKeepExistingKeepsEveryPictureLusterHasAndCopiesNothing(): void
    {
        $src = $this->siteWithPictures();
        $tgt = $this->importedWithOldPictures($src);
        $this->putPictures();

        $result = $this->import($src, $tgt, 'skip', self::PICTURE_STEPS + ['image_path' => $this->siteDir]);

        self::assertSame(['affiliate' => 'old.png', 'joined' => 'old.png', 'wish' => 'old.png'], self::pictures($tgt));
        self::assertSame([], $this->copiedFiles(), 'Nothing is left unused in uploads');
        self::assertSame(0, $result->totalImagesCopied());
        self::assertSame(3, self::kept($result));
    }

    public function testKeepExistingFillsInAMissingPictureAndChangesNothingElse(): void
    {
        $src = $this->siteWithPictures();
        $tgt = $this->importedWithOldPictures($src);
        // The affiliate's and the wish's files are gone; the joined listing never had one.
        unlink($this->publicDir . '/uploads/affiliates/old.png');
        unlink($this->publicDir . '/uploads/wishlist/old.png');
        $tgt->exec('UPDATE lstr_joined SET image = NULL');
        $tgt->exec("UPDATE lstr_affiliates SET name = 'Renamed in Luster'");
        $before = $tgt->query('SELECT name, url, email FROM lstr_affiliates')->fetchAll();
        $this->putPictures();

        $result = $this->import($src, $tgt, 'skip', self::PICTURE_STEPS + ['image_path' => $this->siteDir]);

        self::assertSame(['affiliate' => base64_decode(self::PNG), 'joined' => base64_decode(self::PNG), 'wish' => base64_decode(self::PNG)],
            $this->pictureBytes($tgt), 'Each missing picture is filled in from Fanatically');
        self::assertCount(3, $this->copiedFiles());
        self::assertSame($before, $tgt->query('SELECT name, url, email FROM lstr_affiliates')->fetchAll(), 'Nothing else about it changes');
        self::assertSame(3, $result->totalImagesCopied());

        // Again: they're there now, so nothing is copied.
        $again = $this->import($src, $tgt, 'skip', self::PICTURE_STEPS + ['image_path' => $this->siteDir]);
        self::assertCount(3, $this->copiedFiles());
        self::assertSame(0, $again->totalImagesCopied());
        self::assertSame(3, self::kept($again));
    }

    public function testOverwriteOnlyChangesAPictureWhenANewOneWasCopied(): void
    {
        $src = $this->siteWithPictures();
        $tgt = $this->importedWithOldPictures($src);
        $options = self::PICTURE_STEPS + ['image_path' => $this->siteDir];

        // The files aren't there, so nothing can be copied: the old pictures stay.
        $this->import($src, $tgt, 'overwrite', $options);
        self::assertSame(['affiliate' => 'old.png', 'joined' => 'old.png', 'wish' => 'old.png'], self::pictures($tgt));

        // No picture in Fanatically at all: the same.
        foreach (['affiliates', 'joined', 'wishlist'] as $table) {
            $src->exec("UPDATE {$table} SET image_file = ''");
        }
        $this->import($src, $tgt, 'overwrite', $options);
        self::assertSame(['affiliate' => 'old.png', 'joined' => 'old.png', 'wish' => 'old.png'], self::pictures($tgt));

        // Once a copy works, Overwrite uses it.
        $src->exec("UPDATE affiliates SET image_file = 'friend.png'");
        $src->exec("UPDATE joined SET image_file = 'joined.png'");
        $src->exec("UPDATE wishlist SET image_file = 'wish.png'");
        $this->putPictures();
        $result = $this->import($src, $tgt, 'overwrite', $options);
        $copied = $this->copiedFiles();
        self::assertCount(3, $copied);
        foreach (self::pictures($tgt) as $kind => $picture) {
            self::assertNotSame('old.png', $picture, $kind);
            self::assertContains(basename((string) $picture), $copied, $kind);
        }
        self::assertSame(["Affiliate 'Friend'", "Joined 'Joined'", "Wish 'Wish'"],
            array_merge(...array_column($result->imageRows, 'replaced_images')), 'Each picture Overwrite replaced is named');

        // The same again: Luster's pictures are Fanatically's now, so nothing is copied.
        $again = $this->import($src, $tgt, 'overwrite', $options);
        self::assertCount(3, $this->copiedFiles(), 'No second copy');
        self::assertSame(0, $again->totalImagesCopied());
        self::assertSame(3, (int) array_sum(array_column($again->imageRows, 'already')));
    }

    public function testAnAffiliateOnSeveralListingsGetsAFileOfItsOwnOnEachRow(): void
    {
        $src = $this->siteWithPictures();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $src->exec("UPDATE affiliates SET listing_ids = '[1,2,0]'");
        $this->putPictures();
        $tgt = $this->lusterWithPictureTables();

        $this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_affiliates' => '1', 'image_path' => $this->siteDir]);

        // One file per row, so removing one row's picture never takes the others' (B2).
        self::assertCount(3, $this->copiedFiles());
        $images = $tgt->query('SELECT image FROM lstr_affiliates')->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(3, array_unique($images));
        foreach ($images as $image) {
            self::assertSame(base64_decode(self::PNG), file_get_contents($this->publicDir . '/uploads/affiliates/' . $image));
        }
        self::assertSame(3, (int) $tgt->query('SELECT COUNT(*) FROM lstr_affiliates')->fetchColumn());
    }
}
