<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\FanaticallyBridgeResolver;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The lookup behind public/compat/fanatically/luster-bridge.php. Every
 * Fanatically site numbers its listings from 1, so a listing number alone may
 * belong to more than one site.
 */
final class FanaticallyBridgeResolverTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            'CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL,
                source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT \'\', UNIQUE (source, external_id)
            )'
        );
    }

    private function record(string $source, int $fnId, int $lusterId): void
    {
        $this->db->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)')
            ->execute([$lusterId, $source, (string) $fnId]);
    }

    public function testOneSiteIsFoundWithoutTheSetting(): void
    {
        $this->record('fanatically:site-a', 1, 12);

        self::assertSame(12, FanaticallyBridgeResolver::resolve($this->db, 1, ''));
    }

    public function testAnOldSharedRecordIsFoundWithoutTheSetting(): void
    {
        $this->record('fanatically', 1, 12);

        self::assertSame(12, FanaticallyBridgeResolver::resolve($this->db, 1, ''));
    }

    public function testRecordsThatAgreeAreOneAnswer(): void
    {
        // The site imported before Source IDs, then again since: both point at one listing.
        $this->record('fanatically', 1, 12);
        $this->record('fanatically:site-a', 1, 12);

        self::assertSame(12, FanaticallyBridgeResolver::resolve($this->db, 1, ''));
    }

    public function testTwoSitesWithTheSameListingNumberAreNoAnswerWithoutTheSetting(): void
    {
        $this->record('fanatically:site-a', 1, 12);
        $this->record('fanatically:site-b', 1, 30);

        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, ''), "Picking one would show the other site's listing");
    }

    public function testAnOldSharedRecordThatDisagreesIsNoAnswer(): void
    {
        $this->record('fanatically', 1, 12);
        $this->record('fanatically:site-b', 1, 30);

        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, ''));
    }

    public function testTheSettingUsesThatSitesRecord(): void
    {
        $this->record('fanatically:site-a', 1, 12);
        $this->record('fanatically:site-b', 1, 30);

        self::assertSame(12, FanaticallyBridgeResolver::resolve($this->db, 1, 'site-a'));
        self::assertSame(30, FanaticallyBridgeResolver::resolve($this->db, 1, 'site-b'));
    }

    public function testTheSettingNeverFallsBack(): void
    {
        $this->record('fanatically', 1, 12);
        $this->record('fanatically:site-a', 1, 12);

        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, 'site-b'), 'Not the shared record, not another site');
    }

    public function testOtherSourcesArentFanatically(): void
    {
        $this->record('listing-admin', 1, 12);
        $this->record('fansfansfans', 1, 13);
        $this->record('fanaticallyx', 1, 14);
        $this->record('codesort:site-a', 1, 15);

        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, ''));
    }

    public function testABadSettingOrListingNumberIsNoAnswer(): void
    {
        $this->record('fanatically:site-a', 1, 12);

        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, 'Site A'));
        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 1, '%'));
        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 0, ''));
        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, -1, ''));
        self::assertNull(FanaticallyBridgeResolver::resolve($this->db, 2, ''));
    }

    public function testMatchesTellsNoLinkFromMoreThanOne(): void
    {
        $this->record('fanatically:site-a', 1, 30);
        $this->record('fanatically:site-b', 1, 12);
        $this->record('fanatically', 2, 12);
        $this->record('fanatically:site-a', 2, 12);

        self::assertSame([12, 30], FanaticallyBridgeResolver::matches($this->db, 1, ''), 'Both, so the bridge can say the number is shared');
        self::assertSame([12], FanaticallyBridgeResolver::matches($this->db, 2, ''), 'Records that agree are one listing');
        self::assertSame([], FanaticallyBridgeResolver::matches($this->db, 3, ''));
        self::assertSame([30], FanaticallyBridgeResolver::matches($this->db, 1, 'site-a'));
        self::assertSame([], FanaticallyBridgeResolver::matches($this->db, 1, 'Site A'));
    }

    public function testAFailedReadThrowsInsteadOfFindingNothing(): void
    {
        $this->db->exec('DROP TABLE lstr_listing_external_refs');

        $this->expectException(\PDOException::class);
        FanaticallyBridgeResolver::matches($this->db, 1, '');
    }
}
