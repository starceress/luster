<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * Unit 6-8b: Listing Admin, Enthusiast and CodeSort pages whose listings went to
 * Fanatically and then to Luster. Their bridge's "moved through Fanatically"
 * setting (LUSTER_LA_VIA_FANATICALLY, LUSTER_ENTH_VIA_FANATICALLY,
 * LUSTER_CS_VIA_FANATICALLY) holds that Fanatically site's Source ID, and the
 * page's number is looked up the way Fanatically's own files for those pages
 * did: the old number Fanatically kept (the origin links), then Fanatically's
 * own listing number, never Luster's own imports' links and never as a Luster
 * listing's ID. Runs the real wrappers (RunsCompatBridgePages).
 *
 * The links (owned has listings 10, 12, 13 and 14):
 *   'listing-admin' #7 -> 12, 'codesort' #7 -> 13      (Luster's own imports)
 *   site-a: 'fn-la' #7 -> 14, 'fn-enth' #7 -> 10       (old numbers Fanatically kept)
 *           'fn-enth' #10 -> 12
 *           'fn-la' #3 -> 12 and 'fn-enth' #3 -> 12   (both lead to one listing)
 *           'fanatically' #7 -> 10, #9 -> 13          (Fanatically's own numbers)
 *   site-b: 'fn-la' #8 -> 12, 'fanatically' #8 -> 12
 */
final class ViaFanaticallyBridgeFileTest extends TestCase
{
    use RunsCompatBridgePages;

    private const SETTINGS = [
        'listing-admin' => 'LUSTER_LA_VIA_FANATICALLY',
        'enthusiast'    => 'LUSTER_ENTH_VIA_FANATICALLY',
        'codesort'      => 'LUSTER_CS_VIA_FANATICALLY',
    ];

    /** The own variable each set's pages use, and the file that draws one listing's codes. */
    private const PAGES = [
        'listing-admin' => ['fKey', 'codes'],
        'enthusiast'    => ['listing', 'codes'],
        'codesort'      => ['listing', 'codes'],
    ];

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([
            [12, 'listing-admin', '7'],
            [13, 'codesort', '7'],
            [14, 'fn-la:site-a', '7'],
            [10, 'fn-enth:site-a', '7'],
            [12, 'fn-enth:site-a', '10'],
            [12, 'fn-la:site-a', '3'],
            [12, 'fn-enth:site-a', '3'],
            [10, 'fanatically:site-a', '7'],
            [13, 'fanatically:site-a', '9'],
            [12, 'fn-la:site-b', '8'],
            [12, 'fanatically:site-b', '8'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testBlankKeepsEachBridgesOwnLookup(): void
    {
        self::assertSame(12, $this->codesGet('listing-admin', 7, ''), "the Listing Admin import's link");
        self::assertSame(13, $this->codesGet('codesort', 7, ''), "the CodeSort import's link");
        self::assertSame(10, $this->codesGet('enthusiast', 10, ''), "an Enthusiast number is Luster's own ID in place");
        self::assertSame(12, $this->codesGet('listing-admin', 7, null), 'a bridge from before the setting');
    }

    public function testEachSetReadsTheOldNumberFanaticallyKept(): void
    {
        self::assertSame(14, $this->codesGet('listing-admin', 7, 'site-a'), "Listing Admin #7, not the Listing Admin import's 12 or Fanatically's own #7 (10)");
        self::assertSame(10, $this->codesGet('enthusiast', 7, 'site-a'));
        self::assertSame(12, $this->codesGet('enthusiast', 10, 'site-a'));
    }

    /** The plan's R3 case: the same $listing = 10 means Luster listing 10 in place, and Enthusiast listing 10 when chained. */
    public function testInPlaceAndChainedEnthusiastPagesWithTheSameNumber(): void
    {
        self::assertSame(10, $this->codesGet('enthusiast', 10, ''));
        self::assertSame(12, $this->codesGet('enthusiast', 10, 'site-a'));
    }

    /** Luster listing 12 is there, but a chained page's 12 is Enthusiast's (or Fanatically's) number, and neither has it. */
    public function testAChainedNumberIsNeverReadAsALusterId(): void
    {
        foreach (array_keys(self::SETTINGS) as $set) {
            $out = $this->codesPage($set, 12, 'site-a');

            self::assertSame([], $this->drawn($out), "{$set} never shows Luster listing 12");
            $this->assertError($out, 'listing not found: ' . self::scriptName($set) . ' listing 12 has no link in Luster through Fanatically site site-a, '
                . 'as an old number Fanatically kept or as a Fanatically listing. Run the Fanatically import, or pick the listing with $luster_listing_id.');
        }
    }

    public function testFanaticallysOwnNumberOnlyWhenTheresNoOldNumberAtAll(): void
    {
        foreach (array_keys(self::SETTINGS) as $set) {
            self::assertSame(13, $this->codesGet($set, 9, 'site-a'), "{$set} #9 has no old number, so it's Fanatically's #9");
        }
        // #7 has old numbers, so Fanatically's own #7 (10) never counts on a Listing Admin page.
        self::assertSame(14, $this->codesGet('listing-admin', 7, 'site-a'));
    }

    /** C4: a CodeSort page's number can be Listing Admin's or Enthusiast's. One listing is the answer, even through both. */
    public function testCodeSortReadsBothScriptsAndNeedsOneListing(): void
    {
        self::assertSame(12, $this->codesGet('codesort', 3, 'site-a'), 'both lead to listing 12');
        self::assertSame(12, $this->codesGet('codesort', 10, 'site-a'), 'only Enthusiast has #10');

        $out = $this->codesPage('codesort', 7, 'site-a');
        self::assertSame([], $this->drawn($out), "#7 is two listings (14 and 10), and Fanatically's own #7 doesn't settle it");
        $this->assertError($out, 'CodeSort listing 7 leads to more than one listing through Fanatically site site-a '
            . '(Listing Admin listing 7 and Enthusiast listing 7 are different listings). Pick the listing with $luster_listing_id.');
    }

    public function testOnlyThatSitesLinksCount(): void
    {
        self::assertSame(12, $this->codesGet('listing-admin', 8, 'site-b'));

        $out = $this->codesPage('listing-admin', 8, 'site-a');
        self::assertSame([], $this->drawn($out), "site-b's #8 never shows on site-a's pages");
        $this->assertError($out, 'listing not found: Listing Admin listing 8 has no link in Luster through Fanatically site site-a');
    }

    public function testAKeyWithNoLinksFindsNothing(): void
    {
        foreach (array_keys(self::SETTINGS) as $set) {
            $out = $this->codesPage($set, 7, 'site-z');

            self::assertSame([], $this->drawn($out), "{$set} falls back to nothing else");
            $this->assertError($out, 'listing not found: ' . self::scriptName($set) . ' listing 7 has no link in Luster through Fanatically site site-z');
        }
    }

    public function testASettingThatIsntASourceIdIsAnError(): void
    {
        foreach (self::SETTINGS as $set => $setting) {
            foreach (['Site A', 'site_a', str_repeat('a', 37)] as $bad) {
                $out = $this->codesPage($set, 7, $bad);

                self::assertSame([], $this->drawn($out), "{$set} with '{$bad}'");
                $this->assertError($out, "{$setting} in luster-bridge.php isn't a valid Source ID.");
            }
        }
    }

    public function testListingAdminsOwnSourceSettingCantBeSetToo(): void
    {
        $out = $this->bridgePage(['$fKey = 7;', $this->bridgeInclude('listing-admin', 'codes')], [
            'LUSTER_LA_SOURCE' => 'second-site', 'LUSTER_LA_VIA_FANATICALLY' => 'site-a',
        ]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'LUSTER_LA_SOURCE and LUSTER_LA_VIA_FANATICALLY are both set in luster-bridge.php. '
            . "Pages that went through Fanatically don't use the Listing Admin import's links, so leave LUSTER_LA_SOURCE blank.");
    }

    public function testAListingPickedByHandAndAnExplicitZeroWorkAsAlways(): void
    {
        foreach (array_keys(self::SETTINGS) as $set) {
            [$variable, $file] = self::PAGES[$set];
            $out = $this->bridgePage(['$' . $variable . ' = 7;', '$luster_listing_id = 30;', $this->bridgeInclude($set, $file)], [self::SETTINGS[$set] => 'site-a']);
            self::assertSame([['codes', 30]], $this->drawn($out), "{$set}: picked by hand");
        }

        $out = $this->bridgePage(['$fKey = 0;', $this->bridgeInclude('listing-admin', 'codes')], ['LUSTER_LA_VIA_FANATICALLY' => 'site-a']);
        self::assertSame([['codes', 0]], $this->drawn($out), "Listing Admin's 0 is still the collective's codes");
    }

    /** A member table name is a Luster table, not an old number, so it's read the same either way. */
    public function testAnEnthusiastMemberTableNameIsReadAsAlways(): void
    {
        $out = $this->bridgePage(["\$listing = 'huntrix';", $this->bridgeInclude('enthusiast', 'codes')], ['LUSTER_ENTH_VIA_FANATICALLY' => 'site-a']);

        self::assertSame([['codes', 10]], $this->drawn($out));
    }

    /** Listing Admin's KIM links (?sort=<Listing Admin number>) go the same way. */
    public function testListingAdminsKimSortLinkReadsTheOldNumberFanaticallyKept(): void
    {
        $out = $this->bridgePage(["\$_GET['sort'] = '7';", $this->bridgeInclude('listing-admin', 'kim-members')], ['LUSTER_LA_VIA_FANATICALLY' => 'site-a']);

        self::assertSame([['kim-list', 14]], $this->drawn($out), $out);
        self::assertSame(14, $this->seen($out, 'kim-list')['luster_kim_subject_id']);
    }

    public function testAFailedReadIsAnError(): void
    {
        foreach (array_keys(self::SETTINGS) as $set) {
            [$variable, $file] = self::PAGES[$set];
            $out = $this->bridgePage(['$' . $variable . ' = 7;', $this->bridgeInclude($set, $file)], [self::SETTINGS[$set] => 'site-a'], ["define('TEST_BROKEN_DB', true);"]);

            self::assertSame([], $this->drawn($out), "{$set} never falls back");
            $this->assertError($out, "Luster couldn't read its listing links, so it can't tell which listing " . self::scriptName($set) . ' listing 7 is.');
        }
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    public function testTwoIncludesOnOnePageEachFindTheirOwn(): void
    {
        $out = $this->bridgePage([
            '$fKey = 7;', $this->bridgeInclude('listing-admin', 'codes'),
            '$fKey = 9;', $this->bridgeInclude('listing-admin', 'codes'),
        ], ['LUSTER_LA_VIA_FANATICALLY' => 'site-a']);

        self::assertSame([['codes', 14], ['codes', 13]], $this->drawn($out));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private static function scriptName(string $set): string
    {
        return ['listing-admin' => 'Listing Admin', 'enthusiast' => 'Enthusiast', 'codesort' => 'CodeSort'][$set];
    }

    /** A page of $set whose own variable is $number, with its setting at $key (null: not defined at all). */
    private function codesPage(string $set, int $number, ?string $key): string
    {
        [$variable, $file] = self::PAGES[$set];

        return $this->bridgePage(['$' . $variable . ' = ' . $number . ';', $this->bridgeInclude($set, $file)], $key !== null ? [self::SETTINGS[$set] => $key] : []);
    }

    /** The listing that page's codes include draws. */
    private function codesGet(string $set, int $number, ?string $key): int
    {
        $out   = $this->codesPage($set, $number, $key);
        $drawn = $this->drawn($out);

        self::assertCount(1, $drawn, "The codes didn't draw:\n{$out}");
        self::assertSame('codes', $drawn[0][0]);

        return (int) $drawn[0][1];
    }
}
