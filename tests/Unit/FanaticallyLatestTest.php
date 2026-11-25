<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\ImportRecordRepo;
use Luster\Support\FanaticallyBridgeResolver;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically's own "latest" order, for the latest-listing and latest-joined-listing
 * embeds' $luster_latest_by = 'fanatically' (unit 6-4c): which Fanatically site a box
 * picks from (FanaticallyBridgeResolver::latestSource()), and that site's imported
 * listings newest first by the Fanatically ID each had (latestCandidates()).
 */
final class FanaticallyLatestTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            "CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
                source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT '', UNIQUE (source, external_id)
            )"
        );
        $this->db->exec(
            "CREATE TABLE lstr_import_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
                placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
                UNIQUE (source, entity, external_id, placement)
            )"
        );
    }

    /** @param list<array{0: int, 1: string, 2: string}> $links Luster listing, source, Fanatically ID. */
    private function links(array $links): void
    {
        $insert = $this->db->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ($links as $link) {
            $insert->execute($link);
        }
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: int, 4?: string}> $records source, entity, external ID, target, placement. */
    private function records(array $records): void
    {
        $repo = new ImportRecordRepo($this->db);
        foreach ($records as $r) {
            $repo->save($r[0], $r[1], $r[2], $r[4] ?? '', $r[3]);
        }
    }

    private function source(string $key = ''): ?string
    {
        return FanaticallyBridgeResolver::latestSource($this->db, $key);
    }

    public function testASourceIdPicksThatSiteWhateverElseIsImported(): void
    {
        $this->links([[1, 'fanatically:site-a', '1'], [2, 'fanatically:site-b', '1']]);

        self::assertSame('fanatically:site-a', $this->source('site-a'));
        self::assertSame('fanatically:site-c', $this->source('site-c'), 'A site with nothing imported yet is still that site');
        self::assertSame('', $this->source('not a key!'), "A Source ID that isn't valid picks nothing");
    }

    public function testWithoutOneTheOnlyFanaticallySiteLusterHas(): void
    {
        self::assertSame('', $this->source(), 'Nothing imported from Fanatically');

        // Other scripts' links, and a name that only starts like Fanatically's, don't count.
        $this->links([[1, 'codesort', '1'], [2, 'listing-admin:abc', '1'], [3, 'fanatically-old', '1'], [4, 'fanatically:site-a', '1']]);
        self::assertSame('fanatically:site-a', $this->source());
    }

    public function testTheOldSharedSourceIsASiteOfItsOwn(): void
    {
        $this->links([[1, 'fanatically', '1']]);
        self::assertSame('fanatically', $this->source());

        $this->links([[2, 'fanatically:site-a', '2']]);
        self::assertNull($this->source(), 'The shared source and a keyed one are two sites');
    }

    public function testTwoSitesWithoutASourceIdIsNoAnswer(): void
    {
        $this->links([[1, 'fanatically:site-a', '1']]);
        self::assertSame('fanatically:site-a', $this->source());

        // A site with only import records (its categories, say) is a site too.
        $this->records([['fanatically:site-b', ImportRecordRepo::CATEGORY, '3', 21]]);
        self::assertNull($this->source());
        self::assertSame('fanatically:site-b', $this->source('site-b'));
    }

    public function testOwnedListingsComeNewestFirstByTheirFanaticallyId(): void
    {
        $this->links([
            [50, 'fanatically:site-a', '3'],
            [20, 'fanatically:site-a', '9'],
            [30, 'fanatically:site-a', '10'],
            // Two Fanatically listings an import put into one Luster listing.
            [20, 'fanatically:site-a', '2'],
            [77, 'fanatically:site-a', 'x1'],
            [99, 'fanatically:site-b', '11'],
        ]);

        // 10 before 9 (numbers, not text), 20 once at its newest place, Luster's own
        // IDs (50 is the highest) don't decide, and another site's 11 isn't there.
        self::assertSame(
            [30, 20, 50],
            FanaticallyBridgeResolver::latestCandidates($this->db, FanaticallyBridgeResolver::LATEST_OWNED, 'fanatically:site-a'),
        );
        self::assertSame([99], FanaticallyBridgeResolver::latestCandidates($this->db, FanaticallyBridgeResolver::LATEST_OWNED, 'fanatically:site-b'));
        self::assertSame([], FanaticallyBridgeResolver::latestCandidates($this->db, FanaticallyBridgeResolver::LATEST_OWNED, ''));
    }

    public function testJoinedListingsComeFromTheirImportRecords(): void
    {
        $this->records([
            ['fanatically:site-a', ImportRecordRepo::JOINED, '4', 7],
            ['fanatically:site-a', ImportRecordRepo::JOINED, '12', 5],
            ['fanatically:site-a', ImportRecordRepo::JOINED, '5', 9],
            ['fanatically:site-a', ImportRecordRepo::CATEGORY, '99', 1],
            ['fanatically:site-a', ImportRecordRepo::AFFILIATE, '50', 3, 'listing:1'],
            ['fanatically:site-b', ImportRecordRepo::JOINED, '30', 8],
        ]);
        $this->links([[40, 'fanatically:site-a', '100']]);

        self::assertSame(
            [5, 9, 7],
            FanaticallyBridgeResolver::latestCandidates($this->db, FanaticallyBridgeResolver::LATEST_JOINED, 'fanatically:site-a'),
            "Only the site's joined records; the listing links are owned listings",
        );
    }

    public function testBeforeTheImportRecordsTableThereAreNoJoinedListingsAndOnlyLinksCount(): void
    {
        $this->db->exec('DROP TABLE lstr_import_records');
        $this->links([[1, 'fanatically:site-a', '1']]);

        self::assertSame([], FanaticallyBridgeResolver::latestCandidates($this->db, FanaticallyBridgeResolver::LATEST_JOINED, 'fanatically:site-a'));
        self::assertSame('fanatically:site-a', $this->source());
    }

    public function testAReadThatFailsIsNeverNothingFound(): void
    {
        $this->db->exec('DROP TABLE lstr_listing_external_refs');

        $this->expectException(\PDOException::class);
        $this->source();
    }
}
