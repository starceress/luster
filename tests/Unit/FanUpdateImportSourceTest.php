<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImportOptions;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FanUpdateImportSource::preview() — specifically the
 * "Newsfeed add-on installed?" gate, which is checked against $target
 * (Luster's own database), and the source `{prefix}` blog table checks.
 *
 * Uses two in-memory SQLite PDO connections (source and target).
 * schemaVariant is pre-set in options so detectSchema() — which uses
 * MySQL-only SHOW TABLES syntax against $source — is never called.
 */
final class FanUpdateImportSourceTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function makePdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE,            PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    }

    /** @param array<string,mixed> $overrides */
    private function makeOptions(array $overrides = []): ImportOptions
    {
        return ImportOptions::fromPost(array_merge([
            'source'              => 'fanupdate',
            'conflict_strategy'   => 'skip',
            'import_updates'      => '1',
            '_dump_schema_variant' => 'fanupdate_blog',
        ], $overrides));
    }

    private function adapter(): FanUpdateImportSource
    {
        return new FanUpdateImportSource();
    }

    /** Creates the `lstr_newsfeed` table in $pdo, marking the Newsfeed add-on as installed. */
    private function installNewsfeedAddon(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE lstr_newsfeed (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                fanlisting_id INTEGER,
                title         TEXT    NOT NULL,
                body          TEXT    NOT NULL,
                category      TEXT    NOT NULL DEFAULT \'\',
                author        TEXT    NOT NULL DEFAULT \'\',
                posted_at     TEXT    NOT NULL,
                created_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
    }

    /**
     * Creates a `blog` table with $total entries, $public of which are
     * is_public = 1.
     */
    private function seedBlog(PDO $pdo, int $total, int $public): void
    {
        $pdo->exec(
            'CREATE TABLE blog (
                entry_id  INTEGER PRIMARY KEY,
                added     TEXT NOT NULL,
                title     TEXT NOT NULL,
                body      TEXT NOT NULL,
                is_public INTEGER NOT NULL
            )'
        );

        $stmt = $pdo->prepare(
            'INSERT INTO blog (added, title, body, is_public) VALUES (:added, :title, :body, :is_public)'
        );

        for ($i = 1; $i <= $total; $i++) {
            $stmt->execute([
                'added'     => '2026-01-0' . $i . ' 12:00:00',
                'title'     => "Entry {$i}",
                'body'      => "Body {$i}",
                'is_public' => $i <= $public ? 1 : 0,
            ]);
        }
    }

    // -----------------------------------------------------------------------
    // Add-on NOT installed (lstr_newsfeed absent from $target)
    // -----------------------------------------------------------------------

    public function testPreviewWarnsWhenAddonNotInstalledAndSourceTableMissing(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame('Updates (blog entries)', $row['type']);
        $this->assertSame(0, $row['found']);
        $this->assertSame(0, $row['import']);
        $this->assertSame(0, $row['skip']);
        $this->assertSame([
            'News Feed add-on is not installed yet — running the import will install it automatically so this data is not lost.',
            'Table `blog` not found — check the Blog Table Name setting.',
        ], $row['warnings']);
    }

    public function testPreviewWarnsWhenAddonNotInstalledAndAllEntriesPublic(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();
        $this->seedBlog($source, total: 3, public: 3);

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame(3, $row['found']);
        $this->assertSame(3, $row['import']);
        $this->assertSame(0, $row['skip']);
        $this->assertSame([
            'News Feed add-on is not installed yet — running the import will install it automatically so this data is not lost.',
        ], $row['warnings']);
    }

    public function testPreviewWarnsWhenAddonNotInstalledAndSomeEntriesNonPublic(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();
        $this->seedBlog($source, total: 5, public: 3);

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame(5, $row['found']);
        $this->assertSame(3, $row['import']);
        $this->assertSame(2, $row['skip']);
        $this->assertSame([
            'News Feed add-on is not installed yet — running the import will install it automatically so this data is not lost.',
            '2 non-public entries will be skipped.',
        ], $row['warnings']);
    }

    // -----------------------------------------------------------------------
    // Add-on installed (lstr_newsfeed present in $target)
    // -----------------------------------------------------------------------

    public function testPreviewDoesNotWarnAboutAddonWhenInstalledAndSourceTableMissing(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();
        $this->installNewsfeedAddon($target);

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame(0, $row['found']);
        $this->assertSame(['Table `blog` not found — check the Blog Table Name setting.'], $row['warnings']);
    }

    public function testPreviewHasNoWarningsWhenAddonInstalledAndAllEntriesPublic(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();
        $this->installNewsfeedAddon($target);
        $this->seedBlog($source, total: 4, public: 4);

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame(4, $row['found']);
        $this->assertSame(4, $row['import']);
        $this->assertSame(0, $row['skip']);
        $this->assertSame([], $row['warnings']);
    }

    public function testPreviewWarnsAboutSingleNonPublicEntryWhenAddonInstalled(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();
        $this->installNewsfeedAddon($target);
        $this->seedBlog($source, total: 4, public: 3);

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions());

        $row = $preview->rows[0];
        $this->assertSame(4, $row['found']);
        $this->assertSame(3, $row['import']);
        $this->assertSame(1, $row['skip']);
        $this->assertSame(['1 non-public entry will be skipped.'], $row['warnings']);
    }

    // -----------------------------------------------------------------------
    // import_updates = false
    // -----------------------------------------------------------------------

    public function testPreviewReturnsNoRowsWhenUpdatesNotSelected(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();

        $preview = $this->adapter()->preview($source, $target, $this->makeOptions(['import_updates' => '0']));

        $this->assertSame([], $preview->rows);
    }

    // -----------------------------------------------------------------------
    // fu_prefix validation (SQL injection guard)
    // -----------------------------------------------------------------------

    public function testPreviewRejectsFuPrefixWithIllegalCharacters(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid table prefix');

        $this->adapter()->preview($source, $target, $this->makeOptions([
            'fu_prefix' => 'blog` UNION SELECT password_hash FROM lstr_admin_users-- ',
        ]));
    }

    /**
     * A target that reads MySQL's null-safe `<=>` as SQLite's `IS`, so run() works
     * here, and an entry titled 'Entry 2' that can't be saved.
     */
    private function runnableTarget(): PDO
    {
        $pdo = new class ('sqlite::memory:') extends PDO {
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                return parent::prepare(str_replace('<=>', 'IS', $query), $options);
            }
        };
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        $pdo->exec("CREATE TABLE owned (listingid INTEGER PRIMARY KEY, title TEXT NOT NULL DEFAULT '')");
        $this->installNewsfeedAddon($pdo);
        $pdo->exec("CREATE TRIGGER no_entry_2 BEFORE INSERT ON lstr_newsfeed WHEN NEW.title = 'Entry 2'
                    BEGIN SELECT RAISE(ABORT, 'disk full on secret-host.example'); END");
        return $pdo;
    }

    /** Its errors are a list of messages like every importer's, not a number (a saved report refuses a number). */
    public function testRunListsEachEntryItCouldntSave(): void
    {
        $source = $this->makePdo();
        $this->seedBlog($source, 3, 3);
        $target = $this->runnableTarget();

        $result = $this->adapter()->run($source, $target, $this->makeOptions());

        $row = $result->rows[0];
        $this->assertSame(2, $row['imported']);
        $this->assertCount(1, $row['errors']);
        $this->assertStringStartsWith("Blog entry #2 ('Entry 2') couldn't be saved: a database error", $row['errors'][0]);
        $this->assertStringNotContainsString('secret-host', $row['errors'][0]);
        $this->assertSame([], $row['skipped_items']);
        $this->assertSame(1, $result->dataErrors());
        $this->assertSame($row['errors'], \Luster\Import\ImportResult::fromArray($result->toArray())->rows[0]['errors'], 'a saved report keeps them');
    }

    public function testRunWithNothingWrongHasAnEmptyErrorList(): void
    {
        $source = $this->makePdo();
        $this->seedBlog($source, 1, 1);

        $result = $this->adapter()->run($source, $this->runnableTarget(), $this->makeOptions());

        $this->assertSame([], $result->rows[0]['errors']);
        $this->assertSame(0, $result->dataErrors());
    }

    public function testRunRejectsFuPrefixWithIllegalCharacters(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();

        // Refused before anything was written: the import page says "Nothing was imported".
        $this->expectException(\Luster\Import\ImportRefused::class);
        $this->expectExceptionMessage('Invalid table prefix');

        $this->adapter()->run($source, $target, $this->makeOptions([
            'fu_prefix' => "blog`; DROP TABLE lstr_admin_users;--",
        ]));
    }

    public function testPreviewAcceptsFuPrefixWithUnderscoresAndDigits(): void
    {
        $source = $this->makePdo();
        $target = $this->makePdo();

        // A valid, if unusual, prefix must not be rejected - proves the guard
        // isn't overly strict.
        $preview = $this->adapter()->preview($source, $target, $this->makeOptions([
            'fu_prefix' => 'blog_2026_v2',
        ]));

        $this->assertSame(0, $preview->rows[0]['found']);
    }

    // -----------------------------------------------------------------------
    // Newsfeed HTML formatting (src/Support/NewsfeedBodySanitizer.php)
    // -----------------------------------------------------------------------

    // No run()-level regression test here: this adapter's Updates insert path
    // (run(), ~line 255) unconditionally prepares a duplicate-check statement
    // using MySQL's null-safe `<=>` operator, which SQLite's PDO driver
    // rejects at prepare() time regardless of conflict_strategy - a
    // pre-existing test-double limitation unrelated to this feature, and not
    // one to fix as a side effect of it. NewsfeedBodySanitizer runs at read
    // time only; confirmed directly by reading the insert path (~line 292:
    // `$body = (string) $row['body']`, no sanitizer call, stored as-is) that
    // this importer's write path is unaffected either way.
}
