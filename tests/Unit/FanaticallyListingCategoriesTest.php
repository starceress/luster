<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically Phase 2C, part 2: listing categories (R7).
 *
 *  - Only changed when Categories was ticked, its step had no errors, and every
 *    listing's choices were read in full. Otherwise no listing's change, and the
 *    results say why.
 *  - Several Fanatically listings going into one Luster listing are combined, and
 *    the set is saved once, after all of them.
 *  - A new listing gets the set. Overwrite replaces an existing listing's, so ones
 *    Fanatically doesn't have come off; Skip only gives it to a listing with none.
 *    The preview names the listings this changes.
 *  - A save that fails is undone, and checked and put back by hand where a table
 *    can't roll back.
 */
final class FanaticallyListingCategoriesTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';
    private const SUN  = 'https://fans.test/sun';

    /** Luster's own category, which Fanatically doesn't have. */
    private const MINE = 10;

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

    /** A Fanatically site with three categories: 1 Music, 2 Anime, 3 Books. */
    private function site(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec('CREATE TABLE listing_categories (listing_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music'), (2, 'Anime'), (3, 'Books')");
        return $src;
    }

    /** Luster, shaped like the installer's, with a category of its own ("Mine"). */
    private function luster(?PDO $pdo = null): PDO
    {
        $tgt = $this->makeOwnedTarget($pdo);
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name), UNIQUE (source, slug))");
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (" . self::MINE . ", 'Mine', 'mine')");
        return $tgt;
    }

    /** A listing Luster already has, at $url, in Luster's own category "Mine" or in none. */
    private static function lusterListing(PDO $tgt, string $title, string $url, bool $inMine): int
    {
        $catid = $inMine ? '|' . self::MINE . '|' : '';
        $st    = $tgt->prepare('INSERT INTO owned (dbtable, title, subject, url, catid, category_id) VALUES (:t, :t, :t, :u, :c, :cid)');
        $st->execute(['t' => strtolower($title) . '_fl', 'u' => $url, 'c' => $catid, 'cid' => $inMine ? self::MINE : null]);
        $id = (int) $tgt->lastInsertId();
        if ($inMine) {
            $tgt->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$id}, " . self::MINE . ')');
        }
        return $id;
    }

    /** @param list<int> $categoryIds */
    private static function inCategories(PDO $src, int $listingId, array $categoryIds): void
    {
        $src->prepare('DELETE FROM listing_categories WHERE listing_id = :id')->execute(['id' => $listingId]);
        foreach ($categoryIds as $categoryId) {
            $src->prepare('INSERT INTO listing_categories (listing_id, category_id) VALUES (:l, :c)')->execute(['l' => $listingId, 'c' => $categoryId]);
        }
    }

    /** @param array<string,string> $more */
    private function import(PDO $src, PDO $tgt, string $strategy, array $more = ['import_listings' => '1', 'import_categories' => '1']): ImportResult
    {
        return $this->runImport($src, $tgt, $this->options($more + ['conflict_strategy' => $strategy]));
    }

    /** @param array<string,string> $more */
    private function previewNotes(PDO $src, PDO $tgt, string $strategy, array $more = ['import_listings' => '1', 'import_categories' => '1']): array
    {
        return $this->previewRow($src, $tgt, $this->options($more + ['conflict_strategy' => $strategy]), 'Owned Listings')['warnings'];
    }

    /**
     * A listing's categories by name: every one Luster has for it (sorted), the
     * old '|1|2|' field in order, and the main one.
     *
     * @return array{0: list<string>, 1: list<string>, 2: ?string}
     */
    private static function categoriesOf(PDO $tgt, int $listingId): array
    {
        $names = [];
        foreach ($tgt->query('SELECT id, name FROM lstr_categories')->fetchAll() as $r) {
            $names[(int) $r['id']] = (string) $r['name'];
        }
        $st = $tgt->prepare('SELECT category_id FROM lstr_listing_categories WHERE fanlisting_id = :id');
        $st->execute(['id' => $listingId]);
        $all = array_map(static fn($id): string => $names[(int) $id] ?? "#{$id}", $st->fetchAll(PDO::FETCH_COLUMN));
        sort($all);

        $st = $tgt->prepare('SELECT catid, category_id FROM owned WHERE listingid = :id');
        $st->execute(['id' => $listingId]);
        $row  = $st->fetch(PDO::FETCH_ASSOC);
        $list = array_map(static fn(string $id): string => $names[(int) $id] ?? "#{$id}", array_values(array_filter(explode('|', (string) $row['catid']))));
        $main = $row['category_id'] === null ? null : ($names[(int) $row['category_id']] ?? "#{$row['category_id']}");
        return [$all, $list, $main];
    }

    private static function listingId(PDO $tgt, string $url): int
    {
        $st = $tgt->prepare('SELECT listingid FROM owned WHERE url = :u');
        $st->execute(['u' => $url]);
        return (int) $st->fetchColumn();
    }

    // ------------------------------------------------------------------
    // Combined, then saved once
    // ------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testASharedListingGetsTheCategoriesOfEveryListingGoingIntoIt(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 3, 'Moon Mirror', self::MOON);
        self::inCategories($src, 1, [2, 1]);
        self::inCategories($src, 3, [1, 3]);
        $tgt = $this->luster();

        foreach ([1, 2] as $run) {
            $row = $this->resultRow($this->import($src, $tgt, $strategy), 'Owned Listings');
            self::assertSame([], $row['errors'], "Run {$run}");
            self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn());
            self::assertSame(
                [['Anime', 'Books', 'Music'], ['Anime', 'Music', 'Books'], 'Anime'],
                self::categoriesOf($tgt, 1),
                "Run {$run}: all of them, the lowest ID's first, and its first is the main one",
            );
        }
    }

    public function testOverwriteGivesAListingExactlyItsFanaticallyCategories(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        self::inCategories($src, 1, [1, 2]);
        self::inCategories($src, 2, [2]);
        $tgt = $this->luster($this->makeTracingPdo());
        $this->import($src, $tgt, 'overwrite');
        $moon = self::listingId($tgt, self::MOON);
        $sun  = self::listingId($tgt, self::SUN);

        // Moon is put in Luster's own category too.
        $tgt->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$moon}, " . self::MINE . ')');
        self::assertContains(
            "These listings' categories change to match Fanatically, which takes off any they only have in Luster: \"Moon\".",
            $this->previewNotes($src, $tgt, 'overwrite'),
            'Sun has the categories it has in Fanatically, so only Moon is named',
        );
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Anime', 'Music'], ['Music', 'Anime'], 'Music'], self::categoriesOf($tgt, $moon), 'Mine came off');

        self::inCategories($src, 1, [2]);
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Anime'], ['Anime'], 'Anime'], self::categoriesOf($tgt, $moon), 'Music came off');

        self::inCategories($src, 1, []);
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([[], [], null], self::categoriesOf($tgt, $moon));
        self::assertSame([['Anime'], ['Anime'], 'Anime'], self::categoriesOf($tgt, $sun));

        // Nothing to change means nothing is written.
        $tgt->statements = [];
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([], $tgt->statementsMatching('/DELETE FROM lstr_listing_categories|UPDATE `owned` SET `catid`/'));
        self::assertSame([], array_filter($this->previewNotes($src, $tgt, 'overwrite'), static fn(string $n): bool => str_contains($n, 'categories change')));
    }

    public function testSkipOnlyGivesCategoriesToAListingWithNone(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $this->addSourceListing($src, 3, 'Star', 'https://fans.test/star');
        self::inCategories($src, 1, [1]);
        self::inCategories($src, 2, [2]);
        self::inCategories($src, 3, [3]);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);
        $sun  = self::lusterListing($tgt, 'Sun', self::SUN, false);
        // Star has a category only in the old field.
        $star = self::lusterListing($tgt, 'Star', 'https://fans.test/star', false);
        $tgt->exec("UPDATE owned SET catid = '|" . self::MINE . "|' WHERE listingid = {$star}");

        self::assertContains('Skip adds categories to these listings, which have none in Luster yet: "Sun".', $this->previewNotes($src, $tgt, 'skip'));
        $row = $this->resultRow($this->import($src, $tgt, 'skip'), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
        self::assertSame([['Anime'], ['Anime'], 'Anime'], self::categoriesOf($tgt, $sun));
        self::assertSame([[], ['Mine'], null], self::categoriesOf($tgt, $star));
    }

    // ------------------------------------------------------------------
    // Only when it's safe
    // ------------------------------------------------------------------

    /** @dataProvider strategyProvider */
    public function testWithoutCategoriesTickedNoListingsCategoriesChange(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        self::inCategories($src, 1, [1]);
        self::inCategories($src, 2, [2]);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        self::assertContains(
            "Categories isn't ticked, so listings Luster already has keep their categories, and new ones won't have any yet.",
            $this->previewNotes($src, $tgt, $strategy, ['import_listings' => '1']),
        );
        $row = $this->resultRow($this->import($src, $tgt, $strategy, ['import_listings' => '1']), 'Owned Listings');

        self::assertSame([], $row['errors']);
        self::assertContains(
            "Categories wasn't ticked, so no listing's categories were changed, and new listings don't have any yet. Tick it and import again to bring them over.",
            $row['warnings'],
        );
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
        self::assertSame([[], [], null], self::categoriesOf($tgt, self::listingId($tgt, self::SUN)));
    }

    public function testWithoutCategoriesTickedNothingIsSaidWhenNoListingHasAny(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->luster();

        self::assertSame([], array_filter($this->previewNotes($src, $tgt, 'overwrite', ['import_listings' => '1']), static fn(string $n): bool => str_contains($n, 'Categories')));
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite', ['import_listings' => '1']), 'Owned Listings');
        self::assertSame([], array_filter($row['warnings'], static fn(string $n): bool => str_contains($n, 'Categories')));
    }

    public function testWithoutCategoriesTickedAReadThatFailsIsntAnError(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt = $this->luster();

        $src->failOn = '/^SELECT listing_id, category_id FROM `listing_categories`$/';
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite', ['import_listings' => '1']), 'Owned Listings');
        $src->failOn = null;

        self::assertSame([], $row['errors'], 'Nothing was going to change anyway');
        self::assertContains(
            "Categories wasn't ticked, so no listing's categories were changed, and new listings don't have any yet. Tick it and import again to bring them over.",
            $row['warnings'],
            "It can't tell whether there were any, so it says why",
        );
    }

    public function testWhenTheCategoriesStepHasErrorsNoListingsCategoriesChange(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [1, 2]);
        $tgt  = $this->luster($this->makeTracingPdo());
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        $tgt->failOn    = '/INSERT INTO `lstr_categories`/';
        $tgt->failTimes = 1;
        $result = $this->import($src, $tgt, 'overwrite');
        $tgt->failOn = null;

        self::assertNotSame([], $this->resultRow($result, 'Categories')['errors']);
        self::assertContains(
            "Categories didn't import cleanly (see above), so no listing's categories were changed. Fix that and import again to update them.",
            $this->resultRow($result, 'Owned Listings')['warnings'],
        );
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));

        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Anime', 'Music'], ['Music', 'Anime'], 'Music'], self::categoriesOf($tgt, $moon), 'The next clean import changes them');
    }

    public function testWhenTheListingsCategoriesCantBeReadNoneChange(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [1]);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        $src->failOn = '/^SELECT listing_id, category_id FROM `listing_categories`$/';
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->failOn = null;

        self::assertSame([
            "Luster couldn't read which categories your Fanatically listings are in (Simulated failure for: SELECT listing_id, category_id FROM `listing_categories`), "
                . "so no listing's categories were changed. Import again to update them.",
        ], $row['errors']);
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
    }

    public function testCategoriesWaitWhenNotEveryListingGoingIntoItWasImported(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Moon Too', self::MOON);
        self::inCategories($src, 1, [1]);
        self::inCategories($src, 2, [2]);
        $tgt = $this->luster();
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Anime', 'Music'], ['Music', 'Anime'], 'Music'], self::categoriesOf($tgt, 1));

        // Moon drops Music, and Moon Too moves after the import planned where it goes.
        self::inCategories($src, 1, [3]);
        $reads = 0;
        $src->beforeStatement = static function (string $sql) use ($src, &$reads): void {
            if (str_contains($sql, 'SELECT * FROM `listings` ORDER BY id ASC') && ++$reads === 2) {
                $src->quiet("UPDATE listings SET url = 'https://fans.test/elsewhere' WHERE id = 2");
            }
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertContains(
            "Moon: its categories weren't changed, because not every Fanatically listing that goes into it was imported this time. Import again to update them.",
            $row['warnings'],
        );
        self::assertSame([['Anime', 'Music'], ['Music', 'Anime'], 'Music'], self::categoriesOf($tgt, 1), "Moon Too's Anime isn't lost");
    }

    public function testCategoriesWaitWhenOneOfThemWasntBroughtOver(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (4, '')");
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [1, 4, 99]); // 99 isn't a category Fanatically has
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        self::assertSame([], array_filter($this->previewNotes($src, $tgt, 'overwrite'), static fn(string $n): bool => str_contains($n, 'categories change')));
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');

        self::assertContains(
            "Moon: its categories weren't changed, because Luster didn't bring over every one of them (see Categories). Import again once they're all there.",
            $row['warnings'],
        );
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));

        // Without the nameless one, 99 alone doesn't hold it up.
        self::inCategories($src, 1, [1, 99]);
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Music'], ['Music'], 'Music'], self::categoriesOf($tgt, $moon));
    }

    public function testCategoriesWaitWhenOneWasAddedInFanaticallyMidImport(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        // After Categories read 1 to 3, Fanatically gets a 4th and puts Moon in it.
        $src->beforeStatement = static function (string $sql) use ($src): void {
            if (str_contains($sql, 'SELECT listing_id, category_id FROM `listing_categories`')) {
                $src->quiet("INSERT INTO categories (id, name) VALUES (4, 'Poetry')");
                $src->quiet('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 4)');
                $src->beforeStatement = null;
            }
        };
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->beforeStatement = null;

        self::assertSame([], $row['errors']);
        self::assertContains(
            "Moon: its categories weren't changed, because one of them was added in Fanatically while this import was running. Import again to bring it over.",
            $row['warnings'],
        );
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon), "Moon doesn't lose Mine for a category Luster hasn't got yet");

        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['Poetry'], ['Poetry'], 'Poetry'], self::categoriesOf($tgt, $moon), 'The next import brings it over');
    }

    public function testCategoriesWaitWhenLusterCantCheckOneWithFanatically(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [1, 99]);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);

        $src->failOn = '/^SELECT id FROM `categories`$/';
        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $src->failOn = null;

        self::assertSame([
            "Listing 'Moon': Luster couldn't check one of its categories in Fanatically (Simulated failure for: SELECT id FROM `categories`), "
                . "so they weren't changed. Import again to update them.",
        ], $row['errors']);
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
    }

    public function testOverwriteTakesEveryCategoryOffAListingWithNoneInFanatically(): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $tgt  = $this->luster();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, true);
        $sun  = self::lusterListing($tgt, 'Sun', self::SUN, false);

        self::assertContains(
            "These listings' categories change to match Fanatically, which takes off any they only have in Luster: \"Moon\".",
            $this->previewNotes($src, $tgt, 'overwrite'),
            'No listing has categories in Fanatically, and Moon is still named',
        );
        $isCategoryNote = static fn(string $n): bool => str_contains($n, 'categories') || str_contains($n, 'Categories');
        self::assertSame([], array_values(array_filter($this->previewNotes($src, $tgt, 'skip'), $isCategoryNote)), 'Skip has nothing to add');

        $this->import($src, $tgt, 'skip');
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([[], [], null], self::categoriesOf($tgt, $moon));
        self::assertSame([[], [], null], self::categoriesOf($tgt, $sun));
    }

    public function testThePreviewKnowsAnotherSitesCategoryIsntThisSitesOwn(): void
    {
        // Moon is in a "Music" made by hand in Luster.
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (20, 'Music', 'music')");
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, false);
        $tgt->exec("UPDATE owned SET catid = '|20|', category_id = 20 WHERE listingid = {$moon}");
        $tgt->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$moon}, 20)");
        $changeNotes = fn(PDO $src, string $site): array => array_values(array_filter(
            $this->previewNotes($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_categories' => '1', 'fn_source_id' => $site]),
            static fn(string $n): bool => str_contains($n, 'categories change'),
        ));
        $import = fn(PDO $src, string $site): ImportResult
            => $this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_categories' => '1', 'fn_source_id' => $site]);

        // Site A's Music takes that one, so nothing changes, and the preview says nothing.
        $siteA = $this->site();
        $this->addSourceListing($siteA, 1, 'Moon', self::MOON);
        self::inCategories($siteA, 1, [1]);
        self::assertSame([], $changeNotes($siteA, 'site-a'));
        $import($siteA, 'site-a');
        self::assertSame([['Music'], ['Music'], 'Music'], self::categoriesOf($tgt, $moon));

        // Site B's Music can't be site A's, so it's a new one, and the preview says Moon changes.
        $siteB = $this->site();
        $this->addSourceListing($siteB, 1, 'Moon', self::MOON);
        self::inCategories($siteB, 1, [1]);
        self::assertSame(
            ["These listings' categories change to match Fanatically, which takes off any they only have in Luster: \"Moon\"."],
            $changeNotes($siteB, 'site-b'),
        );
        $import($siteB, 'site-b');
        self::assertSame([['Music (2)'], ['Music (2)'], 'Music (2)'], self::categoriesOf($tgt, $moon));
        self::assertSame([], $changeNotes($siteB, 'site-b'), 'Now it has site B\'s, nothing changes');
    }

    public function testThePreviewKnowsTwoCategoriesWithOneNameCantBothTakeOne(): void
    {
        // Fanatically has two "Music"s; Moon is only in the second.
        $src = $this->site();
        $src->exec("INSERT INTO categories (id, name) VALUES (4, 'music')");
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [4]);
        // Moon is in a "Music" made by hand in Luster, which the first one takes.
        $tgt = $this->luster();
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (20, 'Music', 'music')");
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, false);
        $tgt->exec("UPDATE owned SET catid = '|20|', category_id = 20 WHERE listingid = {$moon}");
        $tgt->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$moon}, 20)");

        self::assertContains(
            "These listings' categories change to match Fanatically, which takes off any they only have in Luster: \"Moon\".",
            $this->previewNotes($src, $tgt, 'overwrite'),
        );
        $this->import($src, $tgt, 'overwrite');
        self::assertSame([['music (2)'], ['music (2)'], 'music (2)'], self::categoriesOf($tgt, $moon));
    }

    // ------------------------------------------------------------------
    // A save that fails
    // ------------------------------------------------------------------

    /** Moon is in "Mine" in Luster and in Music and Anime in Fanatically. */
    private function moonToReplace(): array
    {
        $src = $this->site();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        self::inCategories($src, 1, [1, 2]);
        $tgt = $this->luster($this->makeTracingPdo());
        return [$src, $tgt, self::lusterListing($tgt, 'Moon', self::MOON, true)];
    }

    /** @dataProvider engineProvider */
    public function testAFailedCategorySaveIsPutBack(bool $myisam): void
    {
        /** @var TracingPdo $tgt */
        [$src, $tgt, $moon] = $this->moonToReplace();
        $tgt->noTransactions = $myisam;
        $tgt->failOn         = '/^UPDATE `owned` SET `catid`/'; // after the new links are in

        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $tgt->failOn = null;

        self::assertSame([
            "Listing 'Moon': Luster couldn't save its categories (Simulated failure for: UPDATE `owned` SET `catid` = :c0, `category_id` = :c1 WHERE `listingid` = :id), "
                . "so they're as they were. Import again to update them.",
        ], $row['errors']);
        self::assertSame([['Mine'], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon));
    }

    public function testAFailedCategorySaveThatCantBePutBackSaysSo(): void
    {
        /** @var TracingPdo $tgt */
        [$src, $tgt, $moon] = $this->moonToReplace();
        $tgt->noTransactions = true;
        $inserts             = 0;
        $tgt->failWhen       = static function (string $sql) use (&$inserts): bool {
            // Music goes in, Anime doesn't, and neither does putting Mine back.
            return str_starts_with($sql, 'INSERT INTO lstr_listing_categories') && ++$inserts >= 2;
        };

        $row = $this->resultRow($this->import($src, $tgt, 'overwrite'), 'Owned Listings');
        $tgt->failWhen = null;

        self::assertSame([
            "Listing 'Moon': Luster couldn't save its categories (Simulated failure for: INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (:fid, :cid)), "
                . "and couldn't put them back as they were. Check its categories in Luster, then import again.",
        ], $row['errors']);
        self::assertSame([[], ['Mine'], 'Mine'], self::categoriesOf($tgt, $moon), 'What the message warns about');
    }

    public function testACategorySaveWhoseUndoIsLeftOpenStopsTheImport(): void
    {
        /** @var TracingPdo $tgt */
        [$src, $tgt] = $this->moonToReplace();
        $this->addSourceMember($src, 1, 'kai@fans.test');
        $tgt->failOn       = '/^UPDATE `owned` SET `catid`/';
        $tgt->failRollBack = true;

        $result = $this->import($src, $tgt, 'overwrite', ['import_listings' => '1', 'import_categories' => '1', 'import_members' => '1']);

        self::assertStringEndsWith("and couldn't finish undoing it.", $this->resultRow($result, 'Owned Listings')['errors'][0]);
        self::assertNotNull($this->resultRow($result, 'Import stopped'));
        self::assertSame([], $tgt->statementsMatching('/INSERT INTO `moon_fl`/'), 'The Members step never ran');
        $tgt->failOn       = null;
        $tgt->failRollBack = false;
        $tgt->rollBack();
    }
}
