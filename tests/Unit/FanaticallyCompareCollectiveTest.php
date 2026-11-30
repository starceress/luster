<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyComparison;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Compare's collective and site-wide part (Unit 7-7c, plan design F): collective codes
 * (by import_ref), collective affiliates (their 'collective' placement's record), joined
 * listings, wishes, adoption applications and categories (each through its import
 * record), compared the way the import writes them; records whose Fanatically row is
 * gone; and a part Luster has no table for.
 */
final class FanaticallyCompareCollectiveTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';

    private static function header(): array
    {
        return ['at' => '2026-11-29T10:00:00Z', 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]];
    }

    private function options77(): \Luster\Import\ImportOptions
    {
        return $this->options([
            'import_listings' => '1', 'import_categories' => '1', 'import_joined' => '1', 'import_wishlist' => '1',
            'fn_import_adoption' => '1', 'import_codes' => '1', 'import_affiliates' => '1',
        ]);
    }

    private function compare(PDO $src, PDO $tgt): FanaticallyComparison
    {
        return $this->previewAdapter($tgt)->compare($src, $tgt, $this->options77(), self::header());
    }

    /** A Fanatically site with one of each collective kind, and Luster with their tables; imported. @return array{0: PDO, 1: PDO} */
    private function imported(): array
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec("CREATE TABLE joined (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'current', image_file TEXT NOT NULL DEFAULT '', added_at TEXT NULL,
            category_id INTEGER NULL, link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL,
            link_redirect_url TEXT NOT NULL DEFAULT '')");
        $src->exec("CREATE TABLE wishlist (
            id INTEGER PRIMARY KEY, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
            category TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
            image_file TEXT NOT NULL DEFAULT '')");
        $src->exec("CREATE TABLE adoption_applications (
            id INTEGER PRIMARY KEY, listing_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '', applied_at TEXT NULL)");
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Japan'), (2, 'Anime')");
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Rain', 'https://joined.test/rain'), (2, 'Hail', 'https://joined.test/hail')");
        $src->exec("INSERT INTO wishlist (id, subject, url, type) VALUES (1, 'Snow', 'https://wish.test/snow', 'wanted')");
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email, url) VALUES (1, 1, 'Ada', 'ada@fans.test', 'https://ada.test')");
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (0, '88x31', 'all.gif')");
        $src->exec("INSERT INTO affiliates (subject, url, email, listing_ids) VALUES ('All', 'https://aff.test/all', 'all@aff.test', '')");

        $tgt = $this->makeOwnedTarget();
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
            category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
            description TEXT NULL, added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        $tgt->exec("CREATE TABLE lstr_adoption_applications (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NULL, admin_notes TEXT NULL,
            applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, status TEXT NOT NULL DEFAULT 'pending')");
        $tgt->exec("INSERT OR IGNORE INTO lstr_addons (addon_key) VALUES ('Wishlist'), ('Adoption')");

        $result = $this->runImport($src, $tgt, $this->options77());
        self::assertFalse($result->hasErrors(), $result->toText());
        return [$src, $tgt];
    }

    /** @return list<string> "kind: group: label: what" */
    private static function items(FanaticallyComparison $c): array
    {
        return array_map(static fn(array $i): string => "{$i['kind']}: {$i['group']}: {$i['label']}: {$i['what']}", $c->section('collective')['items']);
    }

    public function testACleanImportComparesClean(): void
    {
        [$src, $tgt] = $this->imported();

        $c = $this->compare($src, $tgt);

        self::assertSame(FanaticallyComparison::COMPARED, $c->section('collective')['state'], $c->section('collective')['why']);
        self::assertSame([], self::items($c));
        self::assertSame(8, $c->section('collective')['matched'], 'two joined, a wish, an application, two categories, a collective code and a collective affiliate');
    }

    public function testChangesOnEitherSideAreNamed(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec("UPDATE lstr_joined SET name = 'Rain Renamed' WHERE url = 'https://joined.test/rain'");
        $src->exec("UPDATE wishlist SET type = 'granted'");
        $tgt->exec("UPDATE lstr_adoption_applications SET email = 'other@fans.test'");
        $tgt->exec("UPDATE lstr_codes SET status = 'pending'");
        $src->exec("UPDATE affiliates SET subject = 'Everyone'");

        self::assertSame(
            [
                "unknown: Joined: https://joined.test/rain: Its name differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: Wishlist: Snow: Its type differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: Adoption: ada@fans.test: Its email differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: Collective codes: all.gif: Its approval differs. It was changed in Fanatically or in Luster since the import: check which is right.",
                "unknown: Collective affiliates: https://aff.test/all: Its name differs. It was changed in Fanatically or in Luster since the import: check which is right.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testRowsOnOneSideOnlyAreListed(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (3, 'Fog', 'https://joined.test/fog')"); // added since
        $tgt->exec("DELETE FROM lstr_wishlist");                                                         // removed in Luster
        $tgt->exec("DELETE FROM lstr_import_records WHERE entity = 'wishlist'");                          // (as Luster's delete does)
        $src->exec('DELETE FROM categories WHERE id = 2');                                                // removed from Fanatically
        $src->exec("UPDATE affiliates SET listing_ids = '[1]'");                                          // put on a listing

        self::assertSame(
            [
                "check: Joined: https://joined.test/fog: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "check: Wishlist: Snow: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "unknown: Categories: 'Anime': In Luster but not in Fanatically any more: removed from Fanatically since.",
                "unknown: Collective affiliates: https://aff.test/all: In Luster but not in Fanatically any more (or not collective there): removed from Fanatically, or put on a listing, since.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testARecordWhoseRowIsGoneOnBothSidesIsntListed(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec('DELETE FROM joined WHERE id = 2');
        $tgt->exec("DELETE FROM lstr_joined WHERE url = 'https://joined.test/hail'"); // its record left behind
        $src->exec('DELETE FROM affiliates');
        $tgt->exec('DELETE FROM lstr_affiliates');

        $c = $this->compare($src, $tgt);

        self::assertSame([], self::items($c));
        self::assertSame(6, $c->section('collective')['matched']);
    }

    public function testWhatTheImportLeavesOutIsExpected(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (3, 'Nowhere', '  ')");
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (4, 'Twice', 'https://joined.test/twice/')");
        $tgt->exec("INSERT INTO lstr_joined (name, url) VALUES ('Twice A', 'https://joined.test/twice'), ('Twice B', 'https://joined.test/twice')");
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (2, 'Sleet', 'https://wish.test/sleet')");
        $tgt->exec("INSERT INTO lstr_wishlist (subject, url) VALUES ('Sleet A', 'https://wish.test/sleet'), ('Sleet B', 'https://wish.test/sleet')");
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (2, 1, 'Bo', 'Bo@fans.test')");
        $moon = (int) $tgt->query("SELECT fanlisting_id FROM lstr_adoption_applications")->fetchColumn();
        $tgt->exec("INSERT INTO lstr_adoption_applications (fanlisting_id, name, email) VALUES ({$moon}, 'Bo A', 'bo@fans.test'), ({$moon}, 'Bo B', 'BO@fans.test ')");
        $src->exec("INSERT INTO categories (id, name) VALUES (3, '  ')");

        self::assertSame(
            [
                "expected: Joined: Nowhere: Not in Luster: it has no address, and Luster needs one.",
                "expected: Joined: https://joined.test/twice: Not in Luster: Luster has 2 joined listings at this address, so the import couldn't tell which one this is.",
                "expected: Wishlist: Sleet: Not in Luster: Luster has 2 wishes at this address, so the import couldn't tell which one this is.",
                "expected: Adoption: bo@fans.test: Not in Luster: Luster has 2 applications from this address for this listing, so the import couldn't tell which one this is.",
                "expected: Categories: Category #3: Not in Luster: it has no name.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testRowsTheImportLeavesOutNowArentCalledRemoved(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec('UPDATE adoption_applications SET listing_id = 99 WHERE id = 1'); // a listing not in Luster
        $src->exec("UPDATE codes SET file_name = '' WHERE listing_id = 0");
        $src->exec("UPDATE joined SET url = '' WHERE id = 2");
        $src->exec("UPDATE categories SET name = '' WHERE id = 2");

        self::assertSame(
            [
                "expected: Joined: Hail: Not compared: the import leaves it out now, as it has no address, and Luster needs one.",
                "expected: Adoption: ada@fans.test: Not compared: the import leaves it out now, as the listing it's for isn't in Luster (see Listings).",
                "expected: Categories: Category #2: Not compared: the import leaves it out now, as it has no name.",
                "expected: Collective codes: Code #1: Not compared: the import leaves it out now. It has no file name in Fanatically.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testCollectiveCodesTheImportLeavesOutAreExpected(): void
    {
        [$src, $tgt] = $this->imported();
        $long = str_repeat('a', 252) . '.gif';
        $src->exec("INSERT INTO codes (listing_id, size_label, file_name) VALUES (0, '88x31', 'duplicate.gif'), (0, '88x31', '{$long}'), (0, '88x31', 'once.gif'), (0, '', ''),
            (0, 'small', 'multi.gif'), (0, 'big', 'multi.gif')");
        // Two copies no import owns, which can't be told apart; one it could claim; and a
        // copy under a size Luster can't read, of a code Fanatically has in two such sizes.
        $tgt->exec("INSERT INTO lstr_codes (fanlisting_id, filename, name, width, height) VALUES
            (NULL, 'd1.gif', 'duplicate.gif', 88, 31), (NULL, 'd2.gif', 'duplicate.gif', 88, 31), (NULL, 'o.gif', 'once.gif', 88, 31),
            (NULL, 'm.gif', 'multi.gif', 0, 0)");
        $multi = "Not in Luster: This collective code comes in sizes Luster can't read as width x height (small, big), so it can't tell which copy already in Luster is which. Add or update it on the collective codes page.";

        self::assertSame(
            [
                "expected: Collective codes: duplicate.gif: Not in Luster: Luster already has 2 copies of this collective code that can't be told apart, so it was left alone. Update it on the collective codes page.",
                "expected: Collective codes: " . \Luster\Import\PictureLabel::of($long) . ": Not in Luster: Its filename is longer than 255 characters, so Luster can't keep track of it between imports.",
                "check: Collective codes: once.gif: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "expected: Collective codes: Code #5: Not in Luster: It has no file name in Fanatically.",
                "expected: Collective codes: multi.gif: {$multi}",
                "expected: Collective codes: multi.gif: {$multi}",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testWithoutCodeTrackingColumnsCollectiveCodesSaySo(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec('ALTER TABLE lstr_codes DROP COLUMN import_source_file'); // Migration 104 not run

        $c = $this->compare($src, $tgt);

        self::assertSame(
            ["check: Collective codes: 1 in Fanatically: Not compared: Luster's codes table can't tell which codes an import brought in yet (it needs Migration 104: run the migration page)."],
            self::items($c),
        );
        self::assertSame(7, $c->section('collective')['matched'], 'everything but the code');
    }

    public function testOneLusterRowAtTheAddressIsStillACheck(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (3, 'Once', 'https://joined.test/once')");
        $tgt->exec("INSERT INTO lstr_joined (name, url) VALUES ('Once', 'https://joined.test/once')"); // Run would claim it
        // Two at Rain's address, but Rain's own record holds one: Run would claim the other.
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (4, 'Rain Again', 'https://joined.test/rain')");
        $tgt->exec("INSERT INTO lstr_joined (name, url) VALUES ('Rain Again', 'https://joined.test/rain')");

        self::assertSame(
            [
                "check: Joined: https://joined.test/once: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
                "check: Joined: https://joined.test/rain: In Fanatically but not in Luster: it was added to Fanatically after the import, or it was removed in Luster since.",
            ],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAnApplicationForAListingNotInLusterIsExpected(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (2, 99, 'Far', 'far@fans.test')");

        self::assertSame(
            ["expected: Adoption: far@fans.test: Not in Luster: the listing it's for isn't in Luster (see Listings)."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAPartLusterHasNoTableForSaysSo(): void
    {
        [$src, $tgt] = $this->imported();
        $tgt->exec('DROP TABLE lstr_wishlist'); // its add-on uninstalled

        self::assertSame(
            ["check: Wishlist: 1 in Fanatically: Luster has no lstr_wishlist table (its add-on isn't installed, or these were never imported), so none of them are in Luster."],
            self::items($this->compare($src, $tgt)),
        );
    }

    public function testAPartFanaticallyDoesntHaveHasNothingToCompare(): void
    {
        [$src, $tgt] = $this->imported();
        $src->exec('DROP TABLE joined');

        $c = $this->compare($src, $tgt);

        self::assertSame([], self::items($c));
        self::assertSame(6, $c->section('collective')['matched'], 'everything but the joined');
    }
}
