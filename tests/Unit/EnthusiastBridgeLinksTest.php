<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * C20: the Enthusiast bridge reads the number the Enthusiast import saved with each
 * listing first (CompatBridge::lookUpEnthusiast()), so an old page's
 * $listing = <number> finds a listing that got a new ID, and a Luster ID that the
 * import saved under another Enthusiast number is never taken for this one. With
 * no link, the number is the listing's ID, as before. Runs the real wrappers.
 *
 * The links (owned has listings 10, 12, 13 and 14):
 *   'enthusiast' #5 -> 12   (5 isn't a Luster ID: it got a new one)
 *   'enthusiast' #7 -> 13
 *   'enthusiast' #13 -> 14  (Luster has its own 13, but the link wins)
 *   'codesort' #10 -> 14    (another import's: never read here)
 *   'enthusiast' #14: not imported (Luster's own 14 is another listing)
 *   'enthusiast' #99: two listings, from two imports
 */
final class EnthusiastBridgeLinksTest extends TestCase
{
    use RunsCompatBridgePages;

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([[12, 'enthusiast', '5'], [13, 'enthusiast', '7'], [14, 'enthusiast', '13'], [14, 'codesort', '10']]);
        $db = new \PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->exec("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id, external_slug_or_url)
                   VALUES (0, 'enthusiast', '14', 'not-imported'), (0, 'enthusiast', '99', 'two-listings')");
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testTheSavedNumberFindsItsListing(): void
    {
        self::assertSame(12, $this->joinGets('$listing = 5;'), 'a listing that got a new ID');
        self::assertSame(13, $this->joinGets("\$listing = '7';"));
        self::assertSame(14, $this->joinGets('$listing = 13;'), "the link beats Luster's own listing 13");
    }

    public function testWithNoLinkTheNumberIsTheListingsIdAsBefore(): void
    {
        self::assertSame(10, $this->joinGets('$listing = 10;'), "another import's link for 10 doesn't count");

        $out = $this->page(['$listing = 11;', $this->inc('join')]);
        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: there is no listing 11 in Luster.');
    }

    /** Luster's listing 12 is Enthusiast listing 5, so an old page's 12 means a different listing. */
    public function testALusterIdSavedUnderAnotherNumberIsNeverTakenForThisOne(): void
    {
        $out = $this->page(['$listing = 12;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "listing not found: Enthusiast listing 12 has no link in Luster, and Luster's listing 12 is Enthusiast listing 5, "
            . 'a different one. Run the Enthusiast import again, or pick the listing with $luster_listing_id.');
    }

    /** C20, round 1: a listing the import didn't import never falls to the unrelated Luster listing with its number. */
    public function testANumberThatWasntImportedIsAnErrorNotLusterListingWithThatId(): void
    {
        $out = $this->page(['$listing = 14;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out), "Luster's own listing 14 is a different one");
        $this->assertError($out, "listing not found: Enthusiast listing 14 wasn't imported into Luster (the Enthusiast import's results say why). "
            . 'Import it, or pick the listing with $luster_listing_id.');
    }

    /** C20, round 1: a number two imports' listings both have is neither one's. */
    public function testANumberThatIsTwoListingsIsAnError(): void
    {
        $out = $this->page(['$listing = 99;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "Enthusiast listing 99 is two different listings in Luster, from two imports, so Luster can't tell "
            . 'which one this page shows. Pick the listing with $luster_listing_id.');
        self::assertSame(30, $this->joinGets("\$listing = 99;\n\$luster_listing_id = 30;"), 'picked by hand still works');
    }

    public function testAMemberTableNameAndAListingPickedByHandWorkAsAlways(): void
    {
        self::assertSame(10, $this->joinGets("\$listing = 'huntrix';"));
        self::assertSame(30, $this->joinGets("\$listing = 5;\n\$luster_listing_id = 30;"));
    }

    /** A bridge set up for pages that went through Fanatically never reads these links. */
    public function testTheMovedThroughFanaticallyModeIgnoresThem(): void
    {
        $out = $this->bridgePage(['$listing = 5;', $this->inc('join')], ['LUSTER_ENTH_VIA_FANATICALLY' => 'site-a']);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: Enthusiast listing 5 has no link in Luster through Fanatically site site-a');
    }

    public function testAFailedReadIsAnError(): void
    {
        $out = $this->page(['$listing = 5;', $this->inc('join')], ["define('TEST_BROKEN_DB', true);"]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "Luster couldn't read its listing links, so it can't tell which listing Enthusiast listing 5 is.");
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    public function testTwoIncludesOnOnePageEachFindTheirOwn(): void
    {
        $out = $this->page(['$listing = 5;', $this->inc('join'), '$listing = 10;', $this->inc('join')]);

        self::assertSame([['join', 12], ['join', 10]], $this->drawn($out));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('enthusiast', $file);
    }

    /**
     * @param list<string> $lines
     * @param list<string> $before
     */
    private function page(array $lines, array $before = []): string
    {
        return $this->bridgePage($lines, [], $before);
    }

    private function joinGets(string $line): int
    {
        $out   = $this->page([$line, $this->inc('join')]);
        $drawn = $this->drawn($out);

        self::assertCount(1, $drawn, "The join form didn't draw:\n{$out}");

        return (int) $drawn[0][1];
    }
}
