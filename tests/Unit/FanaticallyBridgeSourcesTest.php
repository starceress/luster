<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportResult;
use Luster\Support\FanaticallyBridgeSources;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Unit 6-8b: the Fanatically sites a bridge download can be set up for
 * (FanaticallyBridgeSources), and the Fanatically Bridge page that offers those
 * downloads (templates/admin/collective/fanatically-bridges.php), which the
 * Fanatically Bridge tile and the Fanatically import's results page lead to.
 */
final class FanaticallyBridgeSourcesTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE lstr_listing_external_refs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL, source TEXT NOT NULL,
            external_id TEXT NOT NULL, external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
        )');
        $this->pdo->exec("CREATE TABLE lstr_import_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
            placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
            UNIQUE (source, entity, external_id, placement))");
    }

    public function testEverySiteWithItsLinksOfEachKind(): void
    {
        $this->links([
            [1, 'fanatically:site-a', '1'], [2, 'fanatically:site-a', '2'], [1, 'fn-la:site-a', '7'],
            [3, 'fn-enth:site-b', '3'], [3, 'fn-la:site-b', '3'], [3, 'fn-enth:site-b', '4'],
            [4, 'fanatically:site-c', '1'],
            // Not a site's links: the shared records from before Source IDs, other
            // imports' links, and sources that don't hold a valid Source ID.
            [5, 'fanatically', '1'], [5, 'listing-admin:site-a', '1'], [5, 'codesort', '1'], [5, 'enthusiast', '1'],
            [5, 'fanatically:Site D', '1'], [5, 'fn-la:', '1'], [5, 'fn-enth:site_e', '1'], [5, 'fanaticallyx:site-f', '1'],
        ]);
        // Import records: site-a's categories, and site-r, whose import brought only its
        // joined listings and categories, so it has no listing link at all.
        $this->records([
            ['fanatically:site-a', 'category', '1'], ['fanatically:site-r', 'joined', '4'], ['fanatically:site-r', 'category', '1'],
            ['fanatically', 'joined', '9'], ['listing-admin:site-q', 'category', '1'], ['fanatically:Site Q', 'joined', '1'],
        ]);

        self::assertSame([
            ['key' => 'site-a', 'fanatically' => 2, 'listing_admin' => 1, 'enthusiast' => 0, 'records' => 1],
            ['key' => 'site-b', 'fanatically' => 0, 'listing_admin' => 1, 'enthusiast' => 2, 'records' => 0],
            ['key' => 'site-c', 'fanatically' => 1, 'listing_admin' => 0, 'enthusiast' => 0, 'records' => 0],
            ['key' => 'site-r', 'fanatically' => 0, 'listing_admin' => 0, 'enthusiast' => 0, 'records' => 2],
        ], FanaticallyBridgeSources::all($this->pdo));
    }

    public function testNoSitesIsAnEmptyListAndAFailedReadThrows(): void
    {
        self::assertSame([], FanaticallyBridgeSources::all($this->pdo));

        $this->pdo->exec('DROP TABLE lstr_listing_external_refs');
        $this->expectException(\PDOException::class);
        FanaticallyBridgeSources::all($this->pdo);
    }

    /** An install from before the records table (Migration 115) reads its listing links only. */
    public function testWithoutTheRecordsTableOnlyListingLinksCount(): void
    {
        $this->links([[1, 'fanatically:site-a', '1']]);
        $this->pdo->exec('DROP TABLE lstr_import_records');

        self::assertSame(
            [['key' => 'site-a', 'fanatically' => 1, 'listing_admin' => 0, 'enthusiast' => 0, 'records' => 0]],
            FanaticallyBridgeSources::all($this->pdo)
        );
        self::assertSame(1, FanaticallyBridgeSources::linksFor($this->pdo, 'fanatically', 'site-a'));
    }

    public function testLinksForCountsWhatThatBridgeReads(): void
    {
        $this->links([
            [1, 'fanatically:site-a', '1'], [1, 'fn-la:site-a', '7'], [2, 'fn-enth:site-a', '3'], [2, 'fn-enth:site-a', '4'],
            [3, 'fn-la:site-b', '7'], [3, 'listing-admin:site-a', '7'], [3, 'codesort', '7'],
        ]);

        self::assertSame(1, FanaticallyBridgeSources::linksFor($this->pdo, 'fanatically', 'site-a'), "only Fanatically's own numbers");
        self::assertSame(2, FanaticallyBridgeSources::linksFor($this->pdo, 'listing-admin', 'site-a'), "Listing Admin's old numbers and Fanatically's own");
        self::assertSame(3, FanaticallyBridgeSources::linksFor($this->pdo, 'enthusiast', 'site-a'));
        self::assertSame(4, FanaticallyBridgeSources::linksFor($this->pdo, 'codesort', 'site-a'), 'both scripts and Fanatically');
        self::assertSame(0, FanaticallyBridgeSources::linksFor($this->pdo, 'enthusiast', 'site-b'), "site-b has only Listing Admin's");
        self::assertSame(0, FanaticallyBridgeSources::linksFor($this->pdo, 'fanatically', 'site-b'));
        self::assertSame(0, FanaticallyBridgeSources::linksFor($this->pdo, 'listing-admin', 'site-z'));
    }

    /**
     * The Fanatically bridge reads a site's import records too (its category links and
     * latest joined box), so a site with only those can have one. The old scripts'
     * bridges read listing links only.
     */
    public function testImportRecordsCountForTheFanaticallyBridgeOnly(): void
    {
        $this->links([[1, 'fanatically:site-a', '1']]);
        $this->records([['fanatically:site-a', 'category', '1'], ['fanatically:site-r', 'joined', '4'], ['fanatically:site-r', 'category', '1']]);

        self::assertSame(2, FanaticallyBridgeSources::linksFor($this->pdo, 'fanatically', 'site-a'));
        self::assertSame(2, FanaticallyBridgeSources::linksFor($this->pdo, 'fanatically', 'site-r'));
        foreach (['listing-admin', 'enthusiast', 'codesort'] as $set) {
            self::assertSame(0, FanaticallyBridgeSources::linksFor($this->pdo, $set, 'site-r'), "{$set} reads no records");
        }
        self::assertSame(1, FanaticallyBridgeSources::linksFor($this->pdo, 'listing-admin', 'site-a'));
    }

    public function testLinksForRefusesAKeyThatIsntASourceIdOrASetWithoutTheSetting(): void
    {
        foreach ([['listing-admin', 'Site A'], ['fanatically', ''], ['codesort', 'site_a'], ['wordpress', 'site-a']] as [$set, $key]) {
            try {
                FanaticallyBridgeSources::linksFor($this->pdo, $set, $key);
                self::fail("{$set} '{$key}' was read");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testEachSiteLinksToTheBridgesItsLinksCallFor(): void
    {
        $fanatically = ['name' => 'Fanatically', 'set' => 'fanatically', 'param' => 'source'];
        $la          = ['name' => 'Listing Admin', 'set' => 'listing-admin', 'param' => 'via'];
        $enth        = ['name' => 'Enthusiast', 'set' => 'enthusiast', 'param' => 'via'];
        $cs          = ['name' => 'CodeSort', 'set' => 'codesort', 'param' => 'via'];

        self::assertSame([$fanatically], FanaticallyBridgeSources::downloadsFor(self::site('a', 3, 0, 0)));
        self::assertSame([$fanatically, $la, $cs], FanaticallyBridgeSources::downloadsFor(self::site('a', 3, 1, 0)));
        self::assertSame([$enth, $cs], FanaticallyBridgeSources::downloadsFor(self::site('a', 0, 0, 2)));
        self::assertSame([$fanatically, $la, $enth, $cs], FanaticallyBridgeSources::downloadsFor(self::site('a', 1, 1, 1)));
        self::assertSame([$fanatically], FanaticallyBridgeSources::downloadsFor(self::site('a', 0, 0, 0, 2)), 'only import records: the Fanatically bridge');
        self::assertSame([], FanaticallyBridgeSources::downloadsFor(self::site('a', 0, 0, 0)));
    }

    /** One Fanatically site: the plain Fanatically bridge (LUSTER_FN_SOURCE stays blank), and its old pages' bridges. */
    public function testThePageForOneSiteOffersThePlainBridgeAndItsOldPagesBridges(): void
    {
        $html = self::renderPage([self::site('site-a', 2, 1, 0)]);

        self::assertStringContainsString('A bridge is a set of stand-in files with the same names.', $html);
        self::assertStringContainsString('<a href="https://luster.test/sub/admin/compat-bridge/fanatically" class="btn btn-primary btn-sm">', $html);
        self::assertStringContainsString('Download the Fanatically bridge</a>', $html);
        self::assertStringContainsString('<a href="https://luster.test/sub/admin/compat-bridge/listing-admin?via=site-a" class="btn btn-secondary btn-sm">', $html);
        self::assertStringContainsString('Download the Listing Admin bridge</a>', $html);
        self::assertStringContainsString('<a href="https://luster.test/sub/admin/compat-bridge/codesort?via=site-a"', $html);
        self::assertStringNotContainsString('enthusiast?via=', $html, 'no listings came from Enthusiast');
        self::assertStringNotContainsString('?source=', $html);
        self::assertStringNotContainsString('Source ID <code>', $html, 'with one site, no Source IDs to tell apart');
        self::assertStringNotContainsString('Import your Fanatically site first', $html);
        // Luster's setup line, with this Luster's embed folder.
        self::assertStringContainsString(htmlspecialchars("define('LUSTER_EMBED', '/srv/luster/public/embed');", ENT_QUOTES, 'UTF-8'), $html);
        self::assertStringContainsString('class="btn btn-primary btn-xs es-copy ml-auto" data-snippet="', $html);
    }

    public function testThePageForTwoSitesOffersEachSitesOwnCopies(): void
    {
        $html = self::renderPage([self::site('site-a', 2, 1, 0), self::site('site-b', 1, 0, 1), self::site('site-c', 0, 0, 1)]);

        foreach ([
            'fanatically?source=site-a', 'fanatically?source=site-b', 'listing-admin?via=site-a', 'codesort?via=site-a',
            'enthusiast?via=site-b', 'codesort?via=site-b', 'enthusiast?via=site-c', 'codesort?via=site-c',
        ] as $link) {
            self::assertStringContainsString('href="https://luster.test/sub/admin/compat-bridge/' . $link . '"', $html);
        }
        self::assertStringContainsString('Download for site-a</a>', $html);
        self::assertStringNotContainsString('fanatically?source=site-c', $html, 'site-c has no Fanatically listing links');
        self::assertStringNotContainsString('href="https://luster.test/sub/admin/compat-bridge/fanatically"', $html, 'no copy without a Source ID');
        self::assertStringContainsString('Source ID <code>site-b</code>:', $html);
    }

    /**
     * Unit 6-8b, round 1: a site whose import brought only joined listings and
     * categories has no listing link, but its Fanatically pages still need the bridge
     * with its Source ID (category links and the latest joined box), next to a site
     * with listings. The real read, from the database to the page.
     */
    public function testASiteWithOnlyImportRecordsGetsItsOwnFanaticallyCopy(): void
    {
        $this->links([[1, 'fanatically:site-a', '1'], [1, 'fn-la:site-a', '7']]);
        $this->records([['fanatically:site-a', 'category', '1'], ['fanatically:site-b', 'joined', '4'], ['fanatically:site-b', 'category', '1']]);

        $html = self::renderPage(FanaticallyBridgeSources::all($this->pdo));

        self::assertStringContainsString('href="https://luster.test/sub/admin/compat-bridge/fanatically?source=site-a"', $html);
        self::assertStringContainsString('href="https://luster.test/sub/admin/compat-bridge/fanatically?source=site-b"', $html);
        self::assertStringNotContainsString('href="https://luster.test/sub/admin/compat-bridge/fanatically"', $html, 'no copy without a Source ID');
        self::assertStringContainsString('listing-admin?via=site-a"', $html);
        self::assertStringNotContainsString('?via=site-b"', $html, 'site-b has no old numbers');
    }

    public function testThePageSaysWhatToDoWithNothingImportedNothingFromBeforeOrAFailedRead(): void
    {
        $none = self::renderPage([]);
        self::assertStringContainsString('Import your Fanatically site first.', $none);
        self::assertStringContainsString('Once you\'ve imported your Fanatically site, this shows whether you need any of these.', $none);
        self::assertStringContainsString('href="https://luster.test/sub/admin/compat-bridge/fanatically"', $none, 'the files are still there to take');

        $native = self::renderPage([self::site('site-a', 3, 0, 0)]);
        self::assertStringContainsString('Nothing to do here: none of the listings you imported came into Fanatically from Listing Admin or Enthusiast.', $native);
        self::assertStringNotContainsString('?via=', $native);

        $failed = self::renderPage([], false);
        self::assertStringContainsString("Luster couldn't read which Fanatically sites you've imported", $failed);
        self::assertStringNotContainsString('Import your Fanatically site first', $failed);

        $refused = self::renderPage([self::site('site-a', 1, 0, 0)], true, 'That isn\'t a valid Source ID <b>');
        self::assertStringContainsString('<div class="alert alert-error">That isn&#039;t a valid Source ID &lt;b&gt;</div>', $refused);
    }

    public function testTheTileAndTheFanaticallyResultsPageLeadToThePage(): void
    {
        self::assertStringContainsString(
            '<a href="<?= $b ?>/admin/collective/fanatically-bridges" class="surface collective-action-tile">',
            (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/collective/index.php')
        );

        $render = static function (string $source): string {
            $result      = new ImportResult([], [], 1.0, 'test');
            $base_url    = 'https://luster.test';
            $source_name = 'Test';
            ob_start();
            include dirname(__DIR__, 2) . '/templates/admin/import/import-wizard/result.php';

            return (string) ob_get_clean();
        };
        self::assertStringContainsString('<a href="https://luster.test/admin/collective/fanatically-bridges" class="link">Fanatically Bridge</a>', $render('fanatically'));
        self::assertStringNotContainsString('fanatically-bridges', $render('codesort'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param list<array{0: int, 1: string, 2: string}> $links */
    private function links(array $links): void
    {
        $insert = $this->pdo->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ($links as $link) {
            $insert->execute($link);
        }
    }

    /** @param list<array{0: string, 1: string, 2: string}> $records Source, entity, old number. */
    private function records(array $records): void
    {
        $insert = $this->pdo->prepare('INSERT INTO lstr_import_records (source, entity, external_id, target_id) VALUES (?, ?, ?, 1)');
        foreach ($records as $record) {
            $insert->execute($record);
        }
    }

    /**
     * One site as FanaticallyBridgeSources::all() gives it.
     *
     * @return array{key: string, fanatically: int, listing_admin: int, enthusiast: int, records: int}
     */
    private static function site(string $key, int $fanatically, int $listingAdmin, int $enthusiast, int $records = 0): array
    {
        return ['key' => $key, 'fanatically' => $fanatically, 'listing_admin' => $listingAdmin, 'enthusiast' => $enthusiast, 'records' => $records];
    }

    /**
     * The Fanatically Bridge page, as SettingsController::fanaticallyBridges() hands it its values.
     *
     * @param list<array<string, mixed>> $sites
     */
    private static function renderPage(array $sites, bool $readable = true, string $error = ''): string
    {
        return (static function (array $bridge_sites, bool $sites_readable, string $error): string {
            $base_url   = 'https://luster.test/sub/';
            $embed_path = '/srv/luster/public/embed';
            ob_start();
            require dirname(__DIR__, 2) . '/templates/admin/collective/fanatically-bridges.php';

            return (string) ob_get_clean();
        })($sites, $readable, $error);
    }
}
