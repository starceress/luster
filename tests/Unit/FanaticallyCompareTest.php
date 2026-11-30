<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyComparison;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\ImportFailure;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Compare with Fanatically (Unit 7-7a1, plan design F): its Listings section, on the
 * import fixture's Fanatically site and Luster. Compare starts from Fanatically's rows,
 * finds each listing in Luster only through its import record, and compares values as
 * the import writes them, so a clean import compares clean and a value the import
 * changes on purpose isn't a difference.
 */
final class FanaticallyCompareTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';
    private const SUN  = 'https://fans.test/sun';

    private static function header(): array
    {
        return ['at' => '2026-11-29T10:00:00Z', 'copy' => ['kind' => 'sql_file', 'where' => null, 'uploaded' => 1795942200]];
    }

    /** Compare with its "own" connection being the target, as the Preview tests do (an in-memory database can't be opened twice). */
    private function compare(PDO $src, PDO $tgt, array $listingMap = [], array $choices = []): FanaticallyComparison
    {
        return $this->previewAdapter($tgt)->compare($src, $tgt, $this->options($choices), self::header(), $listingMap);
    }

    /** Moon and Sun, imported. @return array{0: PDO, 1: PDO} */
    private function imported(): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN, null, 'upcoming');
        $tgt = $this->makeOwnedTarget();
        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt];
    }

    private static function lusterIdOf(PDO $tgt, int $srcId): int
    {
        $st = $tgt->prepare('SELECT listing_id FROM lstr_listing_external_refs WHERE source = :s AND external_id = :e');
        $st->execute(['s' => self::fixtureRefSource(), 'e' => (string) $srcId]);
        return (int) $st->fetchColumn();
    }

    /** @return list<string> "kind: label: what" for each listings item */
    private static function items(FanaticallyComparison $c, string $section = 'listings'): array
    {
        return array_map(static fn(array $i): string => "{$i['kind']}: {$i['label']}: {$i['what']}", $c->section($section)['items']);
    }

    // ---- Listings ------------------------------------------------------------

    public function testACleanImportComparesClean(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        $listings = $c->section('listings');
        self::assertSame(FanaticallyComparison::COMPARED, $listings['state']);
        self::assertSame(2, $listings['matched']);
        self::assertSame([], $listings['items']);
        self::assertSame('test-site', $c->sourceKey());
    }

    public function testEverySectionIsComparedAndOneThatIsntSaysSo(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        foreach (array_keys(FanaticallyComparison::SECTIONS) as $section) {
            self::assertSame(FanaticallyComparison::COMPARED, $c->section($section)['state'], $section . ': ' . $c->section($section)['why']);
        }
        // A section nothing has compared never reads as agreeing.
        $fresh = new FanaticallyComparison('2026-11-29T10:00:00Z', ['kind' => 'live', 'where' => null, 'uploaded' => null]);
        self::assertStringStartsWith('not compared yet', FanaticallyComparison::stateWords($fresh->section('collective')));
    }

    public function testStatusesTheImportChangesOnPurposeArentDifferences(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, null, 'closed');
        $this->addSourceListing($src, 2, 'Sun', self::SUN, null, 'pending');
        $this->addSourceListing($src, 3, 'Star', '', null, 'current'); // no address: inactive
        $this->addSourceListing($src, 4, 'Comet', 'https://fans.test/comet', null, 'adopted_out');
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));

        $c = $this->compare($src, $tgt);

        self::assertSame([], self::items($c));
        self::assertSame(4, $c->section('listings')['matched']);
    }

    public function testAStatusLusterDoesntKnowLeavesAnArchivedListingAsItIs(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->prepare("INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status, legacy_upcoming, legacy_trouble) VALUES (:id, 'closed', 0, 0)")
            ->execute(['id' => self::lusterIdOf($tgt, 1)]);
        $tgt->prepare('UPDATE owned SET status = 0 WHERE listingid = :id')->execute(['id' => self::lusterIdOf($tgt, 1)]);
        $src->exec("UPDATE listings SET status = 'hiatus' WHERE id = 1");
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'conflict_strategy' => 'overwrite']));
        self::assertSame('closed', $tgt->query('SELECT lifecycle_status FROM lstr_listing_lifecycle')->fetchColumn(), 'the import left it');

        self::assertSame([], self::items($this->compare($src, $tgt)));

        // A status Luster knows does say so.
        $src->exec("UPDATE listings SET status = 'pending' WHERE id = 1");
        self::assertStringContainsString('Its status is Inactive from Fanatically (Pending) but Closed in Luster', self::items($this->compare($src, $tgt))[0]);
    }

    public function testAClosedListingWhoseOwnRowSaysCurrentIsADifference(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, null, 'closed');
        $this->addSourceListing($src, 2, 'Sun', '', null, 'closed'); // no address
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        self::assertSame([], self::items($this->compare($src, $tgt)));

        // Both parts are kept, and Luster shows a listing like this as Current and Closed at once.
        $tgt->exec('UPDATE owned SET status = 2');

        self::assertSame(
            [
                "unknown: 'Moon' (Fanatically #1): Its status is Closed from Fanatically (Closed) but Closed, with its listing row saying Current in Luster. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: 'Sun' (Fanatically #2): Its status is Closed from Fanatically (Closed) but Closed, with its listing row saying Current in Luster. It was changed in Fanatically or in Luster since the import: check which is right.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testListingsSharingOneLusterListingAreComparedTheWayRunMadeIt(): void
    {
        $src = $this->makeSource();
        $src->exec('ALTER TABLE listings ADD COLUMN previous_owners TEXT NULL');
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec('CREATE TABLE listing_categories (listing_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music'), (2, 'Anime')");
        // One address, so one Luster listing: its status from #1, categories and owners from both.
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON, null, 'closed');
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1), (2, 2)');
        $src->exec("UPDATE listings SET previous_owners = '[{\"name\":\"Ann\",\"url\":\"\"}]' WHERE id = 1");
        $src->exec("UPDATE listings SET previous_owners = '[{\"name\":\"Ann\",\"url\":\"\"},{\"name\":\"Bo\",\"url\":\"\"}]' WHERE id = 2");
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name), UNIQUE (source, slug))");
        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_categories' => '1']));
        self::assertFalse($result->hasErrors(), $result->toText());
        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn(), 'one Luster listing');

        $c = $this->compare($src, $tgt);
        self::assertSame([], self::items($c), 'a clean import compares clean');
        self::assertSame(2, $c->section('listings')['matched'], 'both Fanatically listings agree');

        $tgt->exec("DELETE FROM lstr_listing_previous_owners WHERE owner_name = 'Bo'");

        self::assertSame(
            ["unknown: 'Moon' (Fanatically #1) and 'Moon Again' (Fanatically #2): It has 2 previous owner(s) in Fanatically and 1 in Luster. It was changed in Fanatically or in Luster since the import: check which is right."],
            self::items($this->compare($src, $tgt)),
            'one item for the Luster listing, naming both',
        );
    }

    public function testAStatusChangedInLusterIsUnknown(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->prepare('UPDATE owned SET status = 0 WHERE listingid = :id')->execute(['id' => self::lusterIdOf($tgt, 1)]);

        $c = $this->compare($src, $tgt);

        self::assertSame(
            ["unknown: 'Moon' (Fanatically #1): Its status is Current from Fanatically (Current) but Inactive in Luster. It was changed in Fanatically or in Luster since the import: check which is right."],
            self::items($c),
        );
        self::assertSame(1, $c->section('listings')['matched']);
    }

    public function testAStatusChangedInFanaticallySinceIsUnknownToo(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("UPDATE listings SET status = 'closed' WHERE id = 2");

        self::assertStringContainsString('Its status is Closed from Fanatically (Closed) but Upcoming in Luster', self::items($this->compare($src, $tgt))[0]);
    }

    public function testAListingDeletedInLusterIsUnknown(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->prepare('DELETE FROM owned WHERE listingid = :id')->execute(['id' => self::lusterIdOf($tgt, 2)]);

        self::assertSame(
            ["unknown: 'Sun' (Fanatically #2): Not in Luster: it was never imported, or it was deleted in Luster since."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAListingTheImportLeftOutIsExpectedWithItsReason(): void
    {
        [$src, $tgt] = $this->imported();
        $this->addSourceListing($src, 3, 'Star', 'https://fans.test/star');
        $map = [['id' => 3, 'title' => 'Star', 'luster_id' => null, 'outcome' => 'not_imported', 'reason' => 'Its address is another listing\'s']];

        self::assertSame(
            ["expected: 'Star' (Fanatically #3): Not in Luster: the import left it out (Its address is another listing's)."],
            self::items($this->compare($src, $tgt, $map)),
        );
    }

    public function testAnotherSitesRecordsDontCount(): void
    {
        [$src, $tgt] = $this->imported();

        // The same Luster, compared as another Fanatically site: none of these are its.
        $c = $this->compare($src, $tgt, [], ['fn_source_id' => 'other-site']);

        self::assertSame('other-site', $c->sourceKey());
        self::assertSame(0, $c->section('listings')['matched']);
        self::assertCount(2, $c->section('listings')['items']);
        self::assertStringContainsString('Not in Luster', self::items($c)[0]);
    }

    public function testPreviousOwnersAreCounted(): void
    {
        $src = $this->makeSource();
        $src->exec('ALTER TABLE listings ADD COLUMN previous_owners TEXT NULL');
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $src->exec("UPDATE listings SET previous_owners = '[{\"name\":\"Ann\",\"url\":\"\"},{\"name\":\"Bo\",\"url\":\"\"}]' WHERE id = 1");
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        self::assertSame([], self::items($this->compare($src, $tgt)), 'both owners came over');

        $tgt->exec("DELETE FROM lstr_listing_previous_owners WHERE owner_name = 'Bo'");

        self::assertStringContainsString('It has 2 previous owner(s) in Fanatically and 1 in Luster', self::items($this->compare($src, $tgt))[0]);
    }

    public function testAnUnusablePreviousOwnersListIsExpected(): void
    {
        $src = $this->makeSource();
        $src->exec('ALTER TABLE listings ADD COLUMN previous_owners TEXT NULL');
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $src->exec("UPDATE listings SET previous_owners = '{\"not\":\"a list\"}' WHERE id = 1");
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));

        $c = $this->compare($src, $tgt);

        self::assertSame(
            ["expected: 'Moon' (Fanatically #1): Its previous owners weren't compared: the list in Fanatically can't be used, so the import left it out. Check this listing's previous owners in Luster by hand."],
            self::items($c),
        );
        self::assertSame(0, $c->section('listings')['matched'], 'not counted as agreeing');
    }

    public function testOneSharingListingsBrokenOwnersListMeansTheyArentCompared(): void
    {
        $src = $this->makeSource();
        $src->exec('ALTER TABLE listings ADD COLUMN previous_owners TEXT NULL');
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Again', self::MOON);
        $src->exec("UPDATE listings SET previous_owners = '[{\"name\":\"Ann\",\"url\":\"\"}]' WHERE id = 1");
        $src->exec("UPDATE listings SET previous_owners = '[{}]' WHERE id = 2"); // nothing in it can be used
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['import_listings' => '1']));
        self::assertSame(['Ann'], $tgt->query('SELECT owner_name FROM lstr_listing_previous_owners')->fetchAll(PDO::FETCH_COLUMN), 'the new listing got the usable one');
        $tgt->exec('DELETE FROM lstr_listing_previous_owners');

        $c = $this->compare($src, $tgt);

        self::assertSame(
            ["expected: 'Moon' (Fanatically #1) and 'Moon Again' (Fanatically #2): Its previous owners weren't compared: the list of 'Moon Again' (Fanatically #2) in Fanatically can't be used, so the import left it out. Check this listing's previous owners in Luster by hand."],
            self::items($c),
        );
        self::assertSame(0, $c->section('listings')['matched'], 'never counted as agreeing');
    }

    public function testARunThatNeededNoSourceIdIsComparedByTheSitesAddress(): void
    {
        $src = $this->makeSource();
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('site_url', 'https://fans.test/fanatically')");
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(['fn_source_id' => '', 'import_listings' => '1']));

        // A later run that only imported KIM, with the Source ID box blank: its Options
        // don't need one, and Compare works it out anyway.
        $c = $this->compare($src, $tgt, [], ['fn_source_id' => '', 'import_kim' => '1']);

        self::assertNotSame('', $c->sourceKey());
        self::assertSame(1, $c->section('listings')['matched']);
        self::assertSame([], self::items($c));
    }

    public function testCategoriesComeThroughTheirRecords(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec('CREATE TABLE listing_categories (listing_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music'), (2, 'Anime')");
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1)');
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name), UNIQUE (source, slug))");
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (10, 'Mine', 'mine')");
        $result = $this->runImport($src, $tgt, $this->options(['import_listings' => '1', 'import_categories' => '1']));
        self::assertFalse($result->hasErrors(), $result->toText());
        self::assertSame([], self::items($this->compare($src, $tgt)), 'Music came over through its record');

        // Since: Anime (imported with the rest) given to Moon in Fanatically, Mine given to it in Luster.
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 2)');
        $tgt->prepare('INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (:id, 10)')->execute(['id' => self::lusterIdOf($tgt, 1)]);

        $what = self::items($this->compare($src, $tgt))[0];
        self::assertStringContainsString("In Fanatically it has the categor(ies) 'Anime' that the Luster listing doesn't", $what);
        self::assertStringContainsString("in Luster it has the categor(ies) 'Mine' that Fanatically doesn't", $what);

        // A category made in Fanatically since has no record: Luster doesn't have it at all.
        $src->exec("INSERT INTO categories (id, name) VALUES (3, 'Drama')");
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 3)');
        self::assertStringContainsString("'Anime', 'Drama' (1 of them not in Luster's categories)", self::items($this->compare($src, $tgt))[0]);
    }

    public function testListingsThatCantBeReadSaySo(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec('DROP TABLE lstr_listing_external_refs');

        // The database's own words go to PHP's error log, here a file of the test's.
        $log    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_compare_log_' . bin2hex(random_bytes(6));
        $before = ini_set('error_log', $log);
        try {
            $c = $this->compare($src, $tgt);
        } finally {
            ini_set('error_log', (string) $before);
            if (is_file($log)) {
                unlink($log);
            }
        }

        self::assertSame(FanaticallyComparison::UNREAD, $c->section('listings')['state']);
        self::assertStringStartsWith("Luster couldn't read the listings: ", $c->section('listings')['why']);
        self::assertSame(0, $c->section('listings')['matched'], 'never "all match"');
    }

    public function testACompareThatCantStartSaysSo(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt, [], ['fn_table_prefix' => 'bad-prefix!']);

        self::assertSame(FanaticallyComparison::UNREAD, $c->section('listings')['state']);
        self::assertStringStartsWith("Luster couldn't start comparing: ", $c->section('listings')['why']);
        self::assertSame(FanaticallyComparison::UNREAD, $c->section('members')['state'], 'every section it covers');
        self::assertSame(FanaticallyComparison::UNREAD, $c->section('collective')['state'], 'the last one too');
    }

    // ---- The result itself ---------------------------------------------------

    public function testItsSavedAndReadBackWhole(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->prepare('UPDATE owned SET status = 0 WHERE listingid = :id')->execute(['id' => self::lusterIdOf($tgt, 1)]);
        $c = $this->compare($src, $tgt);

        $back = FanaticallyComparison::fromArray(json_decode($c->encode(100_000), true));

        self::assertSame($c->toArray(), $back->toArray());
    }

    public function testADamagedOneIsRefused(): void
    {
        $data = (new FanaticallyComparison('2026-11-29T10:00:00Z', ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]))->toArray();
        foreach ([
            'format'   => static function (array $d): array { $d['format'] = 2; return $d; },
            'a state'  => static function (array $d): array { $d['sections']['listings']['state'] = 'fine'; return $d; },
            'a count'  => static function (array $d): array { $d['sections']['listings']['counts']['unknown'] = '3'; return $d; },
            'an item'  => static function (array $d): array { $d['sections']['listings']['items'] = [['kind' => 'odd', 'group' => '', 'label' => 'x', 'what' => 'y']]; return $d; },
            'the copy' => static function (array $d): array { $d['copy']['uploaded'] = 'yesterday'; return $d; },
        ] as $what => $damage) {
            try {
                FanaticallyComparison::fromArray($damage($data));
                self::fail("{$what}: read anyway");
            } catch (ImportFailure $e) {
                self::assertSame("This Compare can't be read.", $e->getMessage(), $what);
            }
        }
    }

    public function testListsAreCappedAndCountsStayWhole(): void
    {
        $c = new FanaticallyComparison('2026-11-29T10:00:00Z', ['kind' => 'live', 'where' => null, 'uploaded' => null]);
        $c->compared('listings');
        for ($i = 1; $i <= 60; $i++) {
            $c->add('listings', FanaticallyComparison::UNKNOWN, '', "#{$i}", 'differs');
        }
        $c->add('listings', FanaticallyComparison::EXPECTED, '', '#61', 'left out');

        $s = $c->section('listings');
        self::assertSame(60, $s['counts']['unknown']);
        self::assertCount(51, $s['items'], '50 of one kind, and the other kind\'s own');
        self::assertSame(10, $s['cut']);
    }

    public function testItFitsTheBudgetByHalvingItsLongestList(): void
    {
        $c = new FanaticallyComparison('2026-11-29T10:00:00Z', ['kind' => 'live', 'where' => null, 'uploaded' => null]);
        $c->compared('listings');
        for ($i = 1; $i <= 40; $i++) {
            $c->add('listings', FanaticallyComparison::UNKNOWN, '', "#{$i}", str_repeat('x', 200));
        }
        $whole = strlen($c->encode(1_000_000));

        $json = $c->encode(intdiv($whole, 3));

        self::assertLessThanOrEqual(intdiv($whole, 3), strlen($json));
        $s = FanaticallyComparison::fromArray(json_decode($json, true))->section('listings');
        self::assertSame(40, $s['counts']['unknown'], 'counts are never cut');
        self::assertSame(40, count($s['items']) + $s['cut'], 'what was cut is counted');
    }

    public function testTheTextSaysWhatItReadAndEverySection(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->prepare('DELETE FROM owned WHERE listingid = :id')->execute(['id' => self::lusterIdOf($tgt, 2)]);

        $text = implode("\n", $this->compare($src, $tgt)->textLines());

        self::assertStringContainsString('It read the SQL file you uploaded on ', $text);
        self::assertStringContainsString('Source ID: test-site', $text);
        self::assertStringContainsString('Listings: 1 agree; 0 to check, 1 unknown, 0 expected', $text);
        self::assertStringContainsString("  [Unknown] 'Sun' (Fanatically #2): Not in Luster", $text);
        self::assertStringContainsString("The collective and site-wide: 0 agree; 0 to check, 0 unknown, 0 expected", $text);
    }
}
