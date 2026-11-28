<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * What a Fanatically import's result gives its saved report (Phase 7, 7-2b): what
 * Fanatically's database says about itself (its version stamp and optional parts),
 * the Source ID, whether it refused, and the listing map: each Fanatically listing,
 * the Luster listing it went to and what happened to it.
 */
final class FanaticallyRunReportTest extends TestCase
{
    use FanaticallyImportFixture;

    /** A Fanatically site with two listings, Moon and Sun. */
    private function site(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        return $src;
    }

    private function listings(array $more = []): \Luster\Import\ImportOptions
    {
        return $this->options(['import_listings' => '1'] + $more);
    }

    /** @return array<int, array{id:int,title:string,luster_id:int|null,outcome:string,reason:string}> by Fanatically id */
    private static function mapOf(ImportResult $result): array
    {
        return array_column($result->listingMap, null, 'id');
    }

    // ---- What Fanatically says about itself -------------------------------

    public function testTheHeaderSaysWhatFanaticallysDatabaseSays(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('_schema_version', '1.2.3')");

        $result = $this->runImport($src, $this->makeOwnedTarget(), $this->listings());

        self::assertNull($result->stop);
        self::assertSame('test-site', $result->sourceInfo['source_key']);
        self::assertSame(['state' => 'stamped', 'value' => '1.2.3'], $result->sourceInfo['fanatically_version']);
        self::assertSame('present', $result->sourceInfo['parts']['kim']);
        self::assertSame('absent', $result->sourceInfo['parts']['wishlist']);
        self::assertSame(
            ['listing_categories', 'joined_categories', 'wishlist', 'kim', 'adoption', 'pending_update', 'parent_id', 'origins', 'fff_ids'],
            array_keys($result->sourceInfo['parts']),
            'every optional part, found or not',
        );
        // And it all survives being saved.
        self::assertSame($result->sourceInfo, ImportResult::fromArray($result->toArray())->sourceInfo);
    }

    public function testNoStampMeansOlderThan1116OrNeverUpgraded(): void
    {
        $result = $this->runImport($this->site(), $this->makeOwnedTarget(), $this->listings());

        self::assertSame(['state' => 'none', 'value' => ''], $result->sourceInfo['fanatically_version']);
    }

    public function testAStampLusterCantReadSaysSoAndTheImportGoesOn(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $src->failOn = "/WHERE setting_key = '_schema_version'/";

        $result = $this->runImport($src, $this->makeOwnedTarget(), $this->listings());

        self::assertSame(['state' => 'unreadable', 'value' => ''], $result->sourceInfo['fanatically_version']);
        self::assertNull($result->stop);
        self::assertCount(2, $result->listingMap);
    }

    // ---- Refusals ---------------------------------------------------------

    public function testARefusalBeforeAnythingIsWrittenIsMarkedAndStillSaysWhatItFound(): void
    {
        $src = $this->site();
        $src->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('_schema_version', '1.2.0')");

        // Luster's older enth_ layout: refused before anything is written.
        $result = $this->runImport($src, $this->makeEnthTarget(), $this->listings());

        self::assertSame(ImportResult::REFUSED, $result->stop);
        self::assertSame(ImportReport::REFUSED, ImportReport::outcomeOf($result));
        self::assertSame('1.2.0', $result->sourceInfo['fanatically_version']['value']);
        self::assertSame([], $result->listingMap);
    }

    public function testAPartLusterCouldntCheckIsARefusal(): void
    {
        $src = $this->site($this->makeTracingPdo());
        $src->failOn = "/^SELECT name FROM sqlite_master WHERE type='table' AND name=:t$/";

        $result = $this->runImport($src, $this->makeOwnedTarget(), $this->listings());

        self::assertSame(ImportResult::REFUSED, $result->stop);
        self::assertContains('unreadable', $result->sourceInfo['parts']);
    }

    public function testASourceIdLusterCantUseIsARefusal(): void
    {
        $tgt    = $this->makeOwnedTarget();
        $result = $this->runImport($this->site(), $tgt, $this->listings(['fn_source_id' => 'Not Valid!']));

        self::assertSame(ImportResult::REFUSED, $result->stop);
        self::assertSame('', $result->sourceInfo['source_key']);
        self::assertSame(0, (int) $tgt->query('SELECT COUNT(*) FROM owned')->fetchColumn());
    }

    public function testAnImportThatRanToItsEndIsntMarked(): void
    {
        $result = $this->runImport($this->site(), $this->makeOwnedTarget(), $this->listings());

        self::assertNull($result->stop);
        self::assertSame(ImportReport::FINISHED, ImportReport::outcomeOf($result));
    }

    // ---- The listing map --------------------------------------------------

    public function testTheListingMapFollowsEachListingAcrossImports(): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();

        $first = self::mapOf($this->runImport($src, $tgt, $this->listings()));
        $ids   = $tgt->query('SELECT url, listingid FROM owned')->fetchAll(PDO::FETCH_KEY_PAIR);

        self::assertSame(['id' => 1, 'title' => 'Moon', 'luster_id' => (int) $ids['https://fans.test/moon'], 'outcome' => 'new', 'reason' => ''], $first[1]);
        self::assertSame('new', $first[2]['outcome']);
        self::assertSame((int) $ids['https://fans.test/sun'], $first[2]['luster_id']);

        $again = self::mapOf($this->runImport($src, $tgt, $this->listings()));
        self::assertSame('kept', $again[1]['outcome'], 'Skip leaves it as it is');
        self::assertSame($first[1]['luster_id'], $again[1]['luster_id']);

        $src->exec("UPDATE listings SET title = 'Moon Fans' WHERE id = 1");
        $over = self::mapOf($this->runImport($src, $tgt, $this->listings(['conflict_strategy' => 'overwrite'])));
        self::assertSame('updated', $over[1]['outcome']);
        self::assertSame('Moon Fans', $over[1]['title']);
    }

    public function testAListingLusterCantPlaceIsNotImportedWithWhy(): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget();
        // Two Luster listings at Sun's address: Luster won't guess which one it is.
        $tgt->exec("INSERT INTO owned (title, subject, url) VALUES ('Sun A', 'Sun', 'https://fans.test/sun'), ('Sun B', 'Sun', 'https://fans.test/sun')");

        $map = self::mapOf($this->runImport($src, $tgt, $this->listings()));

        self::assertSame('new', $map[1]['outcome']);
        self::assertSame('not_imported', $map[2]['outcome']);
        self::assertNull($map[2]['luster_id']);
        self::assertStringContainsString('Sun', $map[2]['reason']);
        self::assertNotSame('', $map[2]['reason']);
    }

    public function testAListingThatCouldntBeSavedAndTheOnesAfterItSayWhy(): void
    {
        $src = $this->site();
        $tgt = $this->makeOwnedTarget($this->makeTracingPdo());
        $tgt->failWhen = static fn(string $sql): bool => str_starts_with(trim($sql), 'INSERT INTO `owned`') && !str_contains($sql, 'lstr_');

        $map = self::mapOf($this->runImport($src, $tgt, $this->listings()));

        self::assertSame('not_imported', $map[1]['outcome']);
        self::assertStringContainsString("couldn't be saved", $map[1]['reason']);
        self::assertSame('not_imported', $map[2]['outcome']);
        self::assertStringContainsString('Fanatically listing #1', $map[2]['reason'], 'the one it depended on');
    }

    public function testNoListingsStepMeansNoMap(): void
    {
        $result = $this->runImport($this->site(), $this->makeOwnedTarget(), $this->options(['import_categories' => '1']));

        self::assertSame([], $result->listingMap);
    }
}
