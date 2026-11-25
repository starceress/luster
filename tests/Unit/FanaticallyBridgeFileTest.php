<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyCategorySlugs;
use Luster\Repositories\ImportRecordRepo;
use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/fanatically/ wrappers from a stand-in host page
 * and checks what each include draws (Luster\Support\CompatBridge). The host
 * page, stand-in Luster and stand-in embeds are RunsCompatBridgePages's, with
 * these Fanatically links:
 *   Fanatically listing 7: 'fanatically:site-a' → 12, 'fanatically:site-b' → 40
 *   Fanatically listing 8: 'fanatically:site-a' → 15
 * So two Fanatically sites are imported. The latest files' order itself is
 * FanaticallyLatestTest's and FanaticallyLatestEmbedTest's.
 */
final class FanaticallyBridgeFileTest extends TestCase
{
    use RunsCompatBridgePages;

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([
            [12, 'fanatically:site-a', '7'], [40, 'fanatically:site-b', '7'], [15, 'fanatically:site-a', '8'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    // -----------------------------------------------------------------------
    // Which listing
    // -----------------------------------------------------------------------

    public function testOneSitesListingIsFoundWithoutTheSetting(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', $this->inc('join')])));
    }

    /**
     * A number two imported sites share, and no setting: the page can't say which
     * site's listing it means, and says what to set where the owner reads it, not
     * in a comment. Every other lookup problem keeps the error line (the tests
     * around this one).
     */
    public function testAListingNumberTwoSitesShareSaysOnThePageToSetTheSource(): void
    {
        $out = $this->page(['$fanatically_listing_id = 7;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        self::assertStringContainsString(
            'Fanatically listing 7 belongs to more than one imported Fanatically site. '
            . "Set LUSTER_FN_SOURCE in luster-bridge.php to this site's Source ID.",
            $this->readable($out),
            "The page itself says what to set:\n{$out}",
        );
        self::assertStringContainsString('<p class="fl-errors">Fanatically listing 7 belongs', $out, "As Luster's error line");
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out, "In place of the line that only says it couldn't be shown");
        self::assertStringNotContainsString("\0", $out, 'The marker never reaches the page');
    }

    /** A file that hands values back (stats) empties them, as for any lookup that finds nothing. */
    public function testAListingNumberTwoSitesShareEmptiesTheStatsValues(): void
    {
        $out = $this->page([
            '$fanatically_listing_id = 8;', $this->inc('stats'), "echo '[FIRST=' . \$luster_listing_title . ']';",
            '$fanatically_listing_id = 7;', $this->inc('stats'), "echo '[SECOND=' . \$luster_listing_title . ']';",
        ]);

        self::assertStringContainsString('[FIRST=Listing 15]', $out, $out);
        self::assertStringContainsString('[SECOND=]', $out, 'Never the first listing\'s title again');
        self::assertStringContainsString('Fanatically listing 7 belongs to more than one imported Fanatically site.', $this->readable($out));
    }

    public function testTheSettingPicksThatSitesListing(): void
    {
        self::assertSame([['join', 12]], $this->drawn($this->page(['$fanatically_listing_id = 7;', $this->inc('join')], 'site-a')));
        self::assertSame([['join', 40]], $this->drawn($this->page(['$fanatically_listing_id = 7;', $this->inc('join')], 'site-b')));
    }

    public function testTheSettingNeverFallsBackToAnotherSite(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join')], 'site-b');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'Fanatically listing 8 has no link in Luster for Source ID site-b');
    }

    public function testAListingIdSetByHandWins(): void
    {
        self::assertSame([['join', 30]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_listing_id = 30;', $this->inc('join')])));
        self::assertSame([['join', 30]], $this->drawn($this->page(['$fanatically_listing_id = 7;', '$luster_listing_id = 30;', $this->inc('join')], 'site-a')));
        self::assertSame([['join', 55]], $this->drawn($this->page(['$luster_listing_id = 30;', '$luster_fanlisting_id = 55;', $this->inc('join')])));
    }

    public function testAZeroSetByHandIsIgnored(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_listing_id = 0;', $this->inc('join')])));
        self::assertSame([['join', 15]], $this->drawn($this->page(['$fanatically_listing_id = 8;', '$luster_fanlisting_id = 0;', $this->inc('join')])));
    }

    public function testOnlyWholeNumbersCount(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(["\$fanatically_listing_id = '8';", $this->inc('join')])));

        foreach (["'8abc'", "'8.0'", "' 8'", "''", '-8', '[8]', '8.0', 'true', "'99999999999999999999'"] as $value) {
            $out = $this->page(["\$fanatically_listing_id = {$value};", $this->inc('join')]);
            self::assertSame([], $this->drawn($out), "{$value} drew something");
            $this->assertError($out, "isn't a whole number");
        }

        $out = $this->page(['$fanatically_listing_id = 8;', "\$luster_listing_id = 'abc';", $this->inc('join')]);
        self::assertSame([], $this->drawn($out), 'A bad hand-picked number never falls through to the page variable');
        $this->assertError($out, "\$luster_listing_id isn't a whole number");
    }

    public function testAFailedReadIsAnErrorNotAFallback(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('affiliates')], null, ["define('TEST_BROKEN_DB', true);"]);

        self::assertSame([], $this->drawn($out), 'Never the collective affiliates instead');
        $this->assertError($out, "couldn't read its listing links");
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    public function testASourceIdThatIsntValidIsAnError(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join')], 'Site A');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID");
    }

    // -----------------------------------------------------------------------
    // One include at a time
    // -----------------------------------------------------------------------

    public function testTwoIncludesOnOnePageEachShowTheirOwnListing(): void
    {
        $out = $this->page([
            '$fanatically_listing_id = 7;', $this->inc('join'),
            '$fanatically_listing_id = 8;', $this->inc('join'),
        ], 'site-a');

        self::assertSame([['join', 12], ['join', 15]], $this->drawn($out));
    }

    public function testAListingPickedByHandDoesntStickToTheNextInclude(): void
    {
        $out = $this->page([
            '$luster_listing_id = 30;', $this->inc('join'),
            'unset($luster_listing_id);',
            '$fanatically_listing_id = 8;', $this->inc('members'),
            "echo isset(\$luster_fanlisting_id) ? 'LEFT-BEHIND' : 'NOTHING-LEFT';",
        ]);

        self::assertSame([['join', 30], ['members', 15]], $this->drawn($out));
        self::assertStringContainsString('NOTHING-LEFT', $out);
    }

    public function testCollectiveThenListingAndListingThenCollective(): void
    {
        $collectiveFirst = $this->page([
            '$fanatically_listing_id = 0;', $this->inc('affiliates'),
            '$fanatically_listing_id = 8;', $this->inc('affiliates'),
        ]);
        $listingFirst = $this->page([
            '$fanatically_listing_id = 8;', $this->inc('codes'),
            '$fanatically_listing_id = 0;', $this->inc('codes'),
        ]);

        self::assertSame([['affiliates', 0], ['affiliates', 15]], $this->drawn($collectiveFirst));
        self::assertSame([['codes', 15], ['codes', 0]], $this->drawn($listingFirst));
    }

    /**
     * Fanatically's includes take $listing_id too. Luster reads it only when the page
     * doesn't set $fanatically_listing_id (a host page can use the name for something
     * else), and always as a Fanatically listing number, never as a Luster ID.
     */
    public function testListingIdIsAFanaticallyNumberWhenFanaticallyListingIdIsntSet(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$listing_id = 8;', $this->inc('join')])));
        self::assertSame([['join', 15]], $this->drawn($this->page(["\$listing_id = '8';", $this->inc('join')])));
        self::assertSame([['affiliates', 15]], $this->drawn($this->page(['$listing_id = 8;', $this->inc('affiliates')])), 'Not the collective');

        // 12 is a Luster listing, but there's no Fanatically listing 12.
        $out = $this->page(['$listing_id = 12;', $this->inc('join')]);
        self::assertSame([], $this->drawn($out), 'Never read as a Luster ID');
        $this->assertError($out, 'listing not found: Fanatically listing 12 has no link in Luster.');
    }

    public function testFanaticallyListingIdBeatsListingId(): void
    {
        self::assertSame([['join', 15]], $this->drawn($this->page(['$listing_id = 7;', '$fanatically_listing_id = 8;', $this->inc('join')])));

        // A collective page sets $fanatically_listing_id = 0, so an unrelated $listing_id can't pick a listing.
        $out = $this->page(['$listing_id = 8;', '$fanatically_listing_id = 0;', $this->inc('affiliates'), $this->inc('codes')]);
        self::assertSame([['affiliates', 0], ['codes', 0]], $this->drawn($out));

        self::assertSame(
            [['join', 30]],
            $this->drawn($this->page(['$listing_id = 8;', '$fanatically_listing_id = 7;', '$luster_listing_id = 30;', $this->inc('join')])),
            'A listing picked by hand beats both',
        );
    }

    public function testAListingIdThatIsntAWholeNumberIsAnError(): void
    {
        $out = $this->page(["\$listing_id = 'eight';", $this->inc('affiliates')]);

        self::assertSame([], $this->drawn($out), "Not the collective's either");
        $this->assertError($out, "\$listing_id isn't a whole number ('eight').");
    }

    /**
     * Fanatically's owned page shows a status view from ?status= in the address, or
     * else from the page's $fanatically_status (show-fanatically-owned.php:202-205).
     * The bridge hands the same names to Luster's owned embed as $luster_status.
     */
    public function testTheOwnedPagesStatusComesFromTheAddressThenThePage(): void
    {
        $statusOf = fn(array $lines): mixed => $this->seen($this->page(array_merge($lines, [$this->inc('owned')])), 'owned')['luster_status'] ?? null;

        foreach (['pending', 'upcoming', 'closed', 'adopted_out', 'past'] as $status) {
            self::assertSame($status, $statusOf(["\$fanatically_status = '{$status}';"]), "\$fanatically_status = '{$status}'");
            self::assertSame($status, $statusOf(["\$_GET['status'] = '{$status}';"]), "?status={$status}");
        }

        self::assertNull($statusOf([]), 'Nothing set: the current listings, as before');
        self::assertSame('upcoming', $statusOf(["\$_GET['status'] = 'upcoming';", "\$fanatically_status = 'past';"]), 'The address comes first');
        self::assertNull(
            $statusOf(["\$_GET['status'] = 'current';", "\$fanatically_status = 'past';"]),
            "An address value Fanatically doesn't know shows the current listings, as it did in Fanatically",
        );
        self::assertNull($statusOf(["\$_GET['status'] = ['past'];", "\$fanatically_status = 'past';"]));
        self::assertSame(
            'past',
            $statusOf(["\$_GET['status'] = 'upcoming';", "\$_GET['cat'] = '3';", "\$fanatically_status = 'past';"]),
            "Once Luster's own ?cat= is in the address, ?status= doesn't count",
        );
        self::assertSame(
            'all',
            $statusOf(["\$_GET['status'] = 'upcoming';", "\$fanatically_status = 'past';", "\$luster_status = 'all';"]),
            "The page's own Luster setting wins",
        );
        foreach (["'current'", "'Past'", "''", "['past']", '1'] as $value) {
            self::assertNull($statusOf(["\$fanatically_status = {$value};"]), "\$fanatically_status = {$value}");
        }

        $out = $this->page(["\$fanatically_status = 'past';", "\$_GET['status'] = 'past';", $this->inc('joined')]);
        self::assertArrayNotHasKey('luster_status', $this->seen($out, 'joined'), 'Only the owned page');
    }

    /** Fanatically's extended stats are a Pro feature that Luster doesn't have, so the file only leaves a comment. */
    public function testStatsExtendedOnlyLeavesAComment(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', "echo '[A]';", $this->inc('stats-extended'), "echo '[B]';"]);

        self::assertSame([], $this->drawn($out));
        self::assertMatchesRegularExpression('/\[A\]<!-- Luster compat: show-fanatically-stats-extended\.php [^\n]*? -->\[B\]/', $out);
    }

    /**
     * Unit 6-4b: an old category link, ?fan_cat= on the owned page and ?category= on
     * the joined page (a slug, or Fanatically's category number). The owned page gets
     * Luster's own ?cat= with the category's ID while the embed draws, and the
     * address is as it was afterwards; the joined page gets the category and its
     * children as $luster_category_ids.
     */
    public function testAnOldCategoryLinkBecomesLustersOwnCat(): void
    {
        $this->addCategoryLinks();

        self::assertSame('21', $this->catSeen(["\$_GET['fan_cat'] = 'anime';"], 'owned'));
        self::assertSame('21', $this->catSeen(["\$_GET['fan_cat'] = '3';"], 'owned'));
        self::assertSame('22', $this->catSeen(["\$_GET['fan_cat'] = 'anime';"], 'owned', 'site-b'));

        // The joined page gets the category and its children as IDs, never ?cat= (which
        // there is a name: 'all' would mean every listing).
        foreach (["'anime'", "'3'"] as $value) {
            $seen = $this->seen($this->page(["\$_GET['category'] = {$value};", $this->inc('joined')], 'site-a'), 'joined');
            self::assertSame([21, 25], $seen['luster_category_ids'] ?? null, "?category={$value}");
            self::assertArrayNotHasKey('GET_cat', $seen);
        }
        $seen = $this->seen($this->page(["\$luster_category_ids = [99];", $this->inc('joined')], 'site-a'), 'joined');
        self::assertArrayNotHasKey('luster_category_ids', $seen, "The page's own never reaches the embed");
        self::assertSame('24', $this->catSeen(["\$_GET['fan_cat'] = 'books';"], 'owned', null), 'Without the setting, the one site that has it');

        $out = $this->page(["\$_GET['fan_cat'] = 'anime';", $this->inc('owned'), "echo isset(\$_GET['cat']) ? 'CAT-LEFT' : 'CAT-GONE';"], 'site-a');
        self::assertStringContainsString('CAT-GONE', $out);
    }

    /** Left alone (every listing shows, as Fanatically showed for a link it didn't know) when it can't be followed. */
    public function testAnOldCategoryLinkIsLeftAloneWhenItCantBeFollowed(): void
    {
        $this->addCategoryLinks();

        self::assertSame('5', $this->catSeen(["\$_GET['fan_cat'] = 'anime';", "\$_GET['cat'] = '5';"], 'owned'), "Luster's own ?cat= wins");
        self::assertNull($this->catSeen(["\$_GET['category'] = 'anime';"], 'owned'), "The owned page's parameter is fan_cat");
        self::assertArrayNotHasKey(
            'luster_category_ids',
            $this->seen($this->page(["\$_GET['fan_cat'] = 'anime';", $this->inc('joined')], 'site-a'), 'joined'),
            "The joined page's is category",
        );
        self::assertArrayNotHasKey(
            'luster_category_ids',
            $this->seen($this->page(["\$_GET['category'] = 'anime';", "\$_GET['cat'] = 'Books';", $this->inc('joined')], 'site-a'), 'joined'),
            "Luster's own ?cat= wins on the joined page too",
        );
        self::assertNull($this->catSeen(["\$_GET['fan_cat'] = 'nothing';"], 'owned'));
        self::assertNull($this->catSeen(["\$_GET['fan_cat'] = ['anime'];"], 'owned'));
        self::assertNull($this->catSeen(["\$_GET['fan_cat'] = 'anime';"], 'owned', null), 'Two sites, two categories, and no setting');
        self::assertNull(
            $this->catSeen(["\$_GET['fan_cat'] = 'anime';", "\$fanatically_status = 'upcoming';"], 'owned'),
            'Fanatically only filtered the current listings by category',
        );
    }

    /**
     * Unit 6-4c: Fanatically's latest owned and latest joined files ask the embeds for
     * Fanatically's own order ($luster_latest_by), from this site's imported listings
     * ($luster_fanatically_source, the setting). The page's own values never count.
     */
    public function testTheLatestFilesAskForFanaticallysOrderFromThisSite(): void
    {
        $out = $this->page([
            "\$luster_latest_by = 'opened';", "\$luster_fanatically_source = 'site-b';",
            $this->inc('latest-owned'), $this->inc('latest-joined'),
        ], 'site-a');

        foreach (['latest-listing', 'latest-joined-listing'] as $embed) {
            $seen = $this->seen($out, $embed);
            self::assertSame('fanatically', $seen['luster_latest_by'] ?? null, $embed);
            self::assertSame('site-a', $seen['luster_fanatically_source'] ?? null, $embed);
        }
        self::assertSame([['latest-listing', null], ['latest-joined-listing', null]], $this->drawn($out), 'Collective files: no listing');
    }

    /**
     * Two imported sites (this test's links) and no setting: the page can't say which
     * site it is, and says what to set where the owner reads it, not in a comment.
     */
    public function testTheLatestFilesSayOnThePageToSetTheSourceForTwoSites(): void
    {
        foreach (['latest-owned', 'latest-joined'] as $file) {
            $out = $this->page([$this->inc($file)]);

            self::assertSame([], $this->drawn($out), "{$file}: never a listing from every site");
            self::assertStringContainsString(
                'More than one Fanatically site is imported into Luster. '
                . 'Set LUSTER_FN_SOURCE in luster-bridge.php to pick which Fanatically site this page belongs to.',
                $this->readable($out),
                "{$file}: the page itself says what to set:\n{$out}",
            );
            self::assertStringContainsString('<p class="fl-errors">More than one Fanatically site', $out, "{$file}: as Luster's error line");
            self::assertStringNotContainsString(self::bridgeErrorLine(), $out, "{$file}: in place of the line that only says it couldn't be shown");
        }
    }

    public function testTheLatestFilesNeedNoSettingWithOneSite(): void
    {
        $db = new \PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->exec("DELETE FROM lstr_listing_external_refs WHERE source = 'fanatically:site-b'");
        $db = null;

        $seen = $this->seen($this->page([$this->inc('latest-owned')]), 'latest-listing');

        self::assertSame('fanatically', $seen['luster_latest_by'] ?? null);
        self::assertSame('', $seen['luster_fanatically_source'] ?? null, 'The embed finds the one site itself');
    }

    public function testTheLatestFilesStopOnASettingThatIsntASourceId(): void
    {
        $out = $this->page([$this->inc('latest-joined')], 'Site A');

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "LUSTER_FN_SOURCE in luster-bridge.php isn't a valid Source ID");
    }

    /** Listing Admin's show-random.php draws the same embed, in Luster's own order. */
    public function testOnlyFanaticallysFilesAskForItsOrder(): void
    {
        $out = $this->bridgePage(["\$show_owned = 'y';", $this->bridgeInclude('listing-admin', 'random')]);

        self::assertArrayNotHasKey('luster_latest_by', $this->seen($out, 'latest-listing'));
        self::assertArrayNotHasKey('luster_fanatically_source', $this->seen($out, 'latest-listing'));
    }

    public function testACategoryLinkThatCantBeReadShowsEveryListingAndSaysWhy(): void
    {
        // A records table without the columns the lookup reads: the read fails.
        $db = new \PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->exec('CREATE TABLE lstr_import_records (id INTEGER PRIMARY KEY)');
        $db = null;

        $out = $this->page(["\$_GET['fan_cat'] = 'anime';", $this->inc('owned')], 'site-a');

        self::assertArrayNotHasKey('GET_cat', $this->seen($out, 'owned'));
        self::assertStringContainsString("Luster couldn&#039;t read its category links, so ?fan_cat= is left out and every listing shows.", $out);
        self::assertStringContainsString('Compatibility bridge (fanatically category link)', $this->phpLog());
    }

    public function testNoNumberAtAllIsTheCollectiveOnAffiliatesAndCodes(): void
    {
        $out = $this->page([$this->inc('affiliates'), $this->inc('codes')]);

        self::assertSame([['affiliates', 0], ['codes', 0]], $this->drawn($out));
        self::assertTrue($this->seen($out, 'codes')['luster_append_submit'], 'Codes always draws the donation form after the codes');
    }

    public function testANumberWithNoLinkIsAnErrorNotTheCollective(): void
    {
        foreach (['affiliates', 'codes'] as $file) {
            $out = $this->page(['$fanatically_listing_id = 9;', $this->inc($file)]);
            self::assertSame([], $this->drawn($out), "{$file} showed the collective's for a listing it couldn't find");
            $this->assertError($out, 'listing not found: Fanatically listing 9 has no link in Luster.');
        }
    }

    public function testAListingOnlyFileWithoutAListingIsAnError(): void
    {
        foreach ([[], ['$fanatically_listing_id = 0;']] as $lines) {
            $out = $this->page(array_merge($lines, [$this->inc('join')]));
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, 'this include shows one listing, and the page names none');
        }
    }

    /**
     * The latest files look nothing up either, but they do need to know which site the
     * page is (testTheLatestFilesShowTheSetupLineForTwoSitesAndNoSetting).
     */
    public function testCollectiveFilesLookNothingUp(): void
    {
        $files = ['owned', 'joined', 'wishlist', 'adopt', 'random-owned', 'random-joined'];
        $lines = ['$fanatically_listing_id = 7;'];
        foreach ($files as $file) {
            $lines[] = $this->inc($file);
        }
        $out = $this->page($lines);

        self::assertCount(6, $this->drawn($out), 'A shared number is no problem where no listing is needed');
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
        self::assertArrayNotHasKey('luster_fanlisting_id', $this->seen($out, 'owned'));
    }

    public function testKimShowsThatListingsListThenTheSignUpForm(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', '$luster_kim_subject_id = 99;', $this->inc('kim')]);

        self::assertSame(['kim-list', 'kim-signup'], array_column($this->drawn($out), 0));
        self::assertSame(15, $this->seen($out, 'kim-list')['luster_kim_subject_id'], "The wrapper's own listing beats the page's");
    }

    // -----------------------------------------------------------------------
    // What reaches the embed, and what comes back
    // -----------------------------------------------------------------------

    public function testOnlyTheOptionsAnEmbedTakesReachIt(): void
    {
        $out = $this->page([
            '$fanatically_listing_id = 8;',
            '$luster_per_page = 5;',
            "\$luster_sort_by = 'name';",
            "\$luster_redirect_url = '/thanks';",
            "\$luster_bogus = 'x';",
            '$luster_return = false;',
            "\$fan_title = 'not for the embed';",
            $this->inc('members'),
        ]);

        self::assertSame(
            ['luster_fanlisting_id' => 15, 'luster_per_page' => 5, 'luster_return' => true, 'luster_sort_by' => 'name'],
            $this->seen($out, 'members'),
        );
    }

    public function testStatsHandsItsValuesBackAndClearsThemWhenNothingIsFound(): void
    {
        $out = $this->page([
            "\$luster_page_title = 'left over';",
            '$luster_listing_id = 12;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, '] DESC=[', \$luster_description, \"]\\n\";",
            '$luster_listing_id = 40;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            'unset($luster_listing_id);',
            '$fanatically_listing_id = 9;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, '] META=[', \$luster_meta_description, \"]\\n\";",
        ]);

        self::assertStringContainsString('TITLE=[Listing 12] DESC=[About 12]', $out);
        self::assertStringContainsString("TITLE=[]\n", $out, "Listing 40's stats stopped early, so listing 12's title can't stay");
        self::assertStringContainsString('TITLE=[] META=[]', $out, 'Not found clears them too');
    }

    public function testCollectiveStatsHandsBackItsCounts(): void
    {
        $out = $this->page([$this->inc('collective-stats'), "echo 'OWNED=', \$owned, ' LUSTER_OWNED=', \$luster_owned, ' CATS=', count(\$luster_categories);"]);

        self::assertStringContainsString('OWNED=5 LUSTER_OWNED=5 CATS=2', $out);
    }

    public function testAnEmbedThatStopsShowsTheErrorLineAndIsLogged(): void
    {
        $out = $this->page(['$luster_listing_id = 66;', $this->inc('members'), "echo 'PAGE-CARRIED-ON';"]);

        $this->assertError($out, 'the fanatically members include stopped with an error');
        self::assertStringContainsString('PAGE-CARRIED-ON', $out);
        self::assertStringNotContainsString('secret', $out, "The exception's message never reaches the page");
        self::assertStringContainsString('stub failure at C:\\secret\\path', $this->phpLog());
    }

    public function testErrorDetailsCantEndTheComment(): void
    {
        $out = $this->page(["\$fanatically_listing_id = '--><script>x</script><!--';", $this->inc('join')]);

        self::assertStringNotContainsString('<script>', $out);
        self::assertSame(1, substr_count($out, '-->'), 'Only the comment itself ends with -->');
        self::assertSame(1, substr_count($out, '<!--'));
    }

    public function testTheBridgeSaysSoWhenLusterIsntThere(): void
    {
        $out = $this->page(['$fanatically_listing_id = 8;', $this->inc('join'), "echo 'PAGE-CARRIED-ON';"], null, [], $this->bridgeDir . '/nowhere');

        self::assertStringContainsString(self::bridgeErrorLine(), $out);
        self::assertStringContainsString('LUSTER_PATH in luster-bridge.php does not point at a Luster folder', $out);
        self::assertStringContainsString('PAGE-CARRIED-ON', $out);
        self::assertStringNotContainsString($this->bridgeDir, $out, 'No server path on the page');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('fanatically', $file);
    }

    /**
     * The category links two imported sites left, each with a category 3 called Anime:
     * site-a's is Luster 21 ('anime'), with a child 25; site-b's is Luster 22
     * ('anime'); site-b's 'books' is Luster 24.
     */
    private function addCategoryLinks(): void
    {
        $db = new \PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)");
        $db->exec("INSERT INTO lstr_categories (id, name, parent_id) VALUES (21, 'Anime', NULL), (22, 'Anime (2)', NULL), (24, 'Books', NULL), (25, 'Characters', 21)");
        $db->exec("CREATE TABLE lstr_import_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
            placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
            UNIQUE (source, entity, external_id, placement))");
        $records = new ImportRecordRepo($db);
        $records->save('fanatically:site-a', ImportRecordRepo::CATEGORY, '3', '', 21);
        $records->save('fanatically:site-a', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime'), '', 21);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY, '3', '', 22);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime'), '', 22);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('books'), '', 24);
    }

    /**
     * The ?cat= an owned or joined embed saw while it drew, null when none.
     *
     * @param list<string> $lines
     */
    private function catSeen(array $lines, string $file, ?string $fnSource = 'site-a'): mixed
    {
        return $this->seen($this->page(array_merge($lines, [$this->inc($file)]), $fnSource), $file)['GET_cat'] ?? null;
    }

    /**
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, ?string $fnSource = null, array $before = [], ?string $lusterPath = null): string
    {
        return $this->bridgePage($lines, $fnSource !== null ? ['LUSTER_FN_SOURCE' => $fnSource] : [], $before, $lusterPath);
    }

    /** The page as someone reads it in the browser: no comments, no tags. */
    private function readable(string $out): string
    {
        $text = strip_tags((string) preg_replace('/<!--.*?-->/s', ' ', $out));

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
