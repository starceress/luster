<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * C20: the Enthusiast import saves each listing's Enthusiast number with the Luster
 * listing it went into (lstr_listing_external_refs, source 'enthusiast'), so the
 * Enthusiast bridge's old pages ($listing = <number>) find it even when the import
 * gave it a new ID because its own was taken, or matched it to a listing Luster
 * already had (EnthusiastImportSource::saveListingLinks()).
 */
final class EnthusiastImportLinksTest extends TestCase
{
    use EnthusiastImportFixture;

    private const LISTINGS = ['import_owned_listings' => '1'];

    public function testANewListingKeepsItsNumberAndItsLink(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 3, 'moon', 'http://a.test/moon');

        $result = $this->runImport($src, $tgt, self::LISTINGS);

        self::assertSame(['3' => 3], self::links($tgt));
        self::assertContains(
            'Luster saved the Enthusiast numbers of 1 listing(s), so old pages with $listing = <number> find them, even one that got a new ID here.',
            $this->row($result, 'Owned listings')['warnings']
        );
    }

    public function testAListingWhoseNumberWasTakenIsLinkedToItsNewId(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon');
        $this->addTargetListing($tgt, 1, 'stranger', 'http://a.test/stranger');

        $result = $this->runImport($src, $tgt, self::LISTINGS);

        $newId = (int) $tgt->query("SELECT listingid FROM owned WHERE dbtable = 'moon'")->fetchColumn();
        self::assertNotSame(1, $newId);
        self::assertSame(['1' => $newId], self::links($tgt), 'old pages with $listing = 1 find the new ID, not the stranger');
        self::assertContains(
            'Listing #1 (http://a.test/moon): ID already in use in target — auto-assigned a new ID. '
                . 'Luster saves its Enthusiast number with it, so its old pages still find it.',
            $this->row($result, 'Owned listings')['warnings']
        );
    }

    /** Skip and Overwrite alike: a listing matched by its address gets the link, so importing again adds them. */
    public function testAListingMatchedByItsAddressIsLinkedToThatListing(): void
    {
        foreach (['skip', 'overwrite'] as $strategy) {
            $src = $this->sourceDb();
            $tgt = $this->targetDb();
            $this->addSourceListing($src, 1, 'src_moon', 'http://a.test/moon');
            $this->addTargetListing($tgt, 9, 'nine', 'http://a.test/moon');

            $this->runImport($src, $tgt, self::LISTINGS + ['conflict_strategy' => $strategy]);

            self::assertSame(['1' => 9], self::links($tgt), $strategy);
        }
    }

    /** An import from before the links: running it again with Skip adds them, and a third run changes nothing. */
    public function testImportingAgainAddsTheLinksAndThenLeavesThemAlone(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon');
        $this->addTargetListing($tgt, 1, 'stranger', 'http://a.test/stranger');
        $this->runImport($src, $tgt, self::LISTINGS);
        $newId = (int) $tgt->query("SELECT listingid FROM owned WHERE dbtable = 'moon'")->fetchColumn();
        $tgt->exec('DELETE FROM lstr_listing_external_refs');

        $this->runImport($src, $tgt, self::LISTINGS);
        self::assertSame(['1' => $newId], self::links($tgt));

        $tgt->statements = [];
        $result = $this->runImport($src, $tgt, self::LISTINGS);
        self::assertSame(['1' => $newId], self::links($tgt));
        self::assertSame([], $tgt->statementsMatching('/^(INSERT INTO|UPDATE) lstr_listing_external_refs/'), 'nothing to write');
        self::assertStringNotContainsString('Luster saved the Enthusiast numbers', implode(' ', $this->row($result, 'Owned listings')['warnings']));
    }

    /**
     * C20, round 1: another Enthusiast install numbers its listings from 1 too, so a
     * number an earlier import saved for another listing is two listings now. It never
     * moves, which would send the first install's working pages to this one: both
     * install's pages show an error and need $luster_listing_id. It stays that way.
     */
    public function testANumberAnEarlierImportSavedForAnotherListingBecomesTwoListings(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'src_moon', 'http://a.test/moon');
        $this->addTargetListing($tgt, 9, 'nine', 'http://a.test/moon');
        $this->addTargetListing($tgt, 20, 'twenty', 'http://b.test/other');
        $tgt->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (20, 'enthusiast', '1'), (20, 'enthusiast', '5')");

        $result = $this->runImport($src, $tgt, self::LISTINGS);

        self::assertSame(['1' => 'two-listings', '5' => 20], self::links($tgt), "#1 is two listings; #5, which this source doesn't have, stays");
        self::assertStringContainsString(
            'Enthusiast listing #1 is "Listing src_moon" (#9) here, and an earlier import saved it for listing #20. '
                . "Another Enthusiast install numbers its listings from 1 too, so Luster can't tell which one an old page with \$listing = 1 means: "
                . 'those pages show an error until you set $luster_listing_id on them.',
            implode("\n", $this->row($result, 'Owned listings')['warnings'])
        );

        $this->runImport($src, $tgt, self::LISTINGS);
        self::assertSame(['1' => 'two-listings', '5' => 20], self::links($tgt), 'importing again keeps it that way');
    }

    /**
     * C20, round 1: a listing the import didn't import gets a mark, so its old page gets
     * an error instead of the unrelated listing that has its number as an ID. Importing
     * it later swaps the mark for its link; a number with a link keeps it.
     */
    public function testAListingThatIsntImportedIsMarkedUntilItIs(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        // #1's member table belongs to another listing, so it's refused; Luster's own #1 is unrelated.
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/new');
        $this->addSourceListing($src, 2, 'sun', 'http://a.test/sun');
        $this->addTargetListing($tgt, 5, 'moon', 'http://a.test/old');
        $this->addTargetListing($tgt, 1, 'stranger', 'http://a.test/stranger');

        $result = $this->runImport($src, $tgt, self::LISTINGS);

        self::assertNotNull($this->row($result, 'Listings not imported'));
        self::assertSame('not-imported', self::links($tgt)['1']);
        self::assertIsInt(self::links($tgt)['2']);

        // Once it can come over (its table renamed in the source), its link replaces the mark.
        $src->exec("UPDATE owned SET dbtable = 'moon_new' WHERE listingid = 1");
        $src->exec('ALTER TABLE moon RENAME TO moon_new');
        $this->runImport($src, $tgt, self::LISTINGS);
        $moon = (int) $tgt->query("SELECT listingid FROM owned WHERE url = 'http://a.test/new'")->fetchColumn();
        self::assertGreaterThan(0, $moon);
        self::assertSame($moon, self::links($tgt)['1']);

        // A number with a link keeps it when a later run doesn't import it (no address
        // now, so it can't be matched).
        $src->exec("UPDATE owned SET url = '' WHERE listingid = 1");
        $result = $this->runImport($src, $tgt, self::LISTINGS);
        self::assertStringContainsString("wasn't imported: it has no web address", implode("\n", $this->row($result, 'Listings not imported')['errors'] ?? []));
        self::assertSame($moon, self::links($tgt)['1']);
    }

    /** One transaction: a save that fails part way takes back what it had saved, and keeps what was there. */
    public function testAFailedSaveChangesNothingAndSaysSo(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'sun', 'http://a.test/sun');
        $this->addSourceListing($src, 2, 'src_moon', 'http://a.test/moon');
        $this->addTargetListing($tgt, 9, 'nine', 'http://a.test/moon');
        $this->addTargetListing($tgt, 20, 'twenty', 'http://b.test/other');
        $tgt->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (20, 'enthusiast', '2')");
        // #1's link is a new row; #2 becomes two listings, and that UPDATE fails.
        $tgt->failOn = '/^UPDATE lstr_listing_external_refs/';

        $result = $this->runImport($src, $tgt, self::LISTINGS);

        self::assertSame(['2' => 20], self::links($tgt), "#1's new link was taken back and #2's old one kept");
        self::assertNotFalse($tgt->query("SELECT listingid FROM owned WHERE dbtable = 'sun'")->fetchColumn(), 'the listing itself is saved');
        $errors = implode("\n", $this->row($result, 'Owned listings')['errors']);
        self::assertStringContainsString("Luster couldn't save the listings' Enthusiast numbers: ", $errors);
        self::assertStringContainsString(
            "Nothing changed: numbers an earlier import saved still work, and the others go by the listing's ID until you import again.",
            $errors
        );
    }

    public function testMembersOnlySavesNoLinks(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'src_moon', 'http://a.test/moon');
        $this->addTargetListing($tgt, 9, 'nine', 'http://a.test/moon');

        $this->runImport($src, $tgt, ['import_members' => '1']);

        self::assertSame([], self::links($tgt));
    }

    /** A Luster sharing Enthusiast's database: the same rows, so each number is its own ID. */
    public function testASharedRegistryLinksEachNumberToItsOwnRow(): void
    {
        $db = $this->sharedDb();
        $this->addSourceListing($db, 4, 'moon', 'http://a.test/moon');

        $this->runImport($db, $db, self::LISTINGS);

        self::assertSame(['4' => 4], self::links($db));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Enthusiast number => its Luster listing, or the mark of one that isn't a
     * Luster listing ('not-imported', 'two-listings'), by number.
     *
     * @return array<string, int|string>
     */
    private static function links(PDO $pdo): array
    {
        $links = [];
        foreach ($pdo->query("SELECT external_id, listing_id, external_slug_or_url FROM lstr_listing_external_refs WHERE source = 'enthusiast' ORDER BY external_id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['listing_id'];
            $links[(string) $row['external_id']] = $id > 0 ? $id : (string) $row['external_slug_or_url'];
        }

        return $links;
    }
}
