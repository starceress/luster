<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\FanaticallyImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fanatically's own Listing Admin and Enthusiast imports marked each listing with
 * the script it came from (data_source) and its number there (ext_listing_id).
 * The Listings step saves those as this site's origin links, 'fn-la:<key>' and
 * 'fn-enth:<key>' in lstr_listing_external_refs, rebuilt as a whole set
 * (FanaticallyImportSource::rebuildOrigins()). Unit 6-8a.
 */
final class FanaticallyOriginLinksTest extends TestCase
{
    use FanaticallyImportFixture;

    private const LA   = 'fn-la:test-site';
    private const ENTH = 'fn-enth:test-site';

    /** A Fanatically 1.2.3 source: the fixture's, plus the two columns its install has. */
    private function sourceWithOrigins(?PDO $pdo = null): PDO
    {
        $src = $this->makeSource($pdo);
        $src->exec("ALTER TABLE listings ADD COLUMN data_source TEXT NOT NULL DEFAULT 'native'");
        $src->exec('ALTER TABLE listings ADD COLUMN ext_listing_id INTEGER NOT NULL DEFAULT 0');
        return $src;
    }

    private function setOrigin(PDO $src, int $id, string $script, mixed $number): void
    {
        $src->prepare('UPDATE listings SET data_source = :s, ext_listing_id = :n WHERE id = :id')
            ->execute(['s' => $script, 'n' => $number, 'id' => $id]);
    }

    /** @return array<string, array<string,int>> source => [old number => Luster listing id], both of this site's sources */
    private static function origins(PDO $tgt): array
    {
        $found = [self::ENTH => [], self::LA => []];
        $st    = $tgt->prepare('SELECT source, external_id, listing_id FROM lstr_listing_external_refs
                                 WHERE source IN (:la, :enth) ORDER BY source, external_id');
        $st->execute(['la' => self::LA, 'enth' => self::ENTH]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['source']][(string) $row['external_id']] = (int) $row['listing_id'];
        }
        return $found;
    }

    /** The Luster listing a Fanatically listing went into, from its own record. */
    private static function lusterIdOf(PDO $tgt, int $fanaticallyId): int
    {
        $st = $tgt->prepare('SELECT listing_id FROM lstr_listing_external_refs WHERE source = :s AND external_id = :e');
        $st->execute(['s' => self::fixtureRefSource(), 'e' => (string) $fanaticallyId]);
        $id = $st->fetchColumn();
        self::assertNotFalse($id, "Fanatically listing #{$fanaticallyId} was imported");
        return (int) $id;
    }

    /** @return array<string,mixed> */
    private function listingsRow(PDO $src, PDO $tgt, array $options = []): array
    {
        return $this->resultRow($this->runImport($src, $tgt, $this->options(['import_listings' => '1'] + $options)), 'Owned Listings');
    }

    /** Moon came from Listing Admin #7, Sun from Enthusiast #3, Star is Fanatically's own. */
    private function threeListings(PDO $src): void
    {
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Sun', 'https://fans.test/sun');
        $this->addSourceListing($src, 3, 'Star', 'https://fans.test/star');
        $this->setOrigin($src, 1, 'listing_admin', 7);
        $this->setOrigin($src, 2, 'enthusiast', 3);
    }

    public function testEachScriptsOldNumbersAreSavedWithTheirListing(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);

        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $row['errors']);
        self::assertSame([
            self::ENTH => ['3' => self::lusterIdOf($tgt, 2)],
            self::LA   => ['7' => self::lusterIdOf($tgt, 1)],
        ], self::origins($tgt));
        self::assertContains('Luster saved the old numbers Fanatically kept for listings that came from Listing Admin (1) and Enthusiast (1).', $row['warnings']);
        // Unit 6-8b: which bridges their old pages use, and where the downloads are.
        self::assertContains(
            'For their old pages, use the Listing Admin and Enthusiast bridges set up as "moved through Fanatically" for Source ID test-site, '
            . 'and the CodeSort bridge the same way for CodeSort pages that show their codes. '
            . 'The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has the downloads, with the Source ID filled in.',
            $row['warnings']
        );
        // Fanatically's own records are still there, one per listing.
        self::assertSame(3, (int) $tgt->query("SELECT COUNT(*) FROM lstr_listing_external_refs WHERE source = 'fanatically:test-site'")->fetchColumn());
    }

    public function testANumberTwoListingsShareBelongsToTheLowestFanaticallyId(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        // Added highest first: the rule follows the IDs, never the order rows come in.
        $this->addSourceListing($src, 5, 'Echo', 'https://fans.test/echo');
        $this->addSourceListing($src, 2, 'Bloom', 'https://fans.test/bloom');
        $this->setOrigin($src, 5, 'listing_admin', 7);
        $this->setOrigin($src, 2, 'listing_admin', 7);

        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $row['errors']);
        self::assertSame([self::ENTH => [], self::LA => ['7' => self::lusterIdOf($tgt, 2)]], self::origins($tgt));
        self::assertContains(
            'Listing Admin listing #7 was on two Fanatically listings: "Bloom" (#2) and "Echo" (#5). Old pages for #7 show "Bloom" (#2). '
            . 'Set $luster_listing_id on the pages of "Echo" (#5).',
            $row['warnings']
        );
    }

    public function testThreeListingsSharingANumberNameEveryOneThatNeedsItsPagesChanged(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        foreach ([1 => 'Ash', 2 => 'Birch', 3 => 'Cedar'] as $id => $title) {
            $this->addSourceListing($src, $id, $title, 'https://fans.test/' . strtolower($title));
            $this->setOrigin($src, $id, 'enthusiast', 4);
        }

        $row = $this->listingsRow($src, $tgt);

        self::assertContains(
            'Enthusiast listing #4 was on 3 Fanatically listings: "Ash" (#1), "Birch" (#2) and "Cedar" (#3). Old pages for #4 show "Ash" (#1). '
            . 'Set $luster_listing_id on the pages of "Birch" (#2) and "Cedar" (#3).',
            $row['warnings']
        );
    }

    public function testListingsSharingANumberAndAListingNeedNoNote(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        // The same address: both go into one Luster listing (C9), so the old pages agree.
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $this->addSourceListing($src, 2, 'Moon Again', 'https://fans.test/moon');
        $this->setOrigin($src, 1, 'listing_admin', 7);
        $this->setOrigin($src, 2, 'listing_admin', 7);

        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $row['errors']);
        self::assertSame([self::ENTH => [], self::LA => ['7' => self::lusterIdOf($tgt, 1)]], self::origins($tgt));
        foreach ($row['warnings'] as $warning) {
            self::assertStringNotContainsString('was on two Fanatically listings', $warning);
        }
    }

    /** @return array<string, array{string}> */
    public static function strategies(): array
    {
        return ['Skip only' => ['skip'], 'Overwrite' => ['overwrite']];
    }

    /** C16: a listing whose own fields don't change under Skip can still have a new origin. */
    #[DataProvider('strategies')]
    public function testARepeatImportMovesAnOriginAndRemovesAGoneOne(string $strategy): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);

        // In Fanatically, #7 moved from Moon to Star, and Sun's Enthusiast number is gone.
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 3, 'listing_admin', 7);
        $this->setOrigin($src, 2, 'native', 0);
        $row = $this->listingsRow($src, $tgt, ['conflict_strategy' => $strategy]);

        self::assertSame([], $row['errors']);
        self::assertSame([self::ENTH => [], self::LA => ['7' => self::lusterIdOf($tgt, 3)]], self::origins($tgt));
        self::assertContains("1 old Listing Admin or Enthusiast number(s) an earlier import saved aren't in Fanatically any more, so Luster removed them.", $row['warnings']);
    }

    public function testARepeatImportWithNothingChangedWritesNothing(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        $tgt->statements = [];
        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $row['errors']);
        self::assertSame($before, self::origins($tgt));
        self::assertSame([], $tgt->statementsMatching('/^(DELETE FROM|INSERT INTO) lstr_listing_external_refs/'));
    }

    public function testAnotherSitesOriginsAreLeftAlone(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $tgt->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
            (90, 'fn-la:other-site', '7'), (91, 'fn-enth:other-site', '9'), (92, 'listing-admin:test-site', '7')");
        $this->threeListings($src);

        $this->listingsRow($src, $tgt);
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 2, 'native', 0);
        $this->listingsRow($src, $tgt);

        self::assertSame([self::ENTH => [], self::LA => []], self::origins($tgt));
        $others = $tgt->query("SELECT source, external_id, listing_id FROM lstr_listing_external_refs
                                WHERE source IN ('fn-la:other-site', 'fn-enth:other-site', 'listing-admin:test-site') ORDER BY listing_id")->fetchAll();
        self::assertSame([
            ['source' => 'fn-la:other-site', 'external_id' => '7', 'listing_id' => 90],
            ['source' => 'fn-enth:other-site', 'external_id' => '9', 'listing_id' => 91],
            ['source' => 'listing-admin:test-site', 'external_id' => '7', 'listing_id' => 92],
        ], $others);
    }

    public function testAStepWithErrorsKeepsTheOldSet(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        // Sun's own record can't be updated this time, and #7 moved in Fanatically.
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 3, 'listing_admin', 7);
        $tgt->failOn    = '/^REPLACE INTO lstr_listing_external_refs/';
        $tgt->failTimes = 1;
        $row = $this->listingsRow($src, $tgt);
        $tgt->failOn = null;

        self::assertNotSame([], $row['errors']);
        self::assertSame($before, self::origins($tgt));
        self::assertContains(
            "Some listings came into Fanatically from Listing Admin or Enthusiast, and this step had errors. So Luster didn't update the old "
            . 'Listing Admin and Enthusiast numbers this time, and the ones from the last import are kept.',
            $row['warnings']
        );
    }

    /** @return array<string, array{string, string}> strategy, the statement that fails */
    public static function memberTableFailures(): array
    {
        return [
            "a new listing's table (Skip)" => ['skip', '/^CREATE TABLE IF NOT EXISTS `/'],
            'a new column (Overwrite)'     => ['overwrite', '/^ALTER TABLE `[^`]+` ADD COLUMN/'],
        ];
    }

    /** The member tables are set up after the listings, in the same step: their errors keep the old set too. */
    #[DataProvider('memberTableFailures')]
    public function testAMemberTableThatCantBeSetUpKeepsTheOldSet(string $strategy, string $failing): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        // #7 moves to Star and Sun's number goes, while a member table can't be set up:
        // a new listing's under Skip, Star's new field's column under Overwrite.
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 2, 'native', 0);
        $this->setOrigin($src, 3, 'listing_admin', 7);
        $this->addSourceListing($src, 4, 'Comet', 'https://fans.test/comet');
        $src->prepare('UPDATE listings SET custom_fields = :cf WHERE id = 3')
            ->execute(['cf' => json_encode([['name' => 'Favorite Song', 'label' => 'Song']], JSON_THROW_ON_ERROR)]);
        $tgt->failOn = $failing;
        $row = $this->listingsRow($src, $tgt, ['conflict_strategy' => $strategy]);
        $tgt->failOn = null;

        self::assertSomeWarningContains($row['errors'], "member table couldn't be set up");
        self::assertSame($before, self::origins($tgt));
        self::assertSomeWarningContains($row['warnings'], 'this step had errors. ' . "So Luster didn't update the old Listing Admin and Enthusiast numbers");
    }

    /** Moon's address now belongs to another Luster listing, so Moon is refused. */
    private function refuseMoon(PDO $src, PDO $tgt): void
    {
        $tgt->exec("INSERT INTO owned (dbtable, title, subject, url) VALUES ('other', 'Other', 'Other', 'https://fans.test/other')");
        $src->exec("UPDATE listings SET url = 'https://fans.test/other' WHERE id = 1");
    }

    public function testARefusedListingThatOwnsANumberKeepsTheOldSetAndIsNamed(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        $this->refuseMoon($src, $tgt);
        $this->setOrigin($src, 2, 'enthusiast', 4); // a change that would otherwise be saved
        $row = $this->listingsRow($src, $tgt);

        self::assertSame($before, self::origins($tgt));
        self::assertContains(
            'Old pages for Listing Admin listing #7 belong to Fanatically listing "Moon" (#1), which wasn\'t imported. '
            . "So Luster didn't update the old Listing Admin and Enthusiast numbers this time, and the ones from the last import are kept. "
            . "Import again once it's imported.",
            $row['warnings']
        );
    }

    public function testARefusedListingThatOnlySharesANumberDoesntHoldTheRestBack(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 2, 'listing_admin', 7);
        $this->setOrigin($src, 3, 'enthusiast', 3);
        $this->listingsRow($src, $tgt);

        // Moon (#1) now shares #7 with Sun (#2), and is refused. Moon would own #7, so that keeps the set.
        $this->setOrigin($src, 1, 'listing_admin', 7);
        $this->refuseMoon($src, $tgt);
        $row = $this->listingsRow($src, $tgt);
        self::assertSame(['3' => self::lusterIdOf($tgt, 3)], self::origins($tgt)[self::ENTH]);
        self::assertSame(['7' => self::lusterIdOf($tgt, 2)], self::origins($tgt)[self::LA]);
        self::assertSomeWarningContains($row['warnings'], 'Old pages for Listing Admin listing #7 belong to Fanatically listing "Moon" (#1)');

        // Moon is still refused but carries no number now, so the rest is saved.
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 3, 'enthusiast', 5);
        $row = $this->listingsRow($src, $tgt);
        self::assertSame(['5' => self::lusterIdOf($tgt, 3)], self::origins($tgt)[self::ENTH]);
    }

    public function testARefusedListingSharingAHigherIdNeverBlocksItsOwner(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->addSourceListing($src, 1, 'Other Moon', 'https://fans.test/elsewhere');
        $this->addSourceListing($src, 2, 'Moon', 'https://fans.test/moon');
        $this->listingsRow($src, $tgt);

        // #2 now shares #7 with #1 (the owner), and #2 is refused.
        $this->setOrigin($src, 1, 'listing_admin', 7);
        $this->setOrigin($src, 2, 'listing_admin', 7);
        $tgt->exec("INSERT INTO owned (dbtable, title, subject, url) VALUES ('other', 'Other', 'Other', 'https://fans.test/other')");
        $src->exec("UPDATE listings SET url = 'https://fans.test/other' WHERE id = 2");
        $row = $this->listingsRow($src, $tgt);

        self::assertSame(['7' => self::lusterIdOf($tgt, 1)], self::origins($tgt)[self::LA]);
        self::assertSomeWarningContains($row['warnings'], 'Luster saved the old numbers Fanatically kept for listings that came from Listing Admin (1).');
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableNumbers(): array
    {
        return ['text' => ['seven'], 'below zero' => [-7], 'a fraction' => ['7.5'], 'nothing' => [null]];
    }

    #[DataProvider('unreadableNumbers')]
    public function testANumberThatCantBeReadKeepsTheOldSet(mixed $number): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        // SQLite keeps whatever it's given. (A NULL needs the column rebuilt without NOT NULL.)
        if ($number === null) {
            $src->exec('CREATE TABLE listings_copy AS SELECT * FROM listings');
            $src->exec('DROP TABLE listings');
            $src->exec('ALTER TABLE listings_copy RENAME TO listings');
        }
        $this->setOrigin($src, 2, 'enthusiast', $number);
        $this->setOrigin($src, 3, 'listing_admin', 8);
        $row = $this->listingsRow($src, $tgt);

        self::assertSame($before, self::origins($tgt));
        self::assertContains(
            'Luster couldn\'t read which script Fanatically listing #2 (Sun) came from, or its number there. '
            . "So Luster didn't update the old Listing Admin and Enthusiast numbers this time, and the ones from the last import are kept.",
            $row['warnings']
        );
    }

    public function testAScriptLusterDoesntKnowIsLeftOutWithANote(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->setOrigin($src, 3, 'codesort', 5);

        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $row['errors']);
        self::assertSame([
            self::ENTH => ['3' => self::lusterIdOf($tgt, 2)],
            self::LA   => ['7' => self::lusterIdOf($tgt, 1)],
        ], self::origins($tgt));
        self::assertContains(
            'Fanatically listing #3 (Star) came from "codesort", which Luster doesn\'t keep old numbers for. '
            . 'Set $luster_listing_id on its old pages.',
            $row['warnings']
        );
    }

    public function testNumberZeroAndFanaticallysOwnListingsHaveNoOrigin(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->setOrigin($src, 1, 'listing_admin', 0);
        $this->setOrigin($src, 3, 'native', 12);

        $row = $this->listingsRow($src, $tgt);

        self::assertSame([self::ENTH => ['3' => self::lusterIdOf($tgt, 2)], self::LA => []], self::origins($tgt));
        self::assertContains('Luster saved the old numbers Fanatically kept for listings that came from Enthusiast (1).', $row['warnings']);
        self::assertSomeWarningContains($row['warnings'], 'For their old pages, use the Enthusiast bridge set up as "moved through Fanatically" for Source ID test-site,');
    }

    public function testAFailedSaveIsUndoneAndSaysSo(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        // #7 moves: its old link is deleted first, then the new one can't be inserted.
        $this->setOrigin($src, 1, 'native', 0);
        $this->setOrigin($src, 3, 'listing_admin', 7);
        $tgt->failOn = '/^INSERT INTO lstr_listing_external_refs \(listing_id, source, external_id\) VALUES/';
        $row = $this->listingsRow($src, $tgt);
        $tgt->failOn = null;

        self::assertSame($before, self::origins($tgt));
        self::assertCount(1, $row['errors']);
        self::assertStringStartsWith("Luster couldn't save the old Listing Admin and Enthusiast numbers Fanatically kept: a database error; reference ", $row['errors'][0]);
        self::assertStringEndsWith(' The ones from the last import are kept.', $row['errors'][0]);
        self::assertFalse($tgt->inTransaction());
    }

    public function testTheSetIsReadBackBeforeItsKept(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->threeListings($src);
        $this->listingsRow($src, $tgt);
        $before = self::origins($tgt);

        // Something else adds a link between the save and the read back.
        $this->setOrigin($src, 2, 'enthusiast', 4);
        $reads = 0;
        $tgt->beforeStatement = static function (string $sql) use ($tgt, &$reads): void {
            if (str_starts_with($sql, 'SELECT source, external_id, listing_id FROM lstr_listing_external_refs') && ++$reads === 2) {
                $tgt->quiet("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (99, 'fn-la:test-site', '99')");
            }
        };
        $row = $this->listingsRow($src, $tgt);
        $tgt->beforeStatement = null;

        self::assertSame(2, $reads);
        self::assertSame($before, self::origins($tgt));
        self::assertSame(
            ["Luster couldn't save the old Listing Admin and Enthusiast numbers Fanatically kept: they didn't read back the way they were saved. The ones from the last import are kept."],
            $row['errors']
        );
    }

    public function testAnOlderFanaticallyWithoutTheColumnsChangesNothing(): void
    {
        $src = $this->makeSource();
        $tgt = $this->makeTracingPdo();
        $this->makeOwnedTarget($tgt);
        $this->addSourceListing($src, 1, 'Moon', 'https://fans.test/moon');
        $tgt->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (40, 'fn-la:test-site', '7')");

        $tgt->statements = [];
        $row = $this->listingsRow($src, $tgt);

        self::assertSame([], $tgt->statementsMatching('/lstr_listing_external_refs\s+WHERE source IN/'), 'Not even read');
        self::assertSame([], $row['errors']);
        self::assertSame([self::ENTH => [], self::LA => ['7' => 40]], self::origins($tgt));
        foreach ($row['warnings'] as $warning) {
            self::assertStringNotContainsString('Listing Admin', $warning);
            self::assertStringNotContainsString('Enthusiast', $warning);
        }
        foreach ($this->previewWarnings($src, $tgt, $this->options(['import_listings' => '1'])) as $warning) {
            self::assertStringNotContainsString('another script', $warning);
        }
    }

    public function testThePreviewCountsTheListingsFromEachScript(): void
    {
        $src = $this->sourceWithOrigins();
        $tgt = $this->makeOwnedTarget();
        $this->threeListings($src);
        $this->addSourceListing($src, 4, 'Comet', 'https://fans.test/comet');
        $this->setOrigin($src, 4, 'listing_admin', 7);
        $this->setOrigin($src, 3, 'listing_admin', 0); // no number: nothing to save

        self::assertContains(
            'Data transformed — listings that came into Fanatically from another script: 2 from Listing Admin and 1 from Enthusiast. '
            . "They're imported as ordinary Luster listings, and Luster saves their old numbers with them, so their old pages work with "
            . 'the Listing Admin and Enthusiast bridges set up as "moved through Fanatically". The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has the downloads.',
            $this->previewWarnings($src, $tgt, $this->options(['import_listings' => '1']))
        );

        $this->setOrigin($src, 2, 'native', 0);
        self::assertContains(
            'Data transformed — listings that came into Fanatically from another script: 2 from Listing Admin. '
            . "They're imported as ordinary Luster listings, and Luster saves their old numbers with them, so their old pages work with "
            . 'the Listing Admin bridge set up as "moved through Fanatically". The Fanatically Bridge page (Admin, Collective, Migration & Bridges) has the downloads.',
            $this->previewWarnings($src, $tgt, $this->options(['import_listings' => '1']))
        );
    }
}
