<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Addons\Adoption\AdoptionAddon;
use Luster\Addons\Wishlist\WishlistAddon;
use Luster\Repositories\ImportRecordRepo;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * lstr_import_records (Migration 115): reading and writing records, and forgetting
 * them when the rows they point at go.
 */
final class ImportRecordRepoTest extends TestCase
{
    private function pdo(bool $withTable = true): TracingPdo
    {
        $pdo = TracingPdo::memory();
        if ($withTable) {
            $pdo->exec("CREATE TABLE lstr_import_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
                placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
                UNIQUE (source, entity, external_id, placement))");
        }
        return $pdo;
    }

    /** @return list<string> "source/entity/external_id/placement=target" for every record */
    private static function all(PDO $pdo): array
    {
        return array_map(
            static fn(array $r): string => "{$r['source']}/{$r['entity']}/{$r['external_id']}/{$r['placement']}={$r['target_id']}",
            $pdo->query('SELECT * FROM lstr_import_records ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function testSaveAddsThenRepointsOneRecord(): void
    {
        $pdo  = $this->pdo();
        $repo = new ImportRecordRepo($pdo);

        $repo->save('fanatically:a', ImportRecordRepo::AFFILIATE, '7', 'listing:1', 10);
        $repo->save('fanatically:a', ImportRecordRepo::AFFILIATE, '7', 'collective', 11);
        $repo->save('fanatically:a', ImportRecordRepo::AFFILIATE, '7', 'listing:1', 12, str_repeat('a', 64));

        self::assertSame(['fanatically:a/affiliate/7/listing:1=12', 'fanatically:a/affiliate/7/collective=11'], self::all($pdo));
        self::assertSame(
            ['id' => 1, 'external_id' => '7', 'placement' => 'listing:1', 'target_id' => 12, 'fingerprint' => str_repeat('a', 64)],
            $repo->find('fanatically:a', ImportRecordRepo::AFFILIATE, '7', 'listing:1')
        );
        self::assertNull($repo->find('fanatically:b', ImportRecordRepo::AFFILIATE, '7', 'listing:1'));
        self::assertEqualsCanonicalizing(['7|listing:1', '7|collective'], array_keys($repo->forSource('fanatically:a', ImportRecordRepo::AFFILIATE)));
    }

    public function testHeldTargetsComeFromEverySource(): void
    {
        $pdo  = $this->pdo();
        $repo = new ImportRecordRepo($pdo);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '1', '', 5);
        $repo->save('fanatically:b', ImportRecordRepo::WISHLIST, '1', '', 6);
        $repo->save('fanatically:b', ImportRecordRepo::JOINED, '1', '', 7);

        self::assertSame([5 => true, 6 => true], $repo->heldTargets(ImportRecordRepo::WISHLIST));
    }

    public function testRestorePutsARecordBack(): void
    {
        $pdo  = $this->pdo();
        $repo = new ImportRecordRepo($pdo);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '1', '', 5);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '1', '', 9);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '2', '', 6);

        $repo->restore('fanatically:a', ImportRecordRepo::WISHLIST, '1', '', ['target_id' => 5, 'fingerprint' => null]);
        $repo->restore('fanatically:a', ImportRecordRepo::WISHLIST, '2', '', null);

        self::assertSame(['fanatically:a/wishlist/1/=5'], self::all($pdo));
    }

    public function testReadsThatFailThrowInsteadOfComingBackEmpty(): void
    {
        $pdo         = $this->pdo();
        $pdo->failOn = '/FROM `lstr_import_records`/';
        $repo        = new ImportRecordRepo($pdo);

        foreach ([
            fn() => $repo->forSource('fanatically:a', ImportRecordRepo::WISHLIST),
            fn() => $repo->heldTargets(ImportRecordRepo::WISHLIST),
            fn() => $repo->find('fanatically:a', ImportRecordRepo::WISHLIST, '1'),
        ] as $read) {
            try {
                $read();
                self::fail('A failed read came back as if it worked');
            } catch (\PDOException) {
                self::assertTrue(true);
            }
        }
    }

    /** Wishes #5 and #6, each with a record, plus a joined listing's record pointing at #5. */
    private function wishesWithRecords(TracingPdo $pdo): ImportRecordRepo
    {
        $pdo->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO lstr_wishlist (id, subject) VALUES (5, 'Moon'), (6, 'Sun')");
        $repo = new ImportRecordRepo($pdo);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '1', '', 5);
        $repo->save('fanatically:b', ImportRecordRepo::WISHLIST, '3', '', 5);
        $repo->save('fanatically:a', ImportRecordRepo::WISHLIST, '2', '', 6);
        $repo->save('fanatically:a', ImportRecordRepo::JOINED, '1', '', 5);
        return $repo;
    }

    /** @return list<int> */
    private static function wishIds(PDO $pdo): array
    {
        return array_map('intval', $pdo->query('SELECT id FROM lstr_wishlist ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    private const ALL_FOUR = ['fanatically:a/wishlist/1/=5', 'fanatically:b/wishlist/3/=5', 'fanatically:a/wishlist/2/=6', 'fanatically:a/joined/1/=5'];

    /** @return array<string, array{0: bool}> */
    public static function engineProvider(): array
    {
        return ['a table that rolls back' => [false], 'a table that can\'t (MyISAM)' => [true]];
    }

    public function testDeletingRowsForgetsOnlyThatKindsRecordsForThem(): void
    {
        $pdo  = $this->pdo();
        $repo = $this->wishesWithRecords($pdo);

        $result = $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5, 0, -1],
            static fn(): bool => $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = 5')->execute());

        self::assertTrue($result, "The delete's own answer comes back");
        self::assertSame([6], self::wishIds($pdo));
        self::assertSame(['fanatically:a/wishlist/2/=6', 'fanatically:a/joined/1/=5'], self::all($pdo));
    }

    /** @dataProvider engineProvider */
    public function testADeleteThatFailsKeepsItsRecords(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->wishesWithRecords($pdo);
        $pdo->noTransactions = $myisam;
        $pdo->failOn         = '/DELETE FROM lstr_wishlist/';

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5],
                static fn(): bool => $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = 5')->execute());
            self::fail('The failed delete went unreported');
        } catch (\PDOException $e) {
            self::assertStringContainsString('DELETE FROM lstr_wishlist', $e->getMessage(), "It's the delete's own failure");
        }

        self::assertCount(1, $pdo->statementsMatching('/^DELETE FROM `lstr_import_records` WHERE entity = \? AND target_id IN/'), 'The records were removed before the delete failed');
        self::assertSame([5, 6], self::wishIds($pdo));
        // Put back by hand, a record comes back under a new id, so in another order.
        self::assertEqualsCanonicalizing(self::ALL_FOUR, self::all($pdo), "They're back");
    }

    /** @dataProvider engineProvider */
    public function testADeleteThatAnswersFalseKeepsItsRecordsAndSaysFalse(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->wishesWithRecords($pdo);
        $pdo->noTransactions = $myisam;

        self::assertFalse($repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5], static fn(): bool => false));
        self::assertEqualsCanonicalizing(self::ALL_FOUR, self::all($pdo));
    }

    public function testADeleteThatOnlyPartlyWorkedKeepsRecordsOnlyForTheRowsStillThere(): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->wishesWithRecords($pdo);
        $pdo->noTransactions = true;

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5, 6], static function () use ($pdo): void {
                $pdo->exec('DELETE FROM lstr_wishlist WHERE id = 5');
                throw new \RuntimeException('Lost the connection');
            });
            self::fail('The failed delete went unreported');
        } catch (\RuntimeException $e) {
            self::assertSame('Lost the connection', $e->getMessage());
        }

        self::assertSame([6], self::wishIds($pdo));
        self::assertEqualsCanonicalizing(['fanatically:a/joined/1/=5', 'fanatically:a/wishlist/2/=6'], self::all($pdo), "#6's record is back; #5's stay gone");
    }

    /**
     * Categories #5 and #6: #5 has its own record and two old Fanatically links
     * leading to it (CATEGORY_SLUG), #6 one link, and a joined record points at #5.
     */
    private function categoriesWithRecords(TracingPdo $pdo): ImportRecordRepo
    {
        $pdo->exec("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO lstr_categories (id, name) VALUES (5, 'Anime'), (6, 'Books')");
        $repo = new ImportRecordRepo($pdo);
        $repo->save('fanatically:a', ImportRecordRepo::CATEGORY, '3', '', 5);
        $repo->save('fanatically:a', ImportRecordRepo::CATEGORY_SLUG, 'slug-anime', '', 5);
        $repo->save('fanatically:b', ImportRecordRepo::CATEGORY_SLUG, 'slug-anime', '', 5);
        $repo->save('fanatically:a', ImportRecordRepo::CATEGORY_SLUG, 'slug-books', '', 6);
        $repo->save('fanatically:a', ImportRecordRepo::JOINED, '1', '', 5);
        return $repo;
    }

    private const CATEGORY_RECORDS = [
        'fanatically:a/category/3/=5', 'fanatically:a/category_slug/slug-anime/=5', 'fanatically:b/category_slug/slug-anime/=5',
        'fanatically:a/category_slug/slug-books/=6', 'fanatically:a/joined/1/=5',
    ];

    public function testDeletingRowsWithTwoKindsOfRecordForgetsBoth(): void
    {
        $pdo  = $this->pdo();
        $repo = $this->categoriesWithRecords($pdo);

        $repo->deleteWithRecords([ImportRecordRepo::CATEGORY, ImportRecordRepo::CATEGORY_SLUG], [5],
            static fn(): bool => $pdo->prepare('DELETE FROM lstr_categories WHERE id = 5')->execute());

        self::assertSame(['fanatically:a/category_slug/slug-books/=6', 'fanatically:a/joined/1/=5'], self::all($pdo));
    }

    /** @dataProvider engineProvider */
    public function testADeleteWithTwoKindsOfRecordThatFailsKeepsBoth(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->categoriesWithRecords($pdo);
        $pdo->noTransactions = $myisam;
        $pdo->failOn         = '/DELETE FROM lstr_categories/';

        try {
            $repo->deleteWithRecords([ImportRecordRepo::CATEGORY, ImportRecordRepo::CATEGORY_SLUG], [5],
                static fn(): bool => $pdo->prepare('DELETE FROM lstr_categories WHERE id = 5')->execute());
            self::fail('The failed delete went unreported');
        } catch (\PDOException $e) {
            self::assertStringContainsString('DELETE FROM lstr_categories', $e->getMessage());
        }

        self::assertCount(2, $pdo->statementsMatching('/^DELETE FROM `lstr_import_records` WHERE entity = \? AND target_id IN/'), 'Both kinds were removed before the delete failed');
        self::assertEqualsCanonicalizing(self::CATEGORY_RECORDS, self::all($pdo), "They're all back");
    }

    /**
     * When one kind of record can't be put back after a failed delete, the next kind
     * is still put back, and the first problem is the one reported.
     */
    public function testEveryKindIsPutBackEvenAfterOneCant(): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->categoriesWithRecords($pdo);
        $pdo->noTransactions = true;
        $pdo->failWhen       = static fn(string $sql): bool => str_starts_with($sql, 'DELETE FROM lstr_categories');
        // The first kind's check of which rows are still there fails; the second's works.
        $pdo->failOn         = '/^SELECT id FROM `lstr_categories` WHERE id IN/';
        $pdo->failTimes      = 1;

        try {
            $repo->deleteWithRecords([ImportRecordRepo::CATEGORY, ImportRecordRepo::CATEGORY_SLUG], [5],
                static fn(): bool => $pdo->prepare('DELETE FROM lstr_categories WHERE id = 5')->execute());
            self::fail('The failed delete went unreported');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("couldn't put back the import records", $e->getMessage());
        }

        $records = self::all($pdo);
        self::assertContains('fanatically:a/category_slug/slug-anime/=5', $records, 'The second kind is back');
        self::assertContains('fanatically:b/category_slug/slug-anime/=5', $records);
        self::assertNotContains('fanatically:a/category/3/=5', $records, "The first kind couldn't be, and that's what was reported");
    }

    /** @dataProvider engineProvider */
    public function testACommitThatFailsLeavesRecordsMatchingTheRows(bool $myisam): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->wishesWithRecords($pdo);
        $pdo->noTransactions = $myisam;
        $pdo->failCommit     = true;

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5],
                static fn(): bool => $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = 5')->execute());
            self::fail('The failed commit went unreported');
        } catch (\PDOException) {
            self::assertTrue(true);
        }

        // Rolled back: both are back. Can't roll back: both are gone.
        self::assertSame($myisam ? [6] : [5, 6], self::wishIds($pdo));
        self::assertSame(
            $myisam ? ['fanatically:a/wishlist/2/=6', 'fanatically:a/joined/1/=5'] : self::ALL_FOUR,
            self::all($pdo)
        );
    }

    public function testRecordsThatCantBePutBackSaySo(): void
    {
        $pdo                 = $this->pdo();
        $repo                = $this->wishesWithRecords($pdo);
        $pdo->noTransactions = true;
        $pdo->failOn         = '/DELETE FROM lstr_wishlist|INSERT INTO `lstr_import_records`/';

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5],
                static fn(): bool => $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = 5')->execute());
            self::fail('The failed delete went unreported');
        } catch (\RuntimeException $e) {
            self::assertSame(
                "Deleting didn't work, and Luster couldn't put back the import records for those rows (2 of them are wrong). "
                    . 'Check them before you import again: an import could add a second copy, or update the wrong row.',
                $e->getMessage()
            );
            self::assertInstanceOf(\PDOException::class, $e->getPrevious(), "The delete's own failure goes with it");
        }
    }

    public function testRecordsThatCantBeForgottenDeleteNothing(): void
    {
        $pdo         = $this->pdo();
        $repo        = $this->wishesWithRecords($pdo);
        $pdo->failOn = '/DELETE FROM `lstr_import_records`/';
        $ran         = false;

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5], static function () use (&$ran): bool {
                $ran = true;
                return true;
            });
            self::fail('The failure went unreported');
        } catch (\PDOException) {
            self::assertFalse($ran, 'The rows were never deleted');
        }
        self::assertSame(self::ALL_FOUR, self::all($pdo));
    }

    /** @return array<string, array{0: bool}> */
    public static function outcomeProvider(): array
    {
        return ['the delete works' => [true], 'the delete throws' => [false]];
    }

    /**
     * A MyISAM wishlist and InnoDB records, inside a caller's transaction that's then
     * rolled back: the rollback would bring the records back while the wish stays
     * deleted. So it refuses to start inside one, with nothing written.
     *
     * @dataProvider outcomeProvider
     */
    public function testItRefusesToRunInsideAnotherTransaction(bool $works): void
    {
        $pdo     = $this->pdo();
        $repo    = $this->wishesWithRecords($pdo);
        $ran     = false;
        $refused = null;
        $pdo->beginTransaction();

        try {
            $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [5], static function () use ($pdo, $works, &$ran): bool {
                $ran = true;
                $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = 5')->execute();
                if (!$works) {
                    throw new \RuntimeException('Lost the connection');
                }
                return true;
            });
        } catch (\Throwable $e) {
            $refused = $e;
        }
        $pdo->rollBack();
        if ($ran) {
            // The wishlist is MyISAM: its delete stays through the rollback.
            $pdo->quiet('DELETE FROM lstr_wishlist WHERE id = 5');
        }

        $recordsFor5 = count(array_filter(self::all($pdo), static fn(string $r): bool => str_starts_with($r, 'fanatically:') && str_ends_with($r, '=5') && str_contains($r, '/wishlist/')));
        self::assertSame(in_array(5, self::wishIds($pdo), true) ? 2 : 0, $recordsFor5, 'Records only while their wish is there');
        self::assertInstanceOf(\LogicException::class, $refused);
        self::assertFalse($ran, 'The delete never ran');
        self::assertSame([], $pdo->statementsMatching('/^DELETE FROM `lstr_import_records`/'), 'Nothing was forgotten');
        self::assertSame([5, 6], self::wishIds($pdo));
        self::assertSame(self::ALL_FOUR, self::all($pdo));
    }

    public function testADropRefusesToRunInsideAnotherTransaction(): void
    {
        $pdo  = $this->pdo();
        $repo = $this->wishesWithRecords($pdo);
        $ran  = false;
        $pdo->beginTransaction();

        try {
            $repo->dropWithRecords(ImportRecordRepo::WISHLIST, static function () use (&$ran): int {
                $ran = true;
                return 0;
            });
            self::fail('It ran inside the caller\'s transaction');
        } catch (\LogicException) {
            $pdo->rollBack();
        }

        self::assertFalse($ran);
        self::assertSame(self::ALL_FOUR, self::all($pdo));
    }

    public function testBeforeMigration115OnlyTheDeleteRuns(): void
    {
        $pdo  = $this->pdo(false);
        $repo = new ImportRecordRepo($pdo);
        $pdo->exec("CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '')");
        $pdo->exec("INSERT INTO lstr_wishlist (subject) VALUES ('Moon')");

        self::assertSame(1, $repo->deleteWithRecords(ImportRecordRepo::WISHLIST, [1], static fn(): int => (int) $pdo->exec('DELETE FROM lstr_wishlist')));
        $repo->dropWithRecords(ImportRecordRepo::WISHLIST, static fn(): int|false => $pdo->exec('DROP TABLE lstr_wishlist'));

        self::assertFalse($repo->isAvailable());
        self::assertFalse($pdo->query("SELECT name FROM sqlite_master WHERE name = 'lstr_wishlist'")->fetchColumn());
    }

    /** @return array<string, array{0: class-string, 1: string, 2: string}> */
    public static function addonProvider(): array
    {
        return [
            'Wishlist' => [WishlistAddon::class, ImportRecordRepo::WISHLIST, 'lstr_wishlist'],
            'Adoption' => [AdoptionAddon::class, ImportRecordRepo::ADOPTION, 'lstr_adoption_applications'],
        ];
    }

    /**
     * @dataProvider addonProvider
     * @param class-string<WishlistAddon|AdoptionAddon> $addonClass
     */
    public function testUninstallingAnAddonForgetsItsRecordsFirst(string $addonClass, string $entity, string $table): void
    {
        $pdo  = $this->pdo();
        $repo = new ImportRecordRepo($pdo);
        $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        $pdo->exec('CREATE TABLE lstr_fanlisting_settings (fanlisting_id INTEGER PRIMARY KEY)');
        $repo->save('fanatically:a', $entity, '1', '', 1);
        $repo->save('fanatically:a', ImportRecordRepo::CATEGORY, '1', '', 1);

        try {
            (new $addonClass())->uninstall($pdo);
        } catch (\PDOException) {
            // Adoption's column check is MySQL-only (SHOW COLUMNS); the table is gone by then.
        }

        self::assertSame(['fanatically:a/category/1/=1'], self::all($pdo));
        self::assertFalse($pdo->query("SELECT name FROM sqlite_master WHERE name = '{$table}'")->fetchColumn());
    }

    /**
     * @dataProvider addonProvider
     * @param class-string<WishlistAddon|AdoptionAddon> $addonClass
     */
    public function testAnUninstallWhoseDropFailsKeepsItsRecords(string $addonClass, string $entity, string $table): void
    {
        $pdo  = $this->pdo();
        $repo = new ImportRecordRepo($pdo);
        $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        $pdo->exec("INSERT INTO {$table} (id) VALUES (1), (2)");
        $repo->save('fanatically:a', $entity, '1', '', 1);
        $repo->save('fanatically:b', $entity, '1', '', 2);
        $repo->save('fanatically:a', ImportRecordRepo::CATEGORY, '1', '', 1);
        $pdo->failOn = '/DROP TABLE/';

        try {
            (new $addonClass())->uninstall($pdo);
            self::fail('The failed drop went unreported');
        } catch (\PDOException $e) {
            self::assertStringContainsString('DROP TABLE', $e->getMessage(), "It's the drop's own failure");
        }

        self::assertCount(1, $pdo->statementsMatching('/^DELETE FROM `lstr_import_records` WHERE entity = :entity/'), 'The records were removed before the drop failed');
        self::assertSame($table, $pdo->query("SELECT name FROM sqlite_master WHERE name = '{$table}'")->fetchColumn());
        self::assertEqualsCanonicalizing(
            ["fanatically:a/{$entity}/1/=1", "fanatically:b/{$entity}/1/=2", 'fanatically:a/category/1/=1'],
            self::all($pdo),
            "They're back"
        );
    }

    public function testUninstallingTheWishlistDropsTheWatcherTablesButNotTheNetworkOnes(): void
    {
        $pdo = $this->pdo();
        foreach (['lstr_wishlist', 'lstr_wishlist_watch_matches', 'lstr_wishlist_watch_names', 'lstr_network_update_posts', 'lstr_network_update_mentions'] as $table) {
            $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        }

        (new WishlistAddon())->uninstall($pdo);

        $left = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'lstr_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotContains('lstr_wishlist', $left);
        self::assertNotContains('lstr_wishlist_watch_matches', $left);
        self::assertNotContains('lstr_wishlist_watch_names', $left);
        self::assertContains('lstr_network_update_posts', $left, "Luster's own, not the add-on's");
        self::assertContains('lstr_network_update_mentions', $left);
    }

    public function testTheWatcherTablesStayWhenTheWishlistsRecordsCantBeForgotten(): void
    {
        $pdo = $this->pdo();
        foreach (['lstr_wishlist', 'lstr_wishlist_watch_matches', 'lstr_wishlist_watch_names'] as $table) {
            $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        }
        $pdo->failOn = '/DELETE FROM `lstr_import_records`/';

        try {
            (new WishlistAddon())->uninstall($pdo);
            self::fail('The uninstall went ahead');
        } catch (\PDOException) {
            $left = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'lstr_wishlist%'")->fetchAll(\PDO::FETCH_COLUMN);
            self::assertCount(3, $left, 'nothing is dropped before the records are gone');
        }
    }

    /**
     * @dataProvider addonProvider
     * @param class-string<WishlistAddon|AdoptionAddon> $addonClass
     */
    public function testAnUninstallWhoseRecordsCantBeForgottenDropsNothing(string $addonClass, string $entity, string $table): void
    {
        $pdo = $this->pdo();
        $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        $pdo->failOn = '/DELETE FROM `lstr_import_records`/';

        try {
            (new $addonClass())->uninstall($pdo);
            self::fail('The uninstall went ahead');
        } catch (\PDOException) {
            self::assertSame($table, $pdo->query("SELECT name FROM sqlite_master WHERE name = '{$table}'")->fetchColumn());
        }
    }
}
