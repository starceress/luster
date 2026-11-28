<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyImportSource;
use Luster\Import\ImportPreview;
use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit 7-4a of the Fanatically Phase 7 plan (design C): the Preview walks the import
 * in Run's own order, writing nothing, so its numbers are the ones Run gives. On the
 * same data, the Owned Listings and Members rows' four numbers (new, updated,
 * unchanged, not imported), and the reason for each one not imported, are Run's.
 * The walk's later rows (queued updates, affiliates, joined, wishlist, KIM, adoption)
 * come in 7-4b and 7-4c.
 *
 * SQLite compares addresses byte for byte, which is what Run's own query does on it.
 * The real-database check proves the same on MySQL and MariaDB, where the column's
 * collation decides (ImportCheck::previewMatchesRun()).
 */
final class FanaticallyPreviewMatchesRunTest extends TestCase
{
    use FanaticallyImportFixture;

    private const MOON = 'https://fans.test/moon';
    private const SUN  = 'https://fans.test/sun';
    private const STAR = 'https://fans.test/star';

    /** The rows the walk works out so far. */
    private const WALKED = ['Owned Listings', 'Members'];

    /** @var list<string> SQLite files to remove after the test */
    private array $files = [];

    protected function tearDown(): void
    {
        gc_collect_cycles(); // closes the connections, so Windows lets the files go
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** @return array<string, array{0: string}> */
    public static function strategyProvider(): array
    {
        return ['Skip' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * The Preview, then Run, on the same data with the same choices.
     *
     * @param array<string,string> $choices
     * @return array{0: ImportPreview, 1: ImportResult}
     */
    private function previewThenRun(PDO $src, PDO $tgt, array $choices): array
    {
        $options = $this->options($choices);
        $preview = $this->previewAdapter($tgt)->preview($src, $tgt, $options);
        return [$preview, $this->runImport($src, $tgt, $options)];
    }

    /**
     * Runs $do with PHP's error log going to a file of its own, so a described error's
     * full text lands there instead of in the test output.
     *
     * @return array{0: mixed, 1: string} what $do returned, and what was logged
     */
    private function logged(\Closure $do): array
    {
        $log           = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_walk_log_' . bin2hex(random_bytes(6)) . '.txt';
        $this->files[] = $log;
        $before        = ini_set('error_log', $log);
        try {
            $value = $do();
        } finally {
            ini_set('error_log', (string) $before);
        }
        return [$value, is_file($log) ? (string) file_get_contents($log) : ''];
    }

    /** @return array<string,mixed> */
    private static function previewRowOf(ImportPreview $preview, string $type): array
    {
        foreach ($preview->rows as $row) {
            if ($row['type'] === $type) {
                return $row;
            }
        }
        self::fail("No '{$type}' row in the preview. Rows: " . implode(', ', array_column($preview->rows, 'type')));
    }

    /** @return array{created: mixed, updated: mixed, unchanged: mixed, not_imported: mixed} */
    private static function fourOf(array $row): array
    {
        return [
            'created'      => $row['created'] ?? null,
            'updated'      => $row['updated'] ?? null,
            'unchanged'    => $row['unchanged'] ?? null,
            'not_imported' => $row['not_imported'] ?? null,
        ];
    }

    /**
     * Each walked row's four numbers, its totals and its list of what isn't imported
     * (label and reason) are Run's.
     *
     * @param list<string> $types
     */
    private function assertPreviewIsRun(ImportPreview $preview, ImportResult $result, array $types = self::WALKED): void
    {
        foreach ($types as $type) {
            $p = self::previewRowOf($preview, $type);
            $r = $this->resultRow($result, $type);
            self::assertArrayNotHasKey('unread', $p, "{$type}: the Preview worked it out. Notes:\n" . implode("\n", $p['warnings']));
            self::assertSame(self::fourOf($r), self::fourOf($p), "{$type}: the Preview's new, updated, unchanged and not imported are Run's");
            self::assertSame($p['found'], array_sum(self::fourOf($p)), "{$type}: everything found is one of the four");
            self::assertSame([$r['imported'], $r['skipped']], [$p['import'], $p['skip']], "{$type}: Would Import and Would Skip are Run's Imported and Skipped");
            self::assertSame($r['skipped_items'], $p['skipped_items'], "{$type}: each one not imported is listed with Run's reason");
        }
    }

    /**
     * Moon and Sun, with members that cover every way Run decides one: two of Moon's
     * share an address once it's lowercased, one has none, one belongs to a listing
     * Fanatically doesn't have, and Sun has an address Moon has too (another table).
     */
    private function site(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $this->addSourceMember($src, 1, 'a@fans.test');
        $this->addSourceMember($src, 1, 'A@Fans.Test ');
        $src->exec("INSERT INTO members (listing_id, name, email) VALUES (1, 'Nobody', '')");
        $this->addSourceMember($src, 1, 'b@fans.test', false);
        $this->addSourceMember($src, 2, 'a@fans.test');
        $this->addSourceMember($src, 2, 'c@fans.test');
        $this->addSourceMember($src, 99, 'z@fans.test');
        return $src;
    }

    /** A listing Luster already has, with $dbtable as its member table name. */
    private static function lusterListing(PDO $tgt, string $title, string $url, string $dbtable): int
    {
        $tgt->prepare('INSERT INTO owned (dbtable, title, subject, url) VALUES (:d, :t, :t, :u)')
            ->execute(['d' => $dbtable, 't' => $title, 'u' => $url]);
        return (int) $tgt->lastInsertId();
    }

    /** A member table shaped like the ones Luster makes, with these members in it. */
    private static function memberTable(PDO $tgt, string $table, array $emails, array $fields = []): void
    {
        $extra = implode('', array_map(static fn(string $f): string => ", `{$f}` TEXT NULL", $fields));
        $tgt->exec("CREATE TABLE `{$table}` (email TEXT NOT NULL PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', pending INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL DEFAULT '',
            showemail INTEGER NOT NULL DEFAULT 1, showurl INTEGER NOT NULL DEFAULT 1, added TEXT NULL{$extra})");
        foreach ($emails as $email) {
            $tgt->prepare("INSERT INTO `{$table}` (email) VALUES (:e)")->execute(['e' => $email]);
        }
    }

    /** Luster's categories table, shaped like the installer's, with one of its own ("Mine", 10). */
    private static function withCategories(PDO $src, PDO $tgt): void
    {
        $src->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $src->exec('CREATE TABLE listing_categories (listing_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $src->exec("INSERT INTO categories (id, name) VALUES (1, 'Music'), (2, 'Anime'), (3, '')");
        $tgt->exec("CREATE TABLE lstr_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE, slug TEXT NOT NULL DEFAULT '',
            parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name), UNIQUE (source, slug))");
        $tgt->exec("INSERT INTO lstr_categories (id, name, slug) VALUES (10, 'Mine', 'mine')");
    }

    /** @return array<string,string> */
    private static function choices(string $strategy, array $more = []): array
    {
        return $more + ['import_listings' => '1', 'import_members' => '1', 'conflict_strategy' => $strategy];
    }

    // -----------------------------------------------------------------------
    // The Preview's numbers are Run's
    // -----------------------------------------------------------------------

    #[DataProvider('strategyProvider')]
    public function testAFirstImport(string $strategy): void
    {
        [$preview, $result] = $this->previewThenRun($this->site(), $this->makeOwnedTarget(), self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
        $members = self::previewRowOf($preview, 'Members');
        self::assertSame(
            ['created' => 4, 'updated' => $strategy === 'skip' ? 0 : 1, 'unchanged' => $strategy === 'skip' ? 1 : 0, 'not_imported' => 2],
            self::fourOf($members),
            "a@ twice on Moon: the first is new, the second is found where the first went; a@ on Sun is another table's",
        );
        self::assertSame(
            [['label' => "Member #3 on 'Moon'", 'reason' => 'No email address'], ['label' => 'z@fans.test', 'reason' => 'Listing not imported']],
            $members['skipped_items'],
        );
        self::assertSame(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'not_imported' => 0], self::fourOf(self::previewRowOf($preview, 'Owned Listings')));
    }

    #[DataProvider('strategyProvider')]
    public function testARepeatImport(string $strategy): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::choices('skip')));
        $this->addSourceMember($src, 1, 'new@fans.test');

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
        self::assertSame(
            $strategy === 'skip'
                ? ['created' => 0, 'updated' => 0, 'unchanged' => 2, 'not_imported' => 0]
                : ['created' => 0, 'updated' => 2, 'unchanged' => 0, 'not_imported' => 0],
            self::fourOf(self::previewRowOf($preview, 'Owned Listings')),
            'Never "would import 2" for listings Luster already has',
        );
        $members = self::fourOf(self::previewRowOf($preview, 'Members'));
        self::assertSame(1, $members['created'], 'Only the member added since is new');
        self::assertSame(5, $strategy === 'skip' ? $members['unchanged'] : $members['updated']);
    }

    #[DataProvider('strategyProvider')]
    public function testAListingLusterCantPlaceAndItsMembers(string $strategy): void
    {
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon one', self::MOON, 'moon_one');
        self::lusterListing($tgt, 'Moon two', self::MOON, 'moon_two');

        [$preview, $result] = $this->previewThenRun($this->site(), $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
        self::assertSame(1, self::previewRowOf($preview, 'Owned Listings')['not_imported'], 'Two Luster listings at its address: refused');
        self::assertContains(['label' => 'a@fans.test', 'reason' => 'Listing not imported'], self::previewRowOf($preview, 'Members')['skipped_items']);
    }

    #[DataProvider('strategyProvider')]
    public function testTwoFanaticallyListingsGoingIntoOneLusterListing(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 3, 'Moon again', self::MOON);
        $this->addSourceMember($src, 3, 'a@fans.test');
        $this->addSourceMember($src, 3, 'd@fans.test');
        $tgt = $this->makeOwnedTarget();

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));
        $this->assertPreviewIsRun($preview, $result);
        self::assertSame(['created' => 2, 'updated' => 0, 'unchanged' => 1, 'not_imported' => 0], self::fourOf(self::previewRowOf($preview, 'Owned Listings')),
            'The second one going into the new listing takes nothing of its own (C9)');

        // Again, now that the listing is there: the lowest one's fields win under Overwrite.
        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));
        $this->assertPreviewIsRun($preview, $result);
    }

    public function testSkipFillingInABlankCountsAsUpdated(): void
    {
        $src = $this->site();
        $src->exec("UPDATE listings SET opened_date = '2020-02-02', description = 'From Fanatically'");
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl'); // blank opened date, no settings
        $sun = self::lusterListing($tgt, 'Sun', self::SUN, 'sun_fl');
        $tgt->exec("UPDATE owned SET opened = '2019-01-01' WHERE listingid = {$sun}");
        $tgt->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, description) VALUES ({$sun}, 'Luster''s own')");

        [$preview, $result] = $this->previewThenRun($src, $tgt, ['import_listings' => '1', 'conflict_strategy' => 'skip']);

        $this->assertPreviewIsRun($preview, $result, ['Owned Listings']);
        self::assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'not_imported' => 0], self::fourOf(self::previewRowOf($preview, 'Owned Listings')));
    }

    public function testWhatsBlankIsTheDatabasesToSay(): void
    {
        // SQLite compares byte for byte, so a description of spaces isn't blank there,
        // and Run doesn't fill it; under MySQL's PAD SPACE it is (the real-database check).
        $src = $this->site();
        $src->exec("UPDATE listings SET description = 'From Fanatically'");
        $tgt = $this->makeOwnedTarget();
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        $sun  = self::lusterListing($tgt, 'Sun', self::SUN, 'sun_fl');
        $tgt->exec("UPDATE owned SET opened = '2019-01-01'");
        $tgt->exec("INSERT INTO lstr_fanlisting_settings (fanlisting_id, description) VALUES ({$moon}, '   '), ({$sun}, '')");

        [$preview, $result] = $this->previewThenRun($src, $tgt, ['import_listings' => '1', 'conflict_strategy' => 'skip']);

        $this->assertPreviewIsRun($preview, $result, ['Owned Listings']);
        self::assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'not_imported' => 0], self::fourOf(self::previewRowOf($preview, 'Owned Listings')),
            "Sun's empty description is filled; Moon's spaces aren't blank to SQLite");
    }

    #[DataProvider('strategyProvider')]
    public function testTwoSpellingsOfOneMemberTableAreOneTable(string $strategy): void
    {
        // Two listings Luster has name one table two ways (SQLite ignores capitals in
        // table names, like MySQL with lower_case_table_names 1): a member Moon brings
        // is already there when Sun brings the same address.
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon', self::MOON, 'AliasFans');
        self::lusterListing($tgt, 'Sun', self::SUN, 'aliasfans');
        self::memberTable($tgt, 'AliasFans', []);
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceListing($src, 2, 'Sun', self::SUN);
        $this->addSourceMember($src, 1, 'same@fans.test');
        $this->addSourceMember($src, 2, 'same@fans.test');

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
        self::assertSame(
            ['created' => 1, 'updated' => $strategy === 'skip' ? 0 : 1, 'unchanged' => $strategy === 'skip' ? 1 : 0, 'not_imported' => 0],
            self::fourOf(self::previewRowOf($preview, 'Members')),
        );
    }

    public function testSkipGivingCategoriesToAListingWithNoneCountsAsUpdated(): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();
        self::withCategories($src, $tgt);
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl'); // no categories in Luster
        $sun = self::lusterListing($tgt, 'Sun', self::SUN, 'sun_fl');
        $tgt->exec("UPDATE owned SET catid = '|10|', category_id = 10 WHERE listingid = {$sun}");
        $tgt->exec("INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES ({$sun}, 10)");
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1), (1, 2), (2, 1)');
        $choices = ['import_listings' => '1', 'import_categories' => '1', 'conflict_strategy' => 'skip'];

        [$preview, $result] = $this->previewThenRun($src, $tgt, $choices);

        $this->assertPreviewIsRun($preview, $result, ['Owned Listings']);
        self::assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'not_imported' => 0], self::fourOf(self::previewRowOf($preview, 'Owned Listings')),
            'Moon gets Music and Anime (one of them new to Luster); Sun keeps Mine');
    }

    public function testACategoryRunLeavesOutKeepsTheListingsCategoriesAsTheyAre(): void
    {
        // Fanatically category 3 has no name, so the Categories step reads it and
        // doesn't bring it over, and Run leaves Moon's categories alone.
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();
        self::withCategories($src, $tgt);
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        $src->exec('INSERT INTO listing_categories (listing_id, category_id) VALUES (1, 1), (1, 3), (1, 77)');

        [$preview, $result] = $this->previewThenRun($src, $tgt, ['import_listings' => '1', 'import_categories' => '1', 'conflict_strategy' => 'skip']);

        $this->assertPreviewIsRun($preview, $result, ['Owned Listings']);
        self::assertSame(1, self::previewRowOf($preview, 'Owned Listings')['unchanged']);
    }

    #[DataProvider('strategyProvider')]
    public function testListingsWhoseMembersHaveNowhereToGo(string $strategy): void
    {
        $src = $this->site();
        $this->addSourceListing($src, 4, 'Star', self::STAR);
        $this->addSourceMember($src, 4, 'e@fans.test');
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon', self::MOON, 'lstr_codes');     // one of Luster's own tables
        self::lusterListing($tgt, 'Sun', self::SUN, 'odd_table');        // not shaped like a member table
        $tgt->exec('CREATE TABLE odd_table (x TEXT)');
        self::lusterListing($tgt, 'Star', self::STAR, 'star_fl');        // no table yet: Skip leaves it, Overwrite makes it

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
        $members = self::previewRowOf($preview, 'Members');
        self::assertSame($strategy === 'skip' ? 0 : 1, $members['created'], 'Only Star can take members, and only once Overwrite makes its table');
    }

    public function testANewListingsTableIsNamedAroundEveryTableLusterHas(): void
    {
        // Luster has a table called moon that isn't a listing's: Run names Moon's new
        // table moon_2, so its members can come in (never "moon already exists").
        $tgt = $this->makeOwnedTarget();
        $tgt->exec('CREATE TABLE moon (x TEXT)');

        [$preview, $result] = $this->previewThenRun($this->site(), $tgt, self::choices('skip'));

        $this->assertPreviewIsRun($preview, $result);
        self::assertSame(4, self::previewRowOf($preview, 'Members')['created']);
        self::assertSame(1, (int) $tgt->query("SELECT COUNT(*) FROM owned WHERE dbtable = 'moon_2'")->fetchColumn());
    }

    #[DataProvider('strategyProvider')]
    public function testAddressesLusterAlreadyHas(string $strategy): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        // SQLite's own rule, which is Run's there: capitals in a stored address make it
        // another one (MySQL's collation would call it the same: the real-database check).
        self::memberTable($tgt, 'moon_fl', ['a@fans.test', 'B@fans.test', 'old@fans.test']);

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result);
    }

    public function testFieldValuesWithNowhereToGoAreCountedAsRunCountsThem(): void
    {
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON, [['name' => 'era', 'type' => 'text']]);
        $this->addSourceMember($src, 1, 'a@fans.test', true, ['era' => 'Silver']);
        $this->addSourceMember($src, 1, 'b@fans.test', true, ['era' => 'Gold']);
        $this->addSourceMember($src, 1, 'kept@fans.test', true, ['era' => 'Bronze']);
        $tgt = $this->makeOwnedTarget();
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        self::memberTable($tgt, 'moon_fl', ['kept@fans.test']); // no era column, and Skip doesn't add one

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices('skip'));

        $this->assertPreviewIsRun($preview, $result);
        self::assertSomeWarningContains(self::previewRowOf($preview, 'Members')['warnings'], "2 custom field value(s) won't be imported");
        self::assertSomeWarningContains($this->resultRow($result, 'Members')['warnings'], "2 custom field value(s) weren't imported",
            'A kept member (unchanged) drops nothing, in both');
    }

    public function testWithoutListingsNoMemberIsImported(): void
    {
        $tgt     = $this->makeOwnedTarget();
        $preview = $this->previewAdapter($tgt)->preview($this->site(), $tgt, $this->options(['import_members' => '1']));

        $row = self::previewRowOf($preview, 'Members');
        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'not_imported' => 7], self::fourOf($row), "Run doesn't read them at all");
        self::assertSame([7, 0, 7], [$row['found'], $row['import'], $row['skip']]);
        self::assertSomeWarningContains($row['warnings'], 'no listing they belong to is imported');
    }

    // -----------------------------------------------------------------------
    // Queued updates (unit 7-4b)
    // -----------------------------------------------------------------------

    /**
     * Moon's members with queued requests of every kind Run tells apart, a member of a
     * listing Fanatically doesn't have who asks too, and one with no address.
     */
    private function askingSite(): PDO
    {
        $src = $this->site();
        $ask = $src->prepare('UPDATE members SET pending_update = :pu WHERE id = :id');
        foreach ([
            1 => '{"name":"New Name"}',                                // a@: queued
            2 => '{}',                                                // A@ (a@ again): nothing to keep
            3 => '{"name":"Nobody"}',                                 // no address
            4 => '{"name":"B","password_hash":"$2y$10$secret"}', // b@: queued, its new password left out
            5 => '{not json',                                         // Sun's a@: can't be read
            6 => '{"password_hash":"$2y$10$onlythis"}',              // c@: only a password
            7 => '{"name":"Far"}',                                    // z@: listing not imported
        ] as $id => $json) {
            $ask->execute(['pu' => $json, 'id' => $id]);
        }
        return $src;
    }

    /** The numbers in a row's notes, by what they count, so the Preview's ("won't") and Run's ("weren't") can be compared. */
    private static function countedNotes(array $row): array
    {
        $counts = [];
        foreach ($row['warnings'] as $note) {
            if (preg_match('/^(\d+) request\(s\) (?:were|also|only|couldn|can|had|have)/', $note, $m) === 1) {
                $kind          = match (true) {
                    str_contains($note, 'approved or rejected') => 'handled',
                    str_contains($note, 'also ask')            => 'without_password',
                    str_contains($note, 'only change')         => 'password',
                    str_contains($note, 'read')                => 'unreadable',
                    default                                    => 'empty',
                };
                $counts[$kind] = (int) $m[1];
            }
        }
        ksort($counts);
        return $counts;
    }

    #[DataProvider('strategyProvider')]
    public function testQueuedUpdatesOnAFirstImport(string $strategy): void
    {
        [$preview, $result] = $this->previewThenRun($this->askingSite(), $this->makeOwnedTarget(), self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Owned Listings', 'Members', 'Pending Member Updates']);
        $p = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(['empty' => 1, 'password' => 1, 'unreadable' => 1, 'without_password' => 1], self::countedNotes($p));
        self::assertSame(self::countedNotes($this->resultRow($result, 'Pending Member Updates')), self::countedNotes($p), 'Counted as Run counts them');
        self::assertSame(2, $p['created'], "a@'s and b@'s");
    }

    #[DataProvider('strategyProvider')]
    public function testARequestLusterAlreadyHandledIsntQueuedAgain(string $strategy): void
    {
        $src = $this->askingSite();
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::choices('skip')));
        $tgt->exec('DELETE FROM lstr_pending_updates'); // approved or rejected in Luster

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        $p = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(2, self::countedNotes($p)['handled'] ?? 0, "a@'s and b@'s");
        self::assertSame(0, $p['created']);
    }

    #[DataProvider('strategyProvider')]
    public function testARequestStillWaitingAndOneChangedSince(string $strategy): void
    {
        $src = $this->askingSite();
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::choices('skip')));

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));
        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        self::assertSame(2, self::previewRowOf($preview, 'Pending Member Updates')['unchanged'], 'The same requests (a@ and b@), still waiting');

        $src->exec("UPDATE members SET pending_update = '{\"name\":\"Newer Name\"}' WHERE id = 1");
        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));
        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        self::assertSame($strategy === 'skip' ? 0 : 1, self::previewRowOf($preview, 'Pending Member Updates')['updated'], 'Overwrite updates it; Skip leaves it');
    }

    #[DataProvider('strategyProvider')]
    public function testARequestHeldInLusterOrAFansOwnRequestIsLeftAlone(string $strategy): void
    {
        $src = $this->askingSite();
        $tgt = $this->makeOwnedTarget();
        $this->runImport($src, $tgt, $this->options(self::choices('skip')));
        $tgt->exec("UPDATE lstr_pending_updates SET review_state = '" . \Luster\Repositories\PendingUpdateRepo::ADDRESS_MOVED . "'");
        $src->exec("UPDATE members SET pending_update = '{\"name\":\"Newer Name\"}' WHERE id = 1");
        // Sun's c@ asked in Luster themselves, and now asks in Fanatically too.
        $sun = (int) $tgt->query("SELECT listingid FROM owned WHERE title = 'Sun'")->fetchColumn();
        $tgt->exec("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES ({$sun}, 'c@fans.test', '{\"name\":\"Mine\"}')");
        $src->exec("UPDATE members SET pending_update = '{\"name\":\"Theirs\"}' WHERE id = 6");

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        $reasons = array_column(self::previewRowOf($preview, 'Pending Member Updates')['skipped_items'], 'reason');
        self::assertContains('The request this import queued before is held for you to look at in Luster, so it was left alone.', $reasons);
        self::assertContains("Another request for this member is already waiting in Luster, so this one wasn't queued. Approve or reject that one, then import again.", $reasons);
    }

    #[DataProvider('strategyProvider')]
    public function testTwoFanaticallyListingsAskingForOneLusterMember(string $strategy): void
    {
        // Moon and Moon again go into one Luster listing, and both have a@ asking for a
        // change: the first is queued, and the second finds it waiting.
        $src = $this->askingSite();
        $this->addSourceListing($src, 3, 'Moon again', self::MOON);
        $this->addSourceMember($src, 3, 'a@fans.test', true, null, '{"name":"From the other one"}');

        [$preview, $result] = $this->previewThenRun($src, $this->makeOwnedTarget(), self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        $pending = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(2, $pending['created'], "a@'s first request and b@'s");
        self::assertContains(
            ['label' => 'a@fans.test', 'reason' => "Another request for this member is already waiting in Luster, so this one wasn't queued. Approve or reject that one, then import again."],
            $pending['skipped_items'],
        );
    }

    /**
     * Moon in Luster with an empty member table, and a@ coming over from Fanatically
     * with a request (a new password too). Adding a@ clears what was left at that
     * address first (PendingUpdateRepo::deleteStale()), before the requests are read.
     */
    private function clearingCase(PDO $tgt): PDO
    {
        $moon = self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        self::memberTable($tgt, 'moon_fl', []);
        $src = $this->makeSource();
        $this->addSourceListing($src, 1, 'Moon', self::MOON);
        $this->addSourceMember($src, 1, 'a@fans.test', true, null, '{"name":"New Name","password_hash":"$2y$10$secret"}');
        self::assertSame(1, $moon);
        return $src;
    }

    #[DataProvider('strategyProvider')]
    public function testARequestLeftAtAnAddressIsClearedBeforeTheNewMembersOwnIsQueued(string $strategy): void
    {
        $tgt = $this->makeOwnedTarget();
        $src = $this->clearingCase($tgt);
        $tgt->exec("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (1, 'a@fans.test', '{\"name\":\"Someone before\"}')");

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        $p = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'not_imported' => 0], self::fourOf($p));
        self::assertSame(['without_password' => 1], self::countedNotes($p));
        self::assertSame(self::countedNotes($this->resultRow($result, 'Pending Member Updates')), self::countedNotes($p));
    }

    #[DataProvider('strategyProvider')]
    public function testThisSitesOwnRequestGoesWithTheAddressToo(string $strategy): void
    {
        // Imported once, then a@ was removed from Moon in Luster, leaving their request.
        // Coming back clears it, and its history says it was handled.
        $tgt = $this->makeOwnedTarget();
        $src = $this->clearingCase($tgt);
        $this->runImport($src, $tgt, $this->options(self::choices('skip')));
        $tgt->exec("DELETE FROM moon_fl WHERE email = 'a@fans.test'");
        self::assertSame(1, (int) $tgt->query('SELECT COUNT(*) FROM lstr_pending_updates WHERE import_ref IS NOT NULL')->fetchColumn());

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        $p = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(1, $p['unchanged']);
        self::assertSame(1, self::countedNotes($p)['handled'] ?? 0);
    }

    #[DataProvider('strategyProvider')]
    public function testAHeldRequestStaysThroughTheClear(string $strategy): void
    {
        $tgt = $this->makeOwnedTarget();
        $src = $this->clearingCase($tgt);
        $tgt->prepare("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state) VALUES (1, 'a@fans.test', '{\"name\":\"Held\"}', ?)")
            ->execute([\Luster\Repositories\PendingUpdateRepo::MAY_BE_OTHER_MEMBER]);

        [$preview, $result] = $this->previewThenRun($src, $tgt, self::choices($strategy));

        $this->assertPreviewIsRun($preview, $result, ['Members', 'Pending Member Updates']);
        self::assertSame(1, self::previewRowOf($preview, 'Pending Member Updates')['not_imported'], 'It still waits, so the new one is left alone');
    }

    public function testWithoutMigration115NoRequestIsImported(): void
    {
        $tgt = $this->makeOwnedTarget();
        $tgt->exec('DROP TABLE lstr_pending_updates');
        $tgt->exec('CREATE TABLE lstr_pending_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NOT NULL,
            member_email TEXT NOT NULL COLLATE NOCASE, changes TEXT NOT NULL, submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, review_state TEXT NULL)');

        [$preview, $result] = $this->previewThenRun($this->askingSite(), $tgt, self::choices('skip'));

        $this->assertPreviewIsRun($preview, $result, ['Pending Member Updates']);
        $p = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertSame(7, $p['not_imported']);
        self::assertSomeWarningContains($p['warnings'], 'Luster needs Migration 115');
    }

    public function testQueuedUpdatesWaitForTheMembersRow(): void
    {
        // Without a connection of its own, Members can't be worked out, and neither can
        // the requests, which need to know who's in each table by then.
        $tgt     = $this->makeOwnedTarget();
        $preview = (new FanaticallyImportSource())->preview($this->askingSite(), $tgt, $this->options(self::choices('skip')));

        $pending = self::previewRowOf($preview, 'Pending Member Updates');
        self::assertTrue($pending['unread'] ?? false);
        self::assertSomeWarningContains($pending['warnings'], "Couldn't check — Luster couldn't work out the Members row, which this one depends on");
    }

    // -----------------------------------------------------------------------
    // Never a guess
    // -----------------------------------------------------------------------

    public function testWithoutAConnectionOfItsOwnTheMembersRowHasNoNumbers(): void
    {
        $tgt     = $this->makeOwnedTarget();
        $preview = (new FanaticallyImportSource())->preview($this->site(), $tgt, $this->options(self::choices('skip')));

        $members = self::previewRowOf($preview, 'Members');
        self::assertTrue($members['unread'] ?? false);
        self::assertSame([0, 0, 0], [$members['found'], $members['import'], $members['skip']]);
        self::assertSomeWarningContains($members['warnings'], "Couldn't check — Luster couldn't open a second connection to its own database");
        self::assertArrayNotHasKey('unread', self::previewRowOf($preview, 'Owned Listings'), "Listings don't need it");
    }

    public function testAConnectionThatWontOpenSaysSoWithoutTheServersWords(): void
    {
        $tgt     = $this->makeOwnedTarget();
        $adapter = new FanaticallyImportSource();
        $adapter->useOwnConnection(static function (): PDO {
            throw new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'secretuser'@'db.example.net'");
        });

        // The server's words go to PHP's error log, under the reference the note gives.
        [$preview, $log] = $this->logged(fn(): ImportPreview => $adapter->preview($this->site(), $tgt, $this->options(self::choices('skip'))));
        $members         = self::previewRowOf($preview, 'Members');

        self::assertStringContainsString('secretuser', $log);
        self::assertTrue($members['unread'] ?? false);
        $note = implode("\n", $members['warnings']);
        self::assertStringContainsString("open a second connection to its own database", $note);
        self::assertStringNotContainsString('secretuser', $note);
        self::assertStringNotContainsString('db.example.net', $note);
    }

    public function testAnAddressCheckThatFailsLeavesTheRowWithoutNumbers(): void
    {
        $tgt = $this->makeOwnedTarget();
        $own = TracingPdo::memory();
        $own->failOn = '/^CREATE TEMP TABLE/';
        $adapter = new FanaticallyImportSource();
        $adapter->useOwnConnection(static fn(): PDO => $own);

        [$preview] = $this->logged(fn(): ImportPreview => $adapter->preview($this->site(), $tgt, $this->options(self::choices('skip'))));
        $members   = self::previewRowOf($preview, 'Members');

        self::assertTrue($members['unread'] ?? false);
        self::assertSomeWarningContains($members['warnings'], "Couldn't check — Luster couldn't compare your members' addresses with the ones in moon");
    }

    public function testCategoriesLusterCantReadLeaveTheListingsRowWithoutNumbers(): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        self::withCategories($src, $tgt);
        $tgt->failOn = '/^SELECT id, name, slug, source, parent_id FROM lstr_categories$/';

        $preview = $this->previewAdapter($tgt)->preview($src, $tgt, $this->options(self::choices('skip', ['import_categories' => '1'])));

        $listings = self::previewRowOf($preview, 'Owned Listings');
        self::assertTrue($listings['unread'] ?? false, 'Which listings get categories is unknown, so the numbers are');
        self::assertSomeWarningContains($listings['warnings'], "Couldn't check — Luster couldn't read its own categories");
        self::assertArrayNotHasKey('unread', self::previewRowOf($preview, 'Members'), 'Members never depend on categories');
    }

    public function testABlankCheckThatFailsLeavesListingsAndMembersWithoutNumbers(): void
    {
        $src = $this->site();
        $src->exec("UPDATE listings SET opened_date = '2020-02-02'");
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        $tgt->failOn = '/^SELECT opened FROM `owned`/';

        $preview = $this->previewAdapter($tgt)->preview($src, $tgt, $this->options(self::choices('skip')));

        foreach (self::WALKED as $type) {
            $row = self::previewRowOf($preview, $type);
            self::assertTrue($row['unread'] ?? false, "{$type}: where every listing goes is unknown past that point");
            self::assertSomeWarningContains($row['warnings'], "Couldn't check — Luster couldn't read which of your listings' opened dates and descriptions are blank");
        }
    }

    // -----------------------------------------------------------------------
    // Writing nothing
    // -----------------------------------------------------------------------

    public function testThePreviewChangesNothingAndKeepsItsAddressesOffTheImportsConnection(): void
    {
        $file          = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_walk_' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->files[] = $file;
        $tgt           = new TracingPdo('sqlite:' . $file);
        $tgt->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tgt->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->makeOwnedTarget($tgt);
        self::lusterListing($tgt, 'Moon', self::MOON, 'moon_fl');
        self::memberTable($tgt, 'moon_fl', ['a@fans.test']);
        $own = new TracingPdo('sqlite:' . $file);
        $own->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $before = self::everything($tgt);
        $tgt->statements = [];
        $adapter = new FanaticallyImportSource();
        $adapter->useOwnConnection(static fn(): PDO => $own);
        $preview = $adapter->preview($this->site(), $tgt, $this->options(self::choices('overwrite')));

        self::assertArrayNotHasKey('unread', self::previewRowOf($preview, 'Members'));
        self::assertSame(2, self::previewRowOf($preview, 'Members')['updated'], "Moon's a@ (twice) is found in its table, through the other connection");
        self::assertSame($before, self::everything($tgt), 'Nothing in Luster changed');
        self::assertSame([], preg_grep('/\b(TEMP|INSERT|UPDATE|DELETE|CREATE|ALTER|DROP|REPLACE)\b/i', $tgt->statements), "The import's connection only read");
        self::assertNotSame([], preg_grep('/^CREATE TEMP TABLE/', $own->statements), 'The addresses went to the other one');
        self::assertSame(0, (int) $own->query('SELECT COUNT(*) FROM sqlite_temp_master')->fetchColumn(), 'and were dropped there afterwards');
    }

    /** Every table in Luster's database and every row in it. @return array<string, list<array<string,mixed>>> */
    private static function everything(PDO $pdo): array
    {
        $all = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $all[(string) $table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $all;
    }
}
