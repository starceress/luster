<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\ImportOptions;
use Luster\Import\ListingAdminImportSource;
use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/listing-admin/ wrappers from a stand-in host page
 * (RunsCompatBridgePages) and checks which listing each include gets.
 *
 * Real Listing Admin pages name their listing with $fKey ($fKey = 1; before
 * require(STPATH . "show-join.php"), 0 for the collective). $listid and
 * $listing_id are older names Luster's guide used; the first of the three
 * that's set decides.
 *
 * A listing chosen by hand ($luster_fanlisting_id, then $luster_listing_id)
 * must always beat the links the Listing Admin import saves. Otherwise a page
 * that was set up by hand could start showing a different listing once those
 * links exist.
 *
 * The collective files and the ones with work of their own (KIM, real-stats,
 * random, the news page's collective case) are in ListingAdminCollectiveFilesTest.
 *
 * The links for Listing Admin listing 7:
 *   shared 'listing-admin'           → Luster listing 12
 *   'listing-admin:second-site'      → Luster listing 40
 */
final class ListingAdminBridgeFileTest extends TestCase
{
    use RunsCompatBridgePages;

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([[12, 'listing-admin', '7'], [40, 'listing-admin:second-site', '7']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testAutoDetectsFromSharedLink(): void
    {
        self::assertSame(12, $this->joinGets(['$listid = 7;']));
    }

    public function testManualListingIdBeatsSharedLink(): void
    {
        self::assertSame(30, $this->joinGets(['$listid = 7;', '$luster_listing_id = 30;']));
    }

    public function testManualListingIdBeatsKeyedLink(): void
    {
        self::assertSame(30, $this->joinGets(['$listid = 7;', '$luster_listing_id = 30;'], 'second-site'));
    }

    public function testSourceIdUsesThatInstallsLink(): void
    {
        self::assertSame(40, $this->joinGets(['$listid = 7;'], 'second-site'));
    }

    public function testSourceIdWithoutItsOwnLinkNeverFallsBackToTheSharedOne(): void
    {
        $out = $this->page(['$fKey = 7;', $this->inc('join')], 'third-site');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: Listing Admin listing 7 has no link in Luster for Source ID third-site.');
    }

    public function testManualListingIdStillWorksWhenSourceIdHasNoLink(): void
    {
        self::assertSame(30, $this->joinGets(['$listid = 7;', '$luster_listing_id = 30;'], 'third-site'));
    }

    public function testFanlistingIdSetByThePageBeatsEverything(): void
    {
        self::assertSame(55, $this->joinGets(['$listid = 7;', '$luster_listing_id = 30;', '$luster_fanlisting_id = 55;']));
    }

    public function testAZeroSetByHandIsIgnoredAndANegativeOneIsAnError(): void
    {
        self::assertSame(12, $this->joinGets(['$fKey = 7;', '$luster_listing_id = 0;']));

        $out = $this->page(['$fKey = 7;', '$luster_listing_id = -3;', $this->inc('join')]);
        self::assertSame([], $this->drawn($out), 'A bad hand-picked number never falls through to $fKey');
        $this->assertError($out, "\$luster_listing_id isn't a whole number (-3).");
    }

    public function testANumberWithNoLinkIsAnError(): void
    {
        $out = $this->page(['$listid = 8;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: Listing Admin listing 8 has no link in Luster. Run the Listing Admin import');
    }

    public function testFKeyAloneFindsTheListing(): void
    {
        self::assertSame(12, $this->joinGets(['$fKey = 7;']));
        self::assertSame(12, $this->joinGets(["\$fKey = '7';"]));
        self::assertSame(40, $this->joinGets(['$fKey = 7;'], 'second-site'));
    }

    public function testFKeyBeatsTheOlderNames(): void
    {
        // Listing Admin listing 8 has no link, so either older name winning would be an error.
        self::assertSame(12, $this->joinGets(['$listid = 8;', '$fKey = 7;', '$listing_id = 8;']));
    }

    public function testListingIdStillWorksWhenNothingElseIsSet(): void
    {
        self::assertSame(12, $this->joinGets(['$listing_id = 7;']));
    }

    public function testFKeyZeroIsTheCollectiveAndAnUnrelatedListingIdCantPickAListing(): void
    {
        foreach (['$fKey = 0;', "\$fKey = '0';"] as $fKey) {
            $out = $this->page([$fKey, '$listing_id = 7;', $this->inc('codes'), $this->inc('codes-form'), $this->inc('join')]);

            self::assertSame([['codes', 0], ['codes-submit', 0]], $this->drawn($out), "{$fKey} on Codes is the collective's codes");
            $this->assertError($out, 'this include shows one listing, and the page names none (0 means the collective). Set $fKey or $luster_listing_id');
        }
    }

    public function testListingsPickedByHandBeatFKey(): void
    {
        self::assertSame(30, $this->joinGets(['$fKey = 7;', '$luster_listing_id = 30;']));
        self::assertSame(55, $this->joinGets(['$fKey = 7;', '$luster_fanlisting_id = 55;']));
    }

    /**
     * Only a whole number names a listing. Casting would turn '7abc' into
     * listing 7 and show it on a page that never asked for it.
     */
    public function testFKeyThatIsntAWholeNumberIsAnError(): void
    {
        foreach (["'7abc'", "'7.0'", "' 7'", "''", '-7', '[7]', '7.0', 'true'] as $value) {
            $out = $this->page(["\$fKey = {$value};", $this->inc('join')]);
            self::assertSame([], $this->drawn($out), "\$fKey = {$value} drew something");
            $this->assertError($out, "\$fKey isn't a whole number");
        }
    }

    public function testASourceIdThatIsntValidIsAnError(): void
    {
        $out = $this->page(['$fKey = 7;', $this->inc('join')], 'Second Site');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "LUSTER_LA_SOURCE in luster-bridge.php isn't a valid Source ID.");
    }

    public function testAFailedReadIsAnErrorNotTheCollective(): void
    {
        $out = $this->page(['$fKey = 7;', $this->inc('codes')], null, ["define('TEST_BROKEN_DB', true);"]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "Luster couldn't read its listing links, so it can't tell which listing Listing Admin listing 7 is.");
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    public function testTwoIncludesOnOnePageEachShowTheirOwnListing(): void
    {
        $out = $this->page([
            '$fKey = 7;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            '$fKey = 8;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            '$fKey = 0;', $this->inc('codes'),
        ]);

        self::assertSame([['stats', 12], ['codes', 0]], $this->drawn($out));
        self::assertStringContainsString("TITLE=[Listing 12]\n", $out);
        self::assertStringContainsString("TITLE=[]\n", $out, "Listing 8 wasn't found, so listing 12's title can't stay");
    }

    /**
     * Every file on one page that sets $fKey = 7. The KIM files, random, the two
     * collective stats files and the lists never read it; real-stats and
     * kim-stats draw no embed; lyrics and quotes only leave a comment.
     */
    public function testEveryFileDrawsItsOwnEmbed(): void
    {
        // Each include on a line of its own: kim-stats' line has no line break after it.
        $out = $this->page(array_merge(['$fKey = 7;'], array_map(
            fn(string $file): string => $this->inc($file) . ' echo "\n";',
            ['join', 'members', 'update', 'delete', 'reset', 'stats', 'real-stats', 'c-stats', 'affiliates', 'form', 'codes',
                'codes-form', 'donate', 'updates', 'random', 'kim-join', 'kim-update', 'kim-reset', 'kim-members',
                'kim-stats', 'owned', 'joined', 'wishlist', 'lyrics', 'quotes'],
        )));

        self::assertSame([
            ['join', 12], ['members', 12], ['update', 12], ['update', 12], ['reset', 12], ['stats', 12],
            ['collective-stats', null], ['affiliates', 12], ['affiliates', 12], ['contact', 12], ['affiliate-apply', 12],
            ['codes', 12], ['codes-submit', 12], ['codes', 12], ['newsfeed', 12],
            ['latest-joined-listing', null], ['kim-signup', null], ['kim-update', null], ['kim-reset', null], ['kim-list', 0],
            ['owned', null], ['joined', null], ['wishlist', null],
        ], $this->drawn($out), $out);
        self::assertSame(0, $this->seen($out, 'kim-list')['luster_kim_subject_id'], 'KIM members never reads $fKey');
        self::assertStringContainsString('<p class="fl-kim-stats">3 approved sign-ups</p>', $out);
        self::assertStringContainsString("<!-- Luster compat: show-lyrics.php is part of Listing Admin's Lyrics add-on", $out);
        self::assertStringContainsString("<!-- Luster compat: show-quotes.php is part of Listing Admin's Quotes add-on", $out);
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
    }

    public function testDonateDrawsTheCodesWithTheDonationFormAndZeroIsTheCollective(): void
    {
        $out = $this->page(['$fKey = 7;', $this->inc('donate'), '$fKey = 0;', $this->inc('donate')]);

        self::assertSame([['codes', 12], ['codes', 0]], $this->drawn($out));
        self::assertTrue($this->seen($out, 'codes')['luster_append_submit']);
    }

    public function testSourceIdFromBeforeProtocolRelativeAddressesWereFixedStillWorksAfterARerun(): void
    {
        // 1.0.0-3's key for an LA install at //Example.COM/fan/admin with no table prefix
        // (git show e3da9ea:src/Import/ListingAdminSourceKey.php). Today's key for that
        // address is different, so this is what a bridge page set up back then still uses.
        $oldKey = '34d05aee870f';

        $tgt = new PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $tgt->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tgt->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $tgt->exec("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '',
            slug TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom')");
        // The harness's own settings table (description and picture) has fewer columns than the import writes.
        $tgt->exec('DROP TABLE lstr_fanlisting_settings');
        $tgt->exec("CREATE TABLE lstr_fanlisting_settings (
            fanlisting_id INTEGER PRIMARY KEY, members_per_page INTEGER NOT NULL DEFAULT 25, queue_updates INTEGER NOT NULL DEFAULT 0,
            members_template TEXT NULL, stats_template TEXT NULL, affiliates_section_template TEXT NULL, description TEXT NULL,
            form_url_join TEXT NOT NULL DEFAULT '', form_url_update TEXT NOT NULL DEFAULT '', form_url_reset TEXT NOT NULL DEFAULT '',
            image TEXT NULL, last_updated DATE NULL
        )");

        // LA listing 8, as that earlier import left it.
        $tgt->exec("INSERT INTO owned (dbtable, title, subject, url) VALUES ('a', 'A', 'A', 'http://a.example.com')");
        $idA = (int) $tgt->lastInsertId();
        $tgt->prepare("INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, 'listing-admin', '8'), (?, ?, '8')")
            ->execute([$idA, $idA, 'listing-admin:' . $oldKey]);

        $src = new PDO('sqlite::memory:');
        $src->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $src->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $src->exec("CREATE TABLE main (
            id INTEGER PRIMARY KEY, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', category TEXT NOT NULL DEFAULT '', since TEXT NULL, updated TEXT NULL,
            fave_fields TEXT NOT NULL DEFAULT '', trouble INTEGER NOT NULL DEFAULT 0, upcoming INTEGER NOT NULL DEFAULT 0,
            image TEXT NOT NULL DEFAULT ''
        )");
        $src->exec("CREATE TABLE categories (catid INTEGER PRIMARY KEY, catname TEXT NOT NULL DEFAULT '', parent INTEGER NOT NULL DEFAULT 0)");
        $src->exec("CREATE TABLE options (name TEXT PRIMARY KEY, text TEXT NOT NULL DEFAULT '')");
        $src->exec("INSERT INTO options (name, text) VALUES ('adm_http', '//Example.COM/fan/admin')");
        // Listing 9 is new, so its link is made by this run.
        $src->exec("INSERT INTO main (id, title, subject, url) VALUES (8, 'A', 'A', 'http://a.example.com'), (9, 'B', 'B', 'http://b.example.com')");

        (new ListingAdminImportSource())->run($src, $tgt, ImportOptions::fromPost([
            'source'            => 'listing-admin',
            'conflict_strategy' => 'skip',
            'import_listings'   => '1',
        ]));
        $idB = (int) $tgt->query("SELECT listingid FROM owned WHERE url = 'http://b.example.com'")->fetchColumn();
        $tgt = null;

        self::assertSame($idA, $this->joinGets(['$fKey = 8;'], $oldKey));
        self::assertSame($idB, $this->joinGets(['$fKey = 9;'], $oldKey));
        self::assertNotSame(0, $idB);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('listing-admin', $file);
    }

    /**
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, ?string $laSource = null, array $before = []): string
    {
        return $this->bridgePage($lines, $laSource !== null ? ['LUSTER_LA_SOURCE' => $laSource] : [], $before);
    }

    /**
     * The listing show-join.php hands the join embed after $lines run.
     *
     * @param list<string> $lines
     */
    private function joinGets(array $lines, ?string $laSource = null): int
    {
        $out   = $this->page(array_merge($lines, [$this->inc('join')]), $laSource);
        $drawn = $this->drawn($out);

        self::assertCount(1, $drawn, "The join form didn't draw:\n{$out}");
        self::assertSame('join', $drawn[0][0]);

        return (int) $drawn[0][1];
    }
}
