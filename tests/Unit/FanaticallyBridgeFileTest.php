<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/fanatically/ wrappers from a stand-in host page
 * and checks what each include draws (Luster\Support\CompatBridge). The host
 * page, stand-in Luster and stand-in embeds are RunsCompatBridgePages's, with
 * these Fanatically links:
 *   Fanatically listing 7: 'fanatically:site-a' → 12, 'fanatically:site-b' → 40
 *   Fanatically listing 8: 'fanatically:site-a' → 15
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

    public function testAListingNumberTwoSitesShareIsAnErrorWithoutTheSetting(): void
    {
        $out = $this->page(['$fanatically_listing_id = 7;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'belongs to more than one imported Fanatically site');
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

    public function testCollectiveFilesLookNothingUp(): void
    {
        $files = ['owned', 'joined', 'wishlist', 'adopt', 'latest-owned', 'latest-joined', 'random-owned', 'random-joined'];
        $lines = ['$fanatically_listing_id = 7;'];
        foreach ($files as $file) {
            $lines[] = $this->inc($file);
        }
        $out = $this->page($lines);

        self::assertCount(8, $this->drawn($out), 'A shared number is no problem where no listing is needed');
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
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, ?string $fnSource = null, array $before = [], ?string $lusterPath = null): string
    {
        return $this->bridgePage($lines, $fnSource !== null ? ['LUSTER_FN_SOURCE' => $fnSource] : [], $before, $lusterPath);
    }
}
