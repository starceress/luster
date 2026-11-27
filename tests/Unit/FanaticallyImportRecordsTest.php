<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Adoption\AdoptionRepo;
use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Core\Database;
use Luster\Import\FanaticallyCategorySlugs;
use Luster\Import\ImportResult;
use Luster\Repositories\AffiliateRepo;
use Luster\Repositories\CategoryRepo;
use Luster\Repositories\ImportRecordRepo;
use Luster\Repositories\JoinedListingRepo;
use Luster\Support\FanaticallyBridgeResolver;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\ImportErrorText;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 2B, part 1: categories, joined listings, wishes, affiliates and
 * adoption applications remember which Fanatically row they came from
 * (lstr_import_records), so a second import updates them instead of adding copies,
 * and two Fanatically sites never share one.
 */
final class FanaticallyImportRecordsTest extends TestCase
{
    use FanaticallyImportFixture;

    /** @return array<string, array{0: string}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    /** @return array<string, array{0: bool}> */
    public static function engineProvider(): array
    {
        return ['a table that rolls back' => [false], 'a table that can\'t (MyISAM)' => [true]];
    }

    /** A Fanatically site with the tables these steps read. */
    private function site(): PDO
    {
        $src = $this->makeSource();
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

    /** A Luster database with the tables these steps write, shaped like the installer's. */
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
            link_status TEXT NOT NULL DEFAULT 'unchecked' CHECK (link_status IN ('unchecked','ok','dead','redirect')),
            link_checked_at TEXT NULL, link_redirect_url TEXT NULL)");
        $tgt->exec("CREATE TABLE lstr_wishlist (
            id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted' CHECK (type IN ('wanted','top','granted')),
            description TEXT NULL, added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)");
        // The CHECK stands in for the ENUM a strict server enforces.
        $tgt->exec("CREATE TABLE lstr_adoption_applications (
            id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', message TEXT NULL, admin_notes TEXT NULL,
            applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','granted')))");
        return $tgt;
    }

    /** @param array<string,string> $more */
    private function import(PDO $src, PDO $tgt, string $site = 'site-a', string $strategy = 'skip', array $more = []): ImportResult
    {
        return $this->runImport($src, $tgt, $this->options($more + [
            'fn_source_id' => $site, 'conflict_strategy' => $strategy,
        ]));
    }

    /** @return list<array<string,mixed>> */
    private static function rowsOf(PDO $tgt, string $sql): array
    {
        return $tgt->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> "source/external_id/placement" => target */
    private static function records(PDO $tgt, string $entity): array
    {
        $out = [];
        $st  = $tgt->prepare('SELECT source, external_id, placement, target_id FROM lstr_import_records WHERE entity = ? ORDER BY source, external_id, placement');
        $st->execute([$entity]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out["{$r['source']}/{$r['external_id']}/{$r['placement']}"] = (int) $r['target_id'];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Wishes
    // -----------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testWishesWithNoAddressStayApartOnEveryRun(string $strategy): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', ''), (2, 'Sun', '')");
        $tgt = $this->luster();

        $this->import($src, $tgt, 'site-a', $strategy, ['import_wishlist' => '1']);
        $this->import($src, $tgt, 'site-a', $strategy, ['import_wishlist' => '1']);

        self::assertSame(['Moon', 'Sun'], array_column(self::rowsOf($tgt, 'SELECT subject FROM lstr_wishlist ORDER BY id'), 'subject'));
        self::assertSame(['fanatically:site-a/1/' => 1, 'fanatically:site-a/2/' => 2], self::records($tgt, 'wishlist'));
    }

    public function testTwoWishesAtOneAddressStayTwoOnEveryRun(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', 'https://moon.test'), (2, 'Moon again', 'https://moon.test/')");
        $tgt = $this->luster();

        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);
        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']);

        self::assertCount(2, self::rowsOf($tgt, 'SELECT id FROM lstr_wishlist'));
        self::assertSame(['fanatically:site-a/1/' => 1, 'fanatically:site-a/2/' => 2], self::records($tgt, 'wishlist'));
    }

    public function testAWishLusterAlreadyHasIsClaimedOnce(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Theirs', 'https://moon.test')");
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_wishlist (subject, url) VALUES ('Mine', 'https://Moon.test/')");

        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);
        self::assertSame([['id' => 1, 'subject' => 'Mine']], self::rowsOf($tgt, 'SELECT id, subject FROM lstr_wishlist'), 'Skip leaves it as it is');
        self::assertSame(['fanatically:site-a/1/' => 1], self::records($tgt, 'wishlist'), 'and remembers it');

        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']);
        self::assertSame([['id' => 1, 'subject' => 'Theirs']], self::rowsOf($tgt, 'SELECT id, subject FROM lstr_wishlist'));
    }

    public function testTwoLusterWishesAtOneAddressMeanTheWishIsntImported(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Theirs', 'https://moon.test')");
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_wishlist (subject, url) VALUES ('Mine', 'https://moon.test'), ('Mine too', 'https://moon.test')");

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']), 'Wishlist');

        self::assertSame("Luster already has 2 wishes at this address, so it wasn't imported: it can't tell which one this is.", $row['skipped_items'][0]['reason']);
        self::assertSame(['Mine', 'Mine too'], array_column(self::rowsOf($tgt, 'SELECT subject FROM lstr_wishlist ORDER BY id'), 'subject'));
        self::assertSame([], self::records($tgt, 'wishlist'));
    }

    public function testAnotherSitesWishIsNeverClaimed(): void
    {
        $siteA = $this->site();
        $siteA->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'From A', 'https://moon.test')");
        $siteB = $this->site();
        $siteB->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'From B', 'https://moon.test')");
        $tgt = $this->luster();

        $this->import($siteA, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']);
        $this->import($siteB, $tgt, 'site-b', 'overwrite', ['import_wishlist' => '1']);
        $this->import($siteA, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']);

        self::assertSame(['From A', 'From B'], array_column(self::rowsOf($tgt, 'SELECT subject FROM lstr_wishlist ORDER BY id'), 'subject'));
        self::assertSame(['fanatically:site-a/1/' => 1, 'fanatically:site-b/1/' => 2], self::records($tgt, 'wishlist'));
    }

    // -----------------------------------------------------------------------
    // A row whose address (or email) changed in Fanatically
    // -----------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testAWishThatMovedMovesUnderOverwriteOnly(string $strategy): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', 'https://old.test')");
        $tgt = $this->luster();
        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);

        $src->exec("UPDATE wishlist SET url = 'https://new.test' WHERE id = 1");
        $this->import($src, $tgt, 'site-a', $strategy, ['import_wishlist' => '1']);

        $want = $strategy === 'overwrite' ? 'https://new.test' : 'https://old.test';
        self::assertSame([['id' => 1, 'url' => $want]], self::rowsOf($tgt, 'SELECT id, url FROM lstr_wishlist'));
        self::assertSame(['fanatically:site-a/1/' => 1], self::records($tgt, 'wishlist'));
    }

    /** @dataProvider strategyProvider */
    public function testAJoinedListingThatMovedMovesUnderOverwriteOnly(string $strategy): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Moon', 'https://old.test')");
        $tgt = $this->luster();
        $this->import($src, $tgt, 'site-a', 'skip', ['import_joined' => '1']);

        $src->exec("UPDATE joined SET url = 'https://new.test' WHERE id = 1");
        $this->import($src, $tgt, 'site-a', $strategy, ['import_joined' => '1']);

        $want = $strategy === 'overwrite' ? 'https://new.test' : 'https://old.test';
        self::assertSame([['id' => 1, 'url' => $want]], self::rowsOf($tgt, 'SELECT id, url FROM lstr_joined'));
        self::assertSame(['fanatically:site-a/1/' => 1], self::records($tgt, 'joined'));
    }

    /** @dataProvider strategyProvider */
    public function testAnAffiliateThatMovedMovesUnderOverwriteOnly(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (7, 'Friend', 'https://old.test', '[1,0]')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_affiliates' => '1'];
        $this->import($src, $tgt, 'site-a', 'skip', $more);

        $src->exec("UPDATE affiliates SET url = 'https://new.test' WHERE id = 7");
        $this->import($src, $tgt, 'site-a', $strategy, $more);

        $want = $strategy === 'overwrite' ? 'https://new.test' : 'https://old.test';
        self::assertSame([['id' => 1, 'url' => $want], ['id' => 2, 'url' => $want]], self::rowsOf($tgt, 'SELECT id, url FROM lstr_affiliates ORDER BY id'));
        self::assertSame(['fanatically:site-a/7/collective' => 2, 'fanatically:site-a/7/listing:1' => 1], self::records($tgt, 'affiliate'));
    }

    /** @dataProvider strategyProvider */
    public function testAnApplicationWithANewEmailGetsItUnderOverwriteOnly(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (1, 1, 'Old Name', 'old@example.test')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'fn_import_adoption' => '1'];
        $this->import($src, $tgt, 'site-a', 'skip', $more);

        $src->exec("UPDATE adoption_applications SET name = 'New Name', email = 'new@example.test' WHERE id = 1");
        $this->import($src, $tgt, 'site-a', $strategy, $more);

        $want = $strategy === 'overwrite'
            ? [['id' => 1, 'name' => 'New Name', 'email' => 'new@example.test']]
            : [['id' => 1, 'name' => 'Old Name', 'email' => 'old@example.test']];
        self::assertSame($want, self::rowsOf($tgt, 'SELECT id, name, email FROM lstr_adoption_applications'));
        self::assertSame(['fanatically:site-a/1/' => 1], self::records($tgt, 'adoption'));
    }

    // -----------------------------------------------------------------------
    // Categories
    // -----------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testSameNameCategoriesFromTwoSitesStayTwo(string $strategy): void
    {
        $siteA = $this->site();
        $siteA->exec("INSERT INTO categories (id, name) VALUES (1, 'Anime'), (2, 'Anime')");
        $siteB = $this->site();
        $siteB->exec("INSERT INTO categories (id, name) VALUES (1, 'Anime')");
        $tgt = $this->luster();

        foreach ([['site-a', $siteA], ['site-b', $siteB], ['site-a', $siteA], ['site-b', $siteB]] as [$site, $src]) {
            $this->import($src, $tgt, $site, $strategy, ['import_categories' => '1']);
        }

        self::assertSame(['Anime', 'Anime (2)', 'Anime (3)'], array_column(self::rowsOf($tgt, 'SELECT name FROM lstr_categories ORDER BY id'), 'name'));
        self::assertSame(
            ['fanatically:site-a/1/' => 1, 'fanatically:site-a/2/' => 2, 'fanatically:site-b/1/' => 3],
            self::records($tgt, 'category')
        );
    }

    /**
     * Unit 6-4b: the import saves where each of Fanatically's category links leads,
     * one CATEGORY_SLUG record per slug (Fanatically's own rule, from every category
     * in its order) under the slug's SHA-256. Fresh target, so Fanatically category
     * N is Luster category N.
     *
     * @dataProvider strategyProvider
     */
    public function testEachCategoryLinksSlugIsSavedForTheBridge(string $strategy): void
    {
        $long = trim(str_repeat('Long name ', 25)) . ' end';
        $src  = $this->site();
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES
            (1, 'Anime', NULL), (2, 'Games', NULL), (3, 'Characters', 1), (4, 'Characters', 2),
            (5, '2024', NULL), (6, '!!!', NULL), (7, 'shows!', NULL), (8, 'Shows', NULL),
            (9, " . $src->quote($long) . ', NULL), (10, ' . $src->quote($long) . ', 1)');
        $tgt = $this->luster();

        $this->import($src, $tgt, 'site-a', $strategy, ['import_categories' => '1']);
        $this->import($src, $tgt, 'site-a', $strategy, ['import_categories' => '1']);

        $longSlug = FanaticallyCategorySlugs::slug($long);
        self::assertGreaterThan(200, strlen('anime-' . $longSlug));
        $want = [];
        foreach ([
            'anime' => 1, 'games' => 2, 'anime-characters' => 3, 'games-characters' => 4,
            // Two top-level names with one slug: Fanatically's last by name ('Shows' < 'shows!'),
            // which isn't the last by id.
            'shows' => 7,
            $longSlug => 9, 'anime-' . $longSlug => 10,
        ] as $slug => $id) {
            $want['fanatically:site-a/' . FanaticallyCategorySlugs::recordId((string) $slug) . '/'] = $id;
        }
        ksort($want);
        self::assertSame($want, self::records($tgt, ImportRecordRepo::CATEGORY_SLUG), "'2024' (a number to Fanatically) and '' aren't saved");
    }

    /**
     * Importing again after a rename: the new slug leads to the category, and the old
     * one still does, so a link written before the rename keeps working.
     */
    public function testARenamedCategoryKeepsItsOldLinks(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Anime')");
        $tgt = $this->luster();
        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1']);

        $src->exec("UPDATE categories SET name = 'Manga' WHERE id = 1");
        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1']);

        self::assertSame(1, FanaticallyBridgeResolver::category($tgt, 'manga', 'site-a'));
        self::assertSame(1, FanaticallyBridgeResolver::category($tgt, 'anime', 'site-a'));
    }

    public function testOfficialCategoriesAreSharedBetweenSites(): void
    {
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (name, slug, source) VALUES ('Actors', 'actors', 'tfl')");
        foreach (['site-a', 'site-b'] as $site) {
            $src = $this->site();
            $src->exec("INSERT INTO listings (id, title, url, approved_by) VALUES (1, 'Moon', 'https://{$site}.test/moon', 'tfl')");
            $src->exec("INSERT INTO categories (id, name) VALUES (5, 'Actors')");
            $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 5)');
            $this->import($src, $tgt, $site, 'skip', ['import_categories' => '1']);
        }

        self::assertCount(1, self::rowsOf($tgt, 'SELECT id FROM lstr_categories'));
        self::assertSame(['fanatically:site-a/5/' => 1, 'fanatically:site-b/5/' => 1], self::records($tgt, 'category'));
    }

    public function testAnOfficialCategoryComesBeforeACustomOneWithItsName(): void
    {
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug, source) VALUES (1, 'Actors', 'actors', 'tfl'), (2, 'Actors', 'actors', 'custom')");
        $src = $this->site();
        $src->exec("INSERT INTO listings (id, title, url, approved_by) VALUES (1, 'Moon', 'https://site-a.test/moon', 'tfl')");
        $src->exec("INSERT INTO categories (id, name) VALUES (5, 'Actors')");
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 5)');

        $this->import($src, $tgt, 'site-a', 'skip', ['import_categories' => '1']);

        self::assertSame(['fanatically:site-a/5/' => 1], self::records($tgt, 'category'), 'The TFL one, and the custom one is left for others');
    }

    public function testCategoriesFollowTheirParentsOneLevelDeep(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES
            (1, 'Media', NULL), (2, 'Anime', 1), (3, 'Shoujo', 2),
            (4, 'Loop A', 5), (5, 'Loop B', 4), (6, 'Orphan', 99)");
        $tgt = $this->luster();

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'skip', ['import_categories' => '1']), 'Categories');

        $parents = [];
        foreach (self::rowsOf($tgt, 'SELECT c.name, p.name AS parent FROM lstr_categories c LEFT JOIN lstr_categories p ON p.id = c.parent_id ORDER BY c.id') as $r) {
            $parents[$r['name']] = $r['parent'];
        }
        self::assertSame(['Media' => null, 'Anime' => 'Media', 'Shoujo' => 'Media', 'Loop A' => null, 'Loop B' => null, 'Orphan' => null], $parents);
        self::assertSame([
            "Shoujo: it's more than one level deep in Fanatically, and Luster allows one, so it's under Media.",
            "Loop A: its parent categories in Fanatically go round in a circle, so it's a top-level category in Luster.",
            "Loop B: its parent categories in Fanatically go round in a circle, so it's a top-level category in Luster.",
            "Orphan: its parent category isn't in Fanatically anymore, so it's a top-level category in Luster.",
        ], $row['warnings']);
    }

    public function testSkipNeverMovesACategoryLusterAlreadyHad(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES (1, 'Media', NULL), (2, 'Anime', 1)");
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (name, slug, source) VALUES ('Anime', 'anime', 'custom')");

        $this->import($src, $tgt, 'site-a', 'skip', ['import_categories' => '1']);
        self::assertNull(self::rowsOf($tgt, "SELECT parent_id FROM lstr_categories WHERE name = 'Anime'")[0]['parent_id']);

        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1']);
        self::assertSame(
            'Media',
            self::rowsOf($tgt, "SELECT p.name FROM lstr_categories c JOIN lstr_categories p ON p.id = c.parent_id WHERE c.name = 'Anime'")[0]['name']
        );
    }

    public function testACustomCategoryUnderAnOfficialOneIsTopLevelAndTheOfficialOneNeverMoves(): void
    {
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (name, slug, source) VALUES ('Actors', 'actors', 'tfl'), ('Writers', 'writers', 'tfl')");
        $src = $this->site();
        $src->exec("INSERT INTO listings (id, title, url, approved_by) VALUES (1, 'Moon', 'https://moon.test', 'tfl')");
        // Actors is official and under People in Fanatically; Novelists is custom and under Writers, which is official.
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES (1, 'Actors', 3), (3, 'People', NULL), (4, 'Writers', NULL), (5, 'Novelists', 4)");
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1), (1, 4)');

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1']), 'Categories');

        $parents = [];
        foreach (self::rowsOf($tgt, 'SELECT name, parent_id FROM lstr_categories ORDER BY id') as $r) {
            $parents[$r['name']] = $r['parent_id'];
        }
        self::assertSame(['Actors' => null, 'Writers' => null, 'People' => null, 'Novelists' => null], $parents);
        self::assertSame(["Novelists: its parent, Writers, is an official TFL/TAFL category, and custom categories can't go under those in Luster, so it's a top-level category."], $row['warnings']);
    }

    /** @return array<string, ?string> Each category's name => its parent's name */
    private static function parents(PDO $tgt): array
    {
        $parents = [];
        foreach (self::rowsOf($tgt, 'SELECT c.name, p.name AS parent FROM lstr_categories c LEFT JOIN lstr_categories p ON p.id = c.parent_id ORDER BY c.id') as $r) {
            $parents[$r['name']] = $r['parent'];
        }
        return $parents;
    }

    /**
     * Luster has C under A, with A and B top-level. Fanatically has A under B and C
     * at the top: saving only A's change would leave C under A under B, two levels.
     *
     * @param \Closure(int): bool $failsUpdate Given the number of each parent update.
     * @return array{0: array<string,mixed>, 1: array<string, ?string>} The Categories row, and where each one is.
     */
    private function placeCWhileUpdatesFail(bool $myisam, \Closure $failsUpdate): array
    {
        $tgt = $this->luster($this->makeTracingPdo());
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug, parent_id) VALUES (1, 'A', 'a', NULL), (2, 'B', 'b', NULL), (3, 'C', 'c', 1)");
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES (1, 'A', 2), (2, 'B', NULL), (3, 'C', NULL)");

        $tgt->noTransactions = $myisam;
        $updates             = 0;
        $tgt->failWhen       = static function (string $sql) use ($failsUpdate, &$updates): bool {
            return str_starts_with($sql, 'UPDATE lstr_categories SET parent_id') && $failsUpdate(++$updates);
        };

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1']), 'Categories');
        $tgt->failWhen = null;
        return [$row, self::parents($tgt)];
    }

    /** @dataProvider engineProvider */
    public function testCategoryParentsThatCantAllBeSavedAreAllPutBack(bool $myisam): void
    {
        // A's change saves; C's fails.
        [$row, $parents] = $this->placeCWhileUpdatesFail($myisam, static fn(int $n): bool => $n === 2);

        self::assertSame(['A' => null, 'B' => null, 'C' => 'A'], $parents, 'As it was: one level');
        self::assertSame([
            "Categories: Luster couldn't set their parent categories (" . ImportErrorText::DATABASE . '), '
                . "so they're all where they were. Import again to place them.",
        ], ImportErrorText::blanked($row['errors']));
        self::assertSame([], $row['warnings'], "The notes would say where they went, and they didn't");
    }

    public function testCategoryParentsThatCantBePutBackSayWhereTheyAre(): void
    {
        // A's change saves; C's fails, and so does putting A back.
        [$row, $parents] = $this->placeCWhileUpdatesFail(true, static fn(int $n): bool => $n >= 2);

        self::assertSame(['A' => 'B', 'B' => null, 'C' => 'A'], $parents);
        self::assertSame([
            "Categories: Luster couldn't set their parent categories (" . ImportErrorText::DATABASE . '), '
                . "and couldn't put them all back: A is under B now. Check your categories in Luster, then import again.",
        ], ImportErrorText::blanked($row['errors']));
    }

    public function testCategoryParentsWhoseUndoIsLeftOpenStopTheImport(): void
    {
        $tgt = $this->luster($this->makeTracingPdo());
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug, parent_id) VALUES (1, 'A', 'a', NULL), (2, 'B', 'b', NULL), (3, 'C', 'c', 1)");
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name, parent_id) VALUES (1, 'A', 2), (2, 'B', NULL), (3, 'C', NULL)");
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', 'https://moon.test')");
        $updates           = 0;
        $tgt->failWhen     = static function (string $sql) use (&$updates): bool {
            return str_starts_with($sql, 'UPDATE lstr_categories SET parent_id') && ++$updates === 2;
        };
        $tgt->failRollBack = true;

        $result = $this->import($src, $tgt, 'site-a', 'overwrite', ['import_categories' => '1', 'import_wishlist' => '1']);

        self::assertStringEndsWith("and couldn't finish undoing it.", $this->resultRow($result, 'Categories')['errors'][0]);
        self::assertSame([], $tgt->statementsMatching('/SELECT id, url FROM lstr_wishlist|INSERT INTO `lstr_wishlist`/'), 'The Wishlist step never ran');
        $tgt->failRollBack = false;
        $tgt->rollBack();
    }

    // -----------------------------------------------------------------------
    // Joined listings
    // -----------------------------------------------------------------------

    public function testAJoinedListingWithNoCategoryRowsUsesItsOwnCategory(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Anime'), (2, 'Music')");
        $src->exec("INSERT INTO joined (id, subject, url, category_id) VALUES (1, 'Moon', 'https://moon.test', 2), (2, 'Sun', 'https://sun.test', 2)");
        $src->exec('INSERT INTO joined_categories (joined_id, category_id) VALUES (1, 1)');
        $tgt = $this->luster();

        $this->import($src, $tgt, 'site-a', 'skip', ['import_categories' => '1', 'import_joined' => '1']);

        self::assertSame(['Anime', 'Music'], array_column(self::rowsOf($tgt, 'SELECT category FROM lstr_joined ORDER BY id'), 'category'));
    }

    public function testTwoJoinedListingsAtOneAddressStayTwoAndOneWithNoAddressIsReported(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Moon', 'https://moon.test'), (2, 'Moon again', 'https://moon.test'), (3, 'Nowhere', '')");
        $tgt = $this->luster();

        $this->import($src, $tgt, 'site-a', 'skip', ['import_joined' => '1']);
        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'overwrite', ['import_joined' => '1']), 'Joined Listings');

        self::assertCount(2, self::rowsOf($tgt, 'SELECT id FROM lstr_joined'));
        self::assertSame(['label' => 'Nowhere', 'reason' => 'It has no address, and Luster needs one'], $row['skipped_items'][0]);
    }

    // -----------------------------------------------------------------------
    // Affiliates
    // -----------------------------------------------------------------------

    public function testAnAffiliateOnTwoListingsAndTheCollectiveHasThreeRecords(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $this->addSourceListing($src, 2, 'Sun', 'https://sun.test');
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (7, 'Friend', 'https://friend.test', '[1,2,0]')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_affiliates' => '1'];

        $this->import($src, $tgt, 'site-a', 'skip', $more);
        $this->import($src, $tgt, 'site-a', 'overwrite', $more);
        $this->import($src, $tgt, 'site-a', 'skip', $more);

        self::assertSame([[1], [2], [null]], array_map(static fn(array $r): array => [$r['fanlisting_id'] !== null ? (int) $r['fanlisting_id'] : null],
            self::rowsOf($tgt, 'SELECT fanlisting_id FROM lstr_affiliates ORDER BY id')));
        self::assertSame(['Friend', 'Friend', 'Friend'], array_column(self::rowsOf($tgt, 'SELECT name FROM lstr_affiliates ORDER BY id'), 'name'), "Fanatically's subject is Luster's name");
        self::assertSame([
            'fanatically:site-a/7/collective' => 3,
            'fanatically:site-a/7/listing:1'  => 1,
            'fanatically:site-a/7/listing:2'  => 2,
        ], self::records($tgt, 'affiliate'));
    }

    public function testAListingThatWasntImportedCostsOnlyThatPlacement(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (7, 'Friend', 'https://friend.test', '[1,5]')");
        $tgt = $this->luster();

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'skip', ['import_listings' => '1', 'import_affiliates' => '1']), 'Affiliates');

        self::assertSame(1, $row['imported']);
        self::assertSame('Fanatically listing_id 5 not imported', $row['skipped_items'][0]['reason']);
        self::assertSame(['fanatically:site-a/7/listing:1' => 1], self::records($tgt, 'affiliate'));
    }

    public function testTwoListingsSharingOneLusterListingShareOneAffiliateRow(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $this->addSourceListing($src, 2, 'Moon again', 'https://moon.test/');
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (7, 'Friend', 'https://friend.test', '[1,2]')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_affiliates' => '1'];

        $this->import($src, $tgt, 'site-a', 'overwrite', $more);
        $this->import($src, $tgt, 'site-a', 'overwrite', $more);

        self::assertCount(1, self::rowsOf($tgt, 'SELECT id FROM lstr_affiliates'));
        self::assertSame(['fanatically:site-a/7/listing:1' => 1, 'fanatically:site-a/7/listing:2' => 1], self::records($tgt, 'affiliate'));
    }

    public function testTwoAffiliatesAtOneAddressOnOneListingStayTwo(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (7, 'Friend', 'https://friend.test', '[1]'), (8, 'Friend again', 'https://friend.test', '[1]')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'import_affiliates' => '1'];

        $this->import($src, $tgt, 'site-a', 'skip', $more);
        $this->import($src, $tgt, 'site-a', 'overwrite', $more);

        self::assertCount(2, self::rowsOf($tgt, 'SELECT id FROM lstr_affiliates'));
    }

    // -----------------------------------------------------------------------
    // Adoption applications
    // -----------------------------------------------------------------------

    public function testTwoApplicationsFromOneAddressStayTwoAndArePending(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', 'https://moon.test');
        $src->exec("INSERT INTO adoption_applications (id, listing_id, name, email) VALUES (1, 1, 'Fan', 'fan@example.com'), (2, 1, 'Fan', 'FAN@example.com')");
        $tgt  = $this->luster();
        $more = ['import_listings' => '1', 'fn_import_adoption' => '1'];

        $first = $this->resultRow($this->import($src, $tgt, 'site-a', 'skip', $more), 'Adoption Applications');
        $this->import($src, $tgt, 'site-a', 'overwrite', $more);

        self::assertSame([], $first['errors']);
        self::assertSame(['pending', 'pending'], array_column(self::rowsOf($tgt, 'SELECT status FROM lstr_adoption_applications ORDER BY id'), 'status'));
    }

    // -----------------------------------------------------------------------
    // Saving a row and its record together
    // -----------------------------------------------------------------------

    public function testAWishWhoseRecordCantBeSavedIsntImportedAndARetryAddsOne(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', '')");
        $tgt = $this->luster($this->makeTracingPdo());

        $tgt->failOn = '/INSERT INTO `lstr_import_records`/';
        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']), 'Wishlist');
        $tgt->failOn = null;

        self::assertStringStartsWith("Wish 'Moon': a database error; reference ", $row['errors'][0]);
        self::assertStringEndsWith(", so it wasn't imported.", $row['errors'][0]);
        self::assertSame([], self::rowsOf($tgt, 'SELECT id FROM lstr_wishlist'));

        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);
        self::assertCount(1, self::rowsOf($tgt, 'SELECT id FROM lstr_wishlist'));
    }

    public function testAnOverwriteWhoseRecordCantBeSavedLeavesTheWishAsItWas(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Theirs', 'https://moon.test')");
        $tgt = $this->luster($this->makeTracingPdo());
        $tgt->exec("INSERT INTO lstr_wishlist (subject, url, category) VALUES ('Mine', 'https://moon.test', 'Anime')");
        $before = self::rowsOf($tgt, 'SELECT * FROM lstr_wishlist');

        $tgt->noTransactions = true;
        $tgt->failOn         = '/INSERT INTO `lstr_import_records`/';
        $this->import($src, $tgt, 'site-a', 'overwrite', ['import_wishlist' => '1']);

        self::assertSame($before, self::rowsOf($tgt, 'SELECT * FROM lstr_wishlist'), 'Set back, not deleted');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function stepProvider(): array
    {
        return [
            'categories' => ['import_categories', 'Categories', 'lstr_categories'],
            'joined'     => ['import_joined', 'Joined Listings', 'lstr_joined'],
            'wishes'     => ['import_wishlist', 'Wishlist', 'lstr_wishlist'],
            'affiliates' => ['import_affiliates', 'Affiliates', 'lstr_affiliates'],
        ];
    }

    /** @dataProvider stepProvider */
    public function testRecordsThatCantBeReadStopTheStepWithNothingWritten(string $step, string $type, string $table): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Anime')");
        $src->exec("INSERT INTO joined (id, subject, url) VALUES (1, 'Moon', 'https://moon.test')");
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', 'https://moon.test')");
        $src->exec("INSERT INTO affiliates (id, subject, url, listing_ids) VALUES (1, 'Friend', 'https://friend.test', NULL)");
        $tgt         = $this->luster($this->makeTracingPdo());
        $tgt->failOn = '/SELECT id, external_id, placement, target_id, fingerprint FROM `lstr_import_records`/';

        $row = $this->resultRow($this->import($src, $tgt, 'site-a', 'skip', [$step => '1']), $type);

        self::assertStringContainsString('what earlier imports brought in (a database error; reference ', $row['errors'][0]);
        self::assertSame([], self::rowsOf($tgt, "SELECT id FROM {$table}"));
    }

    public function testWithoutMigration115NothingIsImported(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', 'https://moon.test')");
        $tgt = $this->luster();
        $tgt->exec('DROP TABLE lstr_import_records');

        $result = $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);

        self::assertStringContainsString('Luster needs Migration 115', $this->resultRow($result, 'Database update')['errors'][0]);
        self::assertSame([], self::rowsOf($tgt, 'SELECT id FROM lstr_wishlist'));
        self::assertStringContainsString('Luster needs Migration 115', implode(' ', $this->previewWarnings($src, $tgt, $this->options(['import_wishlist' => '1']))));
    }

    // -----------------------------------------------------------------------
    // Deleting a row forgets its records
    // -----------------------------------------------------------------------

    public function testDeletingRowsInLusterForgetsTheirRecords(): void
    {
        $tgt  = $this->luster();
        $db   = $this->database($tgt);
        $repo = new ImportRecordRepo($tgt);
        foreach ([ImportRecordRepo::WISHLIST, ImportRecordRepo::ADOPTION, ImportRecordRepo::AFFILIATE, ImportRecordRepo::CATEGORY, ImportRecordRepo::JOINED] as $entity) {
            $repo->save('fanatically:a', $entity, '1', '', 1);
            $repo->save('fanatically:a', $entity, '2', '', 2);
        }
        $repo->save('fanatically:a', ImportRecordRepo::AFFILIATE, '3', '', 3);

        (new WishlistRepo($db))->delete(1);
        (new AdoptionRepo($db))->delete(1);
        (new AffiliateRepo($db))->delete(1);
        (new AffiliateRepo($db))->bulkDelete([2, 3]);
        (new CategoryRepo($db))->delete(1);
        (new JoinedListingRepo($db))->delete(1);

        $left = array_map(static fn(array $r): string => "{$r['entity']}={$r['target_id']}",
            self::rowsOf($tgt, 'SELECT entity, target_id FROM lstr_import_records ORDER BY entity, target_id'));
        self::assertSame(['adoption=2', 'category=2', 'joined=2', 'wishlist=2'], $left);
    }

    /** @return array<string, array{0: string, 1: string, 2: \Closure(Database): mixed}> */
    public static function lusterDeleteProvider(): array
    {
        return [
            'a wish'                  => [ImportRecordRepo::WISHLIST, 'lstr_wishlist', static fn(Database $db) => (new WishlistRepo($db))->delete(1)],
            'an application'          => [ImportRecordRepo::ADOPTION, 'lstr_adoption_applications', static fn(Database $db) => (new AdoptionRepo($db))->delete(1)],
            'an affiliate'            => [ImportRecordRepo::AFFILIATE, 'lstr_affiliates', static fn(Database $db) => (new AffiliateRepo($db))->delete(1)],
            'affiliates in one go'    => [ImportRecordRepo::AFFILIATE, 'lstr_affiliates', static fn(Database $db) => (new AffiliateRepo($db))->bulkDelete([1])],
            'a category'              => [ImportRecordRepo::CATEGORY, 'lstr_categories', static fn(Database $db) => (new CategoryRepo($db))->delete(1)],
            'a joined listing'        => [ImportRecordRepo::JOINED, 'lstr_joined', static fn(Database $db) => (new JoinedListingRepo($db))->delete(1)],
        ];
    }

    /**
     * @dataProvider lusterDeleteProvider
     * @param \Closure(Database): mixed $delete
     */
    public function testADeleteInLusterThatFailsKeepsItsRecord(string $entity, string $table, \Closure $delete): void
    {
        $tgt = $this->luster($this->makeTracingPdo());
        $tgt->exec("INSERT INTO lstr_wishlist (id, subject) VALUES (1, 'Moon')");
        $tgt->exec("INSERT INTO lstr_adoption_applications (id, fanlisting_id, name) VALUES (1, 1, 'Fan')");
        $tgt->exec("INSERT INTO lstr_affiliates (id, name, url) VALUES (1, 'Friend', 'https://friend.test')");
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (1, 'Anime', 'anime')");
        $tgt->exec("INSERT INTO lstr_joined (id, name, url, category_id) VALUES (1, 'Moon', 'https://moon.test', 1)");
        (new ImportRecordRepo($tgt))->save('fanatically:a', $entity, '1', '', 1);
        $tgt->failOn = "/^DELETE FROM `?{$table}`? WHERE id/";

        try {
            $delete($this->database($tgt));
            self::fail('The failed delete went unreported');
        } catch (\PDOException $e) {
            self::assertStringContainsString('DELETE FROM', $e->getMessage(), "It's the delete's own failure");
        }

        // A category's delete forgets two kinds of record: its own, and its old Fanatically links (6-4b).
        self::assertCount($entity === ImportRecordRepo::CATEGORY ? 2 : 1, $tgt->statementsMatching('/^DELETE FROM `lstr_import_records`/'), 'The record was removed before the delete failed');
        self::assertCount(1, self::rowsOf($tgt, "SELECT id FROM {$table}"));
        self::assertSame(['fanatically:a/1/' => 1], self::records($tgt, $entity), "It's back");
        self::assertSame([['category_id' => 1]], self::rowsOf($tgt, 'SELECT category_id FROM lstr_joined'), "A category's joined listings keep it too");
    }

    /** @dataProvider engineProvider */
    public function testAWishWhoseDeleteFailedIsntImportedAgain(bool $myisam): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO wishlist (id, subject, url) VALUES (1, 'Moon', '')");
        $tgt = $this->luster($this->makeTracingPdo());
        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);

        $tgt->noTransactions = $myisam;
        $tgt->failOn         = '/^DELETE FROM lstr_wishlist/';
        try {
            (new WishlistRepo($this->database($tgt)))->delete(1);
            self::fail('The failed delete went unreported');
        } catch (\PDOException) {
            $tgt->failOn = null;
        }
        $this->import($src, $tgt, 'site-a', 'skip', ['import_wishlist' => '1']);

        self::assertCount(1, self::rowsOf($tgt, 'SELECT id FROM lstr_wishlist'), 'Still one wish');
        self::assertSame(['fanatically:site-a/1/' => 1], self::records($tgt, 'wishlist'));
    }
}
