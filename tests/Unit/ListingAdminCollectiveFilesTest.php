<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The Listing Admin files that are for the whole collective, or do something of
 * their own, run from a stand-in host page (RunsCompatBridgePages):
 *  - the four KIM pages, which need no listing (Listing Admin's own never read
 *    $fKey); the members page finds one in the address instead;
 *  - kim-stats, one line of approved sign-ups;
 *  - real-stats, which draws nothing and sets Listing Admin's 13 counts;
 *  - random, which reads Listing Admin's $show_* settings;
 *  - the news page, whose $fKey = 0 is the collective's own news;
 *  - owned, whose $status picks the listings.
 *
 * The links for Listing Admin listing 7:
 *   shared 'listing-admin'           → Luster listing 12
 *   'listing-admin:second-site'      → Luster listing 40
 */
final class ListingAdminCollectiveFilesTest extends TestCase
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

    // -----------------------------------------------------------------------
    // KIM
    // -----------------------------------------------------------------------

    /** Luster's KIM forms are for every listing, so a listing number on the page changes nothing. */
    public function testTheKimFormsNeedNoListingAndIgnoreFKey(): void
    {
        foreach (['', '$fKey = 8;', '$fKey = 0;', "\$fKey = 'abc';"] as $fKey) {
            $out = $this->page([$fKey, $this->inc('kim-join'), $this->inc('kim-update'), $this->inc('kim-reset')]);

            self::assertSame([['kim-signup', null], ['kim-update', null], ['kim-reset', null]], $this->drawn($out), "with '{$fKey}'");
            self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
        }
    }

    public function testKimMembersIsTheOverviewUntilTheAddressNamesAListing(): void
    {
        self::assertSame(0, $this->kimSubject([]));
        self::assertSame(0, $this->kimSubject(['$fKey = 7;']), "Listing Admin's KIM page never reads \$fKey");
    }

    /** ?sort=<Listing Admin listing number> is Listing Admin's own link to one listing's sign-ups. */
    public function testKimMembersFollowsListingAdminsSortLinks(): void
    {
        self::assertSame(12, $this->kimSubject(["\$_GET['sort'] = '7';"]));
        self::assertSame(40, $this->kimSubject(["\$_GET['sort'] = '7';"], 'second-site'));

        $out = $this->page(["\$_GET['sort'] = '8';", $this->inc('kim-members')]);
        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: Listing Admin listing 8 has no link in Luster.');
    }

    /**
     * ?kim_id=<Luster listing ID> is what Luster's own overview links and page numbers
     * use on a bridge page (unit 6-6, C18). An old page's own ?id= is never read.
     */
    public function testKimMembersFollowsLustersOwnKimIdLinks(): void
    {
        self::assertSame(13, $this->kimSubject(["\$_GET['kim_id'] = '13';"]));
        self::assertSame(12, $this->kimSubject(["\$_GET['sort'] = '7';", "\$_GET['kim_id'] = '13';"]), "Listing Admin's own link comes first");
        self::assertSame(0, $this->kimSubject(["\$_GET['id'] = '13';"]), 'The page\'s own ?id= shows the overview');
    }

    /** The KIM list's links use kim_id and come back to this page, its own parameters kept. */
    public function testKimMembersLinksUseKimIdAndComeBackToThePage(): void
    {
        $seen = $this->seen($this->page(["\$_SERVER['REQUEST_URI'] = '/kim.php?theme=dark&kim_id=13';", $this->inc('kim-members')]), 'kim-list');

        self::assertSame('kim_id', $seen['luster_kim_id_param'] ?? null);
        self::assertSame('/kim.php?theme=dark&kim_id=13', $seen['luster_kim_list_base'] ?? null);
    }

    /**
     * Unit 6-6: ?sort= picks a listing too, so the list's way back (its
     * base, which the KIM menu's View List is made from) leaves it out and keeps the rest.
     */
    public function testKimMembersWayBackLeavesListingAdminsSortOut(): void
    {
        $out = $this->page(["\$_SERVER['REQUEST_URI'] = '/kim.php?sort=7&theme=dark';", "\$_GET['sort'] = '7';", $this->inc('kim-members')]);

        self::assertSame([['kim-list', 12]], $this->drawn($out));
        self::assertSame('/kim.php?theme=dark', $this->seen($out, 'kim-list')['luster_kim_list_base'] ?? null);
    }

    /** As in Listing Admin, an address value that isn't a listing number just shows the overview. */
    public function testKimMembersLeavesAddressValuesThatArentNumbersAlone(): void
    {
        foreach (["'abc'", "'7abc'", "''", "'-7'", "['7']", "'0'"] as $value) {
            self::assertSame(0, $this->kimSubject(["\$_GET['sort'] = {$value};", "\$_GET['kim_id'] = {$value};"]), "?sort= and ?kim_id= of {$value}");
        }
    }

    public function testAListingPickedByHandBeatsTheAddress(): void
    {
        self::assertSame(30, $this->kimSubject(['$luster_listing_id = 30;', "\$_GET['sort'] = '7';", "\$_GET['kim_id'] = '13';"]));

        $out = $this->page(['$luster_listing_id = -1;', "\$_GET['sort'] = '7';", $this->inc('kim-members')]);
        self::assertSame([], $this->drawn($out));
        $this->assertError($out, "\$luster_listing_id isn't a whole number (-1).");
    }

    /** "N approved sign-ups": sign-ups, so pending ones never count. */
    public function testKimStatsCountsApprovedSignUps(): void
    {
        self::assertStringContainsString('<p class="fl-kim-stats">3 approved sign-ups</p>', $this->page([$this->inc('kim-stats')]));

        $this->kimDatabase()->exec('DELETE FROM lstr_kim_members WHERE fanlisting_id = 10');
        self::assertStringContainsString('<p class="fl-kim-stats">1 approved sign-up</p>', $this->page([$this->inc('kim-stats')]));

        $this->kimDatabase()->exec('DELETE FROM lstr_kim_members WHERE pending = 0');
        self::assertStringContainsString('<p class="fl-kim-stats">0 approved sign-ups</p>', $this->page([$this->inc('kim-stats')]));
    }

    public function testKimStatsPrintsNothingWhileTheKimAddOnIsSwitchedOff(): void
    {
        $out = $this->page([$this->inc('kim-stats'), "echo '[END]';"], null, ["define('TEST_ADDONS_OFF', true);"]);

        self::assertSame('[END]', trim($out));
    }

    public function testKimStatsSaysSoWhenItCantCount(): void
    {
        $out = $this->page([$this->inc('kim-stats'), "echo '[END]';"], null, ["define('TEST_BROKEN_DB', true);"]);

        $this->assertError($out, 'the listing-admin kim-stats include stopped with an error.');
        self::assertStringContainsString('[END]', $out);
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    // -----------------------------------------------------------------------
    // real-stats
    // -----------------------------------------------------------------------

    /** Listing Admin's show-real-stats.php draws nothing; it sets 13 counts with its own names. */
    public function testRealStatsSetsListingAdminsCountsAndDrawsNothing(): void
    {
        $out = $this->page(['$fKey = 8;', $this->inc('real-stats'), $this->printCounts()]);

        self::assertSame([], $this->drawn($out), 'Nothing of the collective stats embed shows');
        self::assertSame(
            'COUNTS=affiliates:9 affiliates_collective:4 categories:2 categories_listed:5 current:3 upcoming:1 pending:1 '
            . 'listings:5 joined:7 approved:20 unapproved:2 members:22',
            $this->line($out, 'COUNTS='),
            '$fKey is never read, so 8 having no link is no error',
        );
        self::assertSame(
            'NEWEST=<a href="http://moons.example.com/?a=1&amp;b=2" title="Moon &amp; Stars, the Moons &lt;3 listing">Moons &lt;3 &#187;</a>',
            $this->line($out, 'NEWEST='),
        );
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
    }

    /** When the stats embed stops, its message shows and no count from before the include survives. */
    public function testRealStatsEmptiesItsCountsWhenTheStatsEmbedStops(): void
    {
        $out = $this->page(['$current = 99;', '$newest = "old";', $this->inc('real-stats'), $this->printCounts()], null, ["define('TEST_STATS_FAIL', true);"]);

        self::assertStringContainsString('STATS-STUB-STOPPED', $out);
        self::assertSame(
            'COUNTS=affiliates:0 affiliates_collective:0 categories:0 categories_listed:0 current:0 upcoming:0 pending:0 '
            . 'listings:0 joined:0 approved:0 unapproved:0 members:0',
            $this->line($out, 'COUNTS='),
        );
        self::assertSame('NEWEST=', $this->line($out, 'NEWEST='));
    }

    /**
     * A page gets one check-for-due-emails script (VisitorChecks::tag()) and one
     * "Powered by Luster" line (View::attribution()), each from the first embed
     * that asks. real-stats throws its embed's HTML away, so it must leave both
     * for the next include instead of using them up.
     */
    public function testRealStatsLeavesTheChecksScriptAndTheCreditForTheNextInclude(): void
    {
        $get = "\$_SERVER['REQUEST_METHOD'] = 'GET';";

        $out = $this->page([$get, $this->inc('c-stats')]);
        self::assertSame(1, substr_count($out, '<script src='), "c-stats alone adds the script:\n{$out}");
        self::assertSame(1, substr_count($out, 'class="fl-powered-by"'), "c-stats alone adds the credit:\n{$out}");

        $out = $this->page([$get, $this->inc('real-stats'), "echo '[AFTER-REAL-STATS]';", $this->inc('c-stats')]);
        self::assertSame(1, substr_count($out, '<script src='), "The script still comes with c-stats after real-stats:\n{$out}");
        self::assertSame(1, substr_count($out, 'class="fl-powered-by"'), "The credit still comes with c-stats after real-stats:\n{$out}");
        self::assertSame('', trim(explode('[AFTER-REAL-STATS]', $out)[0]), 'real-stats itself adds nothing');
    }

    /** Listing Admin's show-c-stats.php only prints its template, so the Luster one hands nothing back. */
    public function testCollectiveStatsDrawsTheEmbedAndLeavesThePagesVariablesAlone(): void
    {
        $out = $this->page(["\$owned = 'mine';", $this->inc('c-stats'), "echo 'OWNED=', \$owned, \"\\n\";", "echo 'LUSTER_OWNED=', isset(\$luster_owned) ? 'set' : 'unset', \"\\n\";"]);

        self::assertSame([['collective-stats', null]], $this->drawn($out));
        self::assertSame('OWNED=mine', $this->line($out, 'OWNED='));
        self::assertSame('LUSTER_OWNED=unset', $this->line($out, 'LUSTER_OWNED='));
    }

    // -----------------------------------------------------------------------
    // random, news, owned
    // -----------------------------------------------------------------------

    /** Listing Admin's defaults: joined on, owned off, the newest of each. */
    public function testRandomReadsListingAdminsSettings(): void
    {
        $cases = [
            'defaults'                 => [[], ['latest-joined-listing']],
            'owned on'                 => [["\$show_owned = 'y';"], ['latest-listing', 'latest-joined-listing']],
            'both random'              => [["\$show_owned = 'y';", "\$show_owned_rotate = 'y';", "\$show_joined_rotate = 'y';"], ['random-listing', 'random-joined-listing']],
            'joined off'               => [["\$show_joined = 'n';"], []],
            'owned only, random'       => [["\$show_owned = 'y';", "\$show_owned_rotate = 'y';", "\$show_joined = 'n';"], ['random-listing']],
            "unknown values = defaults" => [["\$show_owned = 'yes';", "\$show_joined = 'no';", "\$show_joined_rotate = 'Y';"], ['latest-joined-listing']],
            // Listing Admin's own sample index.php
            'sample page'              => [["\$show_joined = 'y';", '$show_joined_number = 1;', "\$show_joined_rotate = 'y';", "\$show_owned = 'y';", '$show_owned_number = 1;', "\$show_owned_rotate = 'y';"], ['random-listing', 'random-joined-listing']],
        ];

        foreach ($cases as $name => [$lines, $embeds]) {
            $out = $this->page(array_merge($lines, [$this->inc('random')]));
            self::assertSame($embeds, array_column($this->drawn($out), 0), $name);
            self::assertStringNotContainsString(self::bridgeErrorLine(), $out, $name);
        }
    }

    /** Listing Admin's sample updates.php sets $fKey = 0 for the collective's news page. */
    public function testTheNewsPageShowsTheCollectivesOwnNewsForZero(): void
    {
        $out = $this->page([
            '$fKey = 0;', '$pagination = 3;', "\$show_all = 'y';", $this->inc('updates'),
            '$fKey = 7;', $this->inc('updates'),
            'unset($fKey);', $this->inc('updates'),
        ]);

        self::assertSame([['collective-newsfeed', 0], ['newsfeed', 12], ['collective-newsfeed', 0]], $this->drawn($out));

        $out = $this->page(['$fKey = 8;', $this->inc('updates')]);
        self::assertSame([], $this->drawn($out), "A listing that can't be found never shows the collective's news");
        $this->assertError($out, 'listing not found: Listing Admin listing 8 has no link in Luster.');
    }

    /** Listing Admin's sample upcoming.php sets $status = 'upcoming'. */
    public function testOwnedTakesListingAdminsStatus(): void
    {
        $out = $this->page(["\$list = 'n';", "\$status = 'upcoming';", $this->inc('owned')]);
        self::assertSame('upcoming', $this->seen($out, 'owned')['luster_status']);

        $out = $this->page(["\$status = 'upcoming';", "\$luster_status = 'pending';", $this->inc('owned')]);
        self::assertSame('pending', $this->seen($out, 'owned')['luster_status'], "The page's own \$luster_status wins");

        $out = $this->page([$this->inc('owned')]);
        self::assertArrayNotHasKey('luster_status', $this->seen($out, 'owned'));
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
     * The listing whose sign-ups show-kim-members.php shows after $lines run (0: the overview).
     *
     * @param list<string> $lines
     */
    private function kimSubject(array $lines, ?string $laSource = null): int
    {
        $out   = $this->page(array_merge($lines, [$this->inc('kim-members')]), $laSource);
        $drawn = $this->drawn($out);

        self::assertCount(1, $drawn, "The KIM list didn't draw:\n{$out}");
        self::assertSame('kim-list', $drawn[0][0]);
        self::assertSame($drawn[0][1], $this->seen($out, 'kim-list')['luster_kim_subject_id']);

        return (int) $drawn[0][1];
    }

    /** A line that prints every count real-stats sets, then $newest on a line of its own. */
    private function printCounts(): string
    {
        $names = ['affiliates', 'affiliates_collective', 'categories', 'categories_listed', 'current', 'upcoming', 'pending',
            'listings', 'joined', 'approved', 'unapproved', 'members'];
        $parts = array_map(static fn(string $n): string => "'{$n}:' . \${$n}", $names);

        return "echo 'COUNTS=', implode(' ', [" . implode(', ', $parts) . "]), \"\\n\", 'NEWEST=', \$newest, \"\\n\";";
    }

    private function line(string $out, string $start): string
    {
        foreach (explode("\n", $out) as $line) {
            if (str_starts_with($line, $start)) {
                return rtrim($line);
            }
        }

        return "(no line starting {$start} in:\n{$out})";
    }

    private function kimDatabase(): PDO
    {
        $db = new PDO('sqlite:' . $this->bridgeDir . '/luster.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $db;
    }
}
