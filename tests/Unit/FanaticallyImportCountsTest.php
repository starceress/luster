<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 2C, part 3: the four counts.
 *
 *  - Every Fanatically result row says how many came over as new (created), how
 *    many changed something Luster already had (updated), how many matched
 *    something left as it is (unchanged), and how many didn't come over at all
 *    (not imported), so every row read is counted once.
 *  - imported is still created + updated and skipped is still unchanged + not
 *    imported, so the totals and other importers' rows read as before.
 *  - The report and the results page show the four.
 */
final class FanaticallyImportCountsTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';
    private const SUN  = 'https://fans.test/sun';

    private const EVERYTHING = [
        'import_listings' => '1', 'import_members' => '1', 'import_categories' => '1', 'import_affiliates' => '1',
        'import_codes' => '1', 'import_joined' => '1', 'import_wishlist' => '1', 'import_kim' => '1',
        'fn_import_adoption' => '1', 'fn_import_site_settings' => '1',
    ];

    /** A Fanatically site with every table the import reads. */
    private function site(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $src->exec('ALTER TABLE listings ADD COLUMN previous_owners TEXT NULL');
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec('CREATE TABLE listing_categories (listing_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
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
        $src->exec("CREATE TABLE adoption_applications (
            id INTEGER PRIMARY KEY, listing_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '', applied_at TEXT NULL)");
        return $src;
    }

    /** Luster, with the tables every step writes. */
    private function luster(?PDO $pdo = null): PDO
    {
        $tgt = $this->makeOwnedTarget($pdo);
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name), UNIQUE (source, slug))");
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
        $tgt->exec("CREATE TABLE lstr_adoption_applications (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NULL, admin_notes TEXT NULL,
            applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, status TEXT NOT NULL DEFAULT 'pending')");
        $tgt->exec('CREATE TABLE lstr_site_settings (setting_key TEXT NOT NULL PRIMARY KEY, setting_value TEXT NULL)');
        return $tgt;
    }

    /** @param array<string,string> $more */
    private function import(PDO $src, PDO $tgt, string $strategy, array $more = self::EVERYTHING): ImportResult
    {
        return $this->runImport($src, $tgt, $this->options($more + ['conflict_strategy' => $strategy]));
    }

    /**
     * A row's four counts, checked to add up to its imported and skipped.
     *
     * @param array<string,mixed> $row
     * @return array{0: int, 1: int, 2: int, 3: int} created, updated, unchanged, not imported
     */
    private static function four(array $row): array
    {
        self::assertTrue(ImportResult::hasFourCounts($row), "{$row['type']} has the four counts");
        self::assertSame($row['created'] + $row['updated'], $row['imported'], "{$row['type']}: imported is created + updated");
        self::assertSame($row['unchanged'] + $row['not_imported'], $row['skipped'], "{$row['type']}: skipped is unchanged + not imported");
        return [$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']];
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: int}> */
    private static function allFour(ImportResult $result): array
    {
        $out = [];
        foreach ($result->rows as $row) {
            $out[(string) $row['type']] = self::four($row);
        }
        return $out;
    }

    /** One of each thing Fanatically has, and one of each that can't come over. */
    private function everything(PDO $src): void
    {
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES (1, 'Music', NULL), (2, 'Anime', NULL), (3, '', NULL)");
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Mirror', self::MOON); // shares Moon's address
        $this->addSourceListing($src, 3, 'Sun', self::SUN);
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1)');
        $src->exec('UPDATE listings SET previous_owners = \'[{"name":"Ann","url":"https://ann.test"}]\' WHERE id = 1');
        $src->exec('UPDATE listings SET previous_owners = \'[{"name":"Ann","url":"https://ann.test"},{"name":"Bo","url":""}]\' WHERE id = 2');

        $this->addSourceMember($src, 1, 'a@fans.test', true, null, json_encode(['name' => 'Aye']));
        $this->addSourceMember($src, 3, 'b@fans.test');
        $src->exec("INSERT INTO members (listing_id, name, email) VALUES (3, 'Nobody', '')"); // no address
        $this->addSourceMember($src, 99, 'c@fans.test'); // no such listing

        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (0, '88x31', 'col.png'), (1, '50x50', 'moon.png'), (1, '50x50', '')");
        $src->exec("INSERT INTO kim (listing_id, name, email) VALUES (1, 'Kay', 'k@fans.test'), (0, 'Zed', 'z@fans.test')");
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Aff', 'https://aff.test', '[1,3]'), ('Bad', 'https://bad.test', '{nope')");
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Joined', 'https://joined.test'), (2, 'Nowhere', '')");
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Wish', 'https://wish.test')");
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (1, 1, 'Ad', 'ad@fans.test'), (2, 99, 'Gone', 'gone@fans.test')");
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('collective_name', 'Fans'), ('smtp_password', 'x'), ('theme', 'dark')");
    }

    public function testEveryRowCountsEveryThingItReadOnEveryRun(): void
    {
        $src = $this->site();
        $this->everything($src);
        $tgt = $this->luster();

        //                        new  changed  same  not imported
        $first = [
            'Categories'             => [2, 0, 0, 1], // a nameless one isn't imported
            'Owned Listings'         => [2, 0, 1, 0], // Moon Mirror goes into Moon
            'Previous Owners'        => [2, 0, 1, 0], // Ann is in both, kept once
            'Members'                => [2, 0, 0, 2], // no address; no such listing
            'Pending Member Updates' => [1, 0, 0, 0],
            'Affiliates'             => [2, 0, 0, 1], // one per listing; one unreadable
            'Codes'                  => [2, 0, 0, 1], // collective and listing; no file
            'Joined Listings'        => [1, 0, 0, 1], // no address
            'Wishlist'               => [1, 0, 0, 0],
            'KIM List'               => [1, 0, 0, 1], // no listing
            'Adoption Applications'  => [1, 0, 0, 1], // no such listing
            'Site Settings'          => [1, 0, 0, 2], // an SMTP key and one Luster doesn't use
        ];
        self::assertSame($first, array_intersect_key(self::allFour($this->import($src, $tgt, 'overwrite')), $first), 'First run');

        $again = [
            'Categories'             => [0, 0, 2, 1], // Luster keeps its own name, and nothing moved
            'Owned Listings'         => [0, 2, 1, 0],
            'Previous Owners'        => [0, 0, 3, 0], // already as Fanatically has them
            'Members'                => [0, 2, 0, 2],
            'Pending Member Updates' => [0, 0, 1, 0], // already queued, as it is
            'Affiliates'             => [0, 2, 0, 1],
            'Codes'                  => [0, 2, 0, 1],
            'Joined Listings'        => [0, 1, 0, 1],
            'Wishlist'               => [0, 1, 0, 0],
            'KIM List'               => [0, 1, 0, 1],
            'Adoption Applications'  => [0, 1, 0, 1],
            'Site Settings'          => [0, 1, 0, 2],
        ];
        self::assertSame($again, array_intersect_key(self::allFour($this->import($src, $tgt, 'overwrite')), $again), 'Update matching records');

        $keep = [
            'Categories'             => [0, 0, 2, 1],
            'Owned Listings'         => [0, 0, 3, 0],
            'Previous Owners'        => [0, 0, 3, 0],
            'Members'                => [0, 0, 2, 2],
            'Pending Member Updates' => [0, 0, 1, 0],
            'Affiliates'             => [0, 0, 2, 1],
            'Codes'                  => [0, 0, 2, 1],
            'Joined Listings'        => [0, 0, 1, 1],
            'Wishlist'               => [0, 0, 1, 0],
            'KIM List'               => [0, 0, 1, 1],
            'Adoption Applications'  => [0, 0, 1, 1],
            'Site Settings'          => [0, 0, 1, 2],
        ];
        $result = $this->import($src, $tgt, 'skip');
        self::assertSame($keep, array_intersect_key(self::allFour($result), $keep), 'Keep existing');
        self::assertSame(0, $result->totalImported());
        self::assertSame(20 + 10, $result->totalSkipped(), 'Every unchanged (20) and not-imported (10) row, totalled as before');
    }

    public function testRowsThatCantStartStillHaveTheFourCounts(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->makeOwnedTarget(); // no lstr_categories, no add-on tables

        $result = $this->import($src, $tgt, 'skip', ['import_listings' => '1', 'import_categories' => '1', 'import_wishlist' => '1']);
        foreach ($result->rows as $row) {
            self::four($row);
        }
    }

    // ------------------------------------------------------------------
    // Listings
    // ------------------------------------------------------------------

    /** A listing Luster already has at $url, with a blank description and no categories. */
    private static function lusterListing(PDO $tgt, string $title, string $url): int
    {
        $tgt->prepare("INSERT INTO owned (dbtable, title, subject, url, catid) VALUES (:d, :t, :t, :u, '')")
            ->execute(['d' => strtolower($title) . '_fl', 't' => $title, 'u' => $url]);
        return (int) $tgt->lastInsertId();
    }

    public function testKeepExistingCountsAFilledInBlankAsUpdated(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $src->exec("UPDATE listings SET description = 'All about the moon.' WHERE id = 1");
        $tgt = $this->luster();
        self::lusterListing($tgt, 'Moon', self::MOON);
        self::lusterListing($tgt, 'Sun', self::SUN);

        $only = ['import_listings' => '1'];
        self::assertSame([0, 1, 1, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $only), 'Owned Listings')), "Moon's blank description is filled in");
        self::assertSame([0, 0, 2, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $only), 'Owned Listings')), 'Then nothing is blank');
    }

    public function testKeepExistingCountsAListingThatGetsCategoriesAsUpdated(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music')");
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Mirror', self::MOON);
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (2, 1)');
        $tgt = $this->luster();
        self::lusterListing($tgt, 'Moon', self::MOON);

        $more = ['import_listings' => '1', 'import_categories' => '1'];
        self::assertSame([0, 1, 1, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $more), 'Owned Listings')), 'It had none, so it gets them, counted once');
        self::assertSame([0, 0, 2, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $more), 'Owned Listings')), 'Then it has some');
    }

    public function testListingsAStopKeptItFromReachingCountAsNotImported(): void
    {
        $src = $this->site($this->makeTracingPdo());
        foreach ([1 => 'Moon', 2 => 'Sun', 3 => 'Star'] as $id => $title) {
            $this->addSourceListing($src, $id, $title, 'https://fans.test/' . strtolower($title));
        }
        $tgt = $this->luster();

        // Sun's address changes after the import worked out where everything goes.
        $reads = 0;
        $src->beforeStatement = static function (string $sql) use ($src, &$reads): void {
            if (str_contains($sql, 'SELECT * FROM `listings` ORDER BY id ASC') && ++$reads === 2) {
                $src->quiet("UPDATE listings SET url = 'https://fans.test/elsewhere' WHERE id = 2");
            }
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite', ['import_listings' => '1']), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertNotSame([], $row['errors']);
        self::assertSame([1, 0, 0, 2], self::four($row), 'Moon came over; Sun and Star, after it, didn\'t');
    }

    // ------------------------------------------------------------------
    // Steps that stop, or can't start
    // ------------------------------------------------------------------

    public function testAffiliatesAStopKeptItFromReachingCountEveryPlacement(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        // One for the collective, then one for the collective and both listings.
        $src->exec("INSERT INTO affiliates (subject, url, listing_ids) VALUES ('Col', 'https://col.test', ''), ('All', 'https://all.test', '[0,1,2]')");
        $tgt = $this->luster($this->makeTracingPdo());

        // The first affiliate's record can't be saved, and its new row can't be
        // taken back out, so the step stops there.
        $armed               = false;
        $tgt->noTransactions = true;
        $tgt->failWhen       = static function (string $sql) use (&$armed): bool {
            if (str_starts_with($sql, 'INSERT INTO `lstr_affiliates`')) {
                $armed = true;
                return false;
            }
            return $armed && (str_contains($sql, 'INSERT INTO `lstr_import_records`') || str_starts_with($sql, 'DELETE FROM `lstr_affiliates`'));
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_affiliates' => '1']), 'Affiliates');
        $tgt->failWhen = null;

        self::assertStringContainsString("The rest of this step wasn't imported", implode(' ', $row['errors']));
        self::assertSame([0, 0, 0, 4], self::four($row), "Col's one placement and All's three, none of them imported");
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string, 3: int}> */
    public static function stepThatCantStartProvider(): array
    {
        // Row, the Luster read that fails, the Fanatically read that comes first
        // (null: none needed), and what everything() counts there when it works.
        return [
            'categories' => ['Categories', '/^SELECT id, name, slug, source, parent_id FROM lstr_categories$/', null, 3],
            'affiliates' => ['Affiliates', '/^SELECT id, fanlisting_id, url FROM lstr_affiliates$/', null, 3],
            'codes'      => ['Codes', '/^SELECT id, fanlisting_id, import_ref FROM lstr_codes WHERE import_ref LIKE/', null, 3],
            'joined'     => ['Joined Listings', '/^SELECT id, url FROM lstr_joined$/', null, 2],
            'wishes'     => ['Wishlist', '/^SELECT id, url FROM lstr_wishlist$/', null, 1],
            'adoption'   => ['Adoption Applications', '/^SELECT id, fanlisting_id, email FROM lstr_adoption_applications$/', null, 2],
            'queued'     => ['Pending Member Updates', '/^PRAGMA table_info\(`lstr_pending_updates`\)/', '/SELECT id, listing_id, email, pending_update FROM/', 1],
        ];
    }

    /** @dataProvider stepThatCantStartProvider */
    public function testAStepThatCantStartCountsWhatItReadAsNotImported(string $type, string $lusterRead, ?string $after, int $read): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->everything($src);
        $tgt = $this->luster($this->makeTracingPdo());

        $armed = $after === null;
        $src->beforeStatement = static function (string $sql) use ($after, &$armed): void {
            $armed = $armed || preg_match((string) $after, $sql) === 1;
        };
        $failed = false;
        $tgt->failWhen = static function (string $sql) use ($lusterRead, &$armed, &$failed): bool {
            if (!$failed && $armed && preg_match($lusterRead, $sql) === 1) {
                return $failed = true;
            }
            return false;
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), $type);
        $src->beforeStatement = null;
        $tgt->failWhen        = null;

        self::assertTrue($failed, 'The read failed');
        self::assertNotSame([], $row['errors']);
        self::assertSame([0, 0, 0, $read], self::four($row), 'Everything it read, none of it imported');
    }

    public function testCodesItCouldntGetToAfterAFailedReadCountAsNotImported(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->everything($src);
        $tgt = $this->luster();

        // Every code was read up front; then the first batch can't be.
        $src->failOn    = '/^SELECT \* FROM `codes` WHERE id <= :upTo ORDER BY id LIMIT/';
        $src->failTimes = 1;
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Codes');
        $src->failOn = null;

        self::assertStringContainsString('Could not read codes', implode(' ', $row['errors']));
        self::assertSame([0, 0, 0, 3], self::four($row), 'All three, none of them imported');
    }

    // ------------------------------------------------------------------
    // Categories and queued updates
    // ------------------------------------------------------------------

    public function testACategoryCountsAsUpdatedOnlyWhenItMoves(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music'), (2, 'Anime')");
        $tgt = $this->luster();
        $only = ['import_categories' => '1'];
        $this->import($src, $tgt, 'overwrite', $only);

        $src->exec('UPDATE categories SET parent_id = 1 WHERE id = 2');
        self::assertSame([0, 0, 2, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $only), 'Categories')), 'Skip never moves one');
        self::assertSame([0, 1, 1, 0], self::four($this->resultRow($this->import($src, $tgt, 'overwrite', $only), 'Categories')), 'Anime moves under Music');
        self::assertSame([0, 0, 2, 0], self::four($this->resultRow($this->import($src, $tgt, 'overwrite', $only), 'Categories')), 'Already there');
    }

    public function testAQueuedUpdateLusterAlreadyHandledCountsAsUnchanged(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceMember($src, 1, 'a@fans.test', true, null, json_encode(['name' => 'Aye']));
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_members' => '1'];

        self::assertSame([1, 0, 0, 0], self::four($this->resultRow($this->import($src, $tgt, 'skip', $more), 'Pending Member Updates')));
        $tgt->exec('DELETE FROM lstr_pending_updates'); // approved in Luster
        $row = $this->resultRow($this->import($src, $tgt, 'skip', $more), 'Pending Member Updates');

        self::assertSame([0, 0, 1, 0], self::four($row));
        self::assertContains("1 request(s) were already approved or rejected in Luster, so they weren't queued again.", $row['warnings']);
    }

    /**
     * A queued country is kept as Fanatically had it ("Wales"), so a request handled before
     * Migration 121 still matches its saved fingerprint and isn't queued again; it only
     * becomes United Kingdom when it's applied (QueuedUpdateApplier).
     */
    public function testAQueuedCountryIsKeptAsItCameSoAHandledRequestStaysHandled(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceMember($src, 1, 'a@fans.test', true, null, json_encode(['name' => 'Aye', 'country' => 'Wales']));
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_members' => '1'];

        $this->import($src, $tgt, 'skip', $more);
        $queued = json_decode((string) $tgt->query('SELECT changes FROM lstr_pending_updates')->fetchColumn(), true);
        self::assertSame('Wales', $queued['country'] ?? null);

        $tgt->exec('DELETE FROM lstr_pending_updates'); // handled in Luster
        $row = $this->resultRow($this->import($src, $tgt, 'skip', $more), 'Pending Member Updates');
        self::assertSame([0, 0, 1, 0], self::four($row));
    }

    // ------------------------------------------------------------------
    // The report and the results page
    // ------------------------------------------------------------------

    private static function renderResult(ImportResult $result): string
    {
        $base_url    = 'https://luster.test';
        $source      = 'fanatically';
        $source_name = 'Fanatically';
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/templates/admin/import/import-wizard/result.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testTheReportAndTheResultsPageShowTheFour(): void
    {
        $result = new ImportResult([
            ['type' => 'Members', 'imported' => 3, 'skipped' => 7, 'created' => 2, 'updated' => 1, 'unchanged' => 3, 'not_imported' => 4,
             'warnings' => [], 'errors' => [], 'skipped_items' => [['label' => 'c@fans.test', 'reason' => 'Listing not imported']]],
            ['type' => 'Old Style', 'imported' => 5, 'skipped' => 2, 'warnings' => [], 'errors' => [],
             'skipped_items' => [['label' => 'x', 'reason' => 'y']]],
        ], [], 1.0, 'fanatically_1x');

        $text = $result->toText();
        self::assertStringContainsString(sprintf('%-30s  imported: 3  skipped: 7  (new: 2, updated: 1, unchanged: 3, not imported: 4)', 'Members'), $text);
        self::assertStringContainsString(sprintf('%-30s  imported: 5  skipped: 2', 'Old Style') . "\n", $text, "A row without them reads as before");
        self::assertStringContainsString('Total imported: 8  Total skipped: 9', $text);

        $html = self::renderResult($result);
        self::assertStringContainsString('<span class="mem-url">2 new, 1 updated</span>', $html);
        self::assertStringContainsString('<span class="mem-url">3 unchanged, 4 not imported</span>', $html);
        self::assertStringContainsString('View 1 Skipped Item ', $html, 'Only what it lists, not the unchanged ones');
        self::assertStringContainsString('View 2 Skipped Items ', $html, 'A row without them counts its skipped number, as before');
        self::assertSame(2, substr_count($html, 'class="mem-url"'), 'Only the row with the four gets them');
    }
}
