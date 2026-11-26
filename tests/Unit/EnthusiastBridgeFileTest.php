<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real public/compat/enthusiast/ wrappers from a stand-in host page
 * (RunsCompatBridgePages) and checks which listing each include gets.
 *
 * Enthusiast's config.php sets $listing to the listing's number. Luster uses
 * Enthusiast's listing table (its import keeps the numbers unless one was taken),
 * so that number is the Luster listing's own ID, and it has to be there. Luster's bridge has also always taken the listing's member
 * table name (owned.dbtable, or enth_fanlistings.dbprefix on the standard schema).
 * A listing picked by hand ($luster_fanlisting_id, then $luster_listing_id) beats
 * $listing, which every Enthusiast page sets.
 *
 * The stand-in owned table: 10 'huntrix', 12 'other', 13 and 14 both 'shared'.
 * enth_fanlistings: 5 'abc_'.
 */
final class EnthusiastBridgeFileTest extends TestCase
{
    use RunsCompatBridgePages;

    /** In the comment a show_members.php leaves when show_sort.php already drew its list. */
    private const ALREADY_DRAWN = 'show_members.php: show_sort.php above already shows this member list';

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testTheNumberIsTheListingsOwnId(): void
    {
        self::assertSame([['join', 10]], $this->drawn($this->page(['$listing = 10;', $this->inc('join')])));
        self::assertSame([['join', 12]], $this->drawn($this->page(["\$listing = '12';", $this->inc('join')])));
    }

    public function testANumberWithNoListingIsAnError(): void
    {
        $out = $this->page(['$listing = 11;', $this->inc('join')]);

        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: there is no listing 11 in Luster.');
    }

    public function testAMemberTableNameFindsItsListing(): void
    {
        self::assertSame([['members', 10]], $this->drawn($this->page(["\$listing = 'huntrix';", $this->inc('members')])));
    }

    public function testAMemberTableNameNoListingHasOrTwoShareIsAnError(): void
    {
        $out = $this->page(["\$listing = 'nobody';", $this->inc('members')]);
        self::assertSame([], $this->drawn($out));
        $this->assertError($out, 'listing not found: no listing in Luster has the member table nobody.');

        $out = $this->page(["\$listing = 'shared';", $this->inc('members')]);
        self::assertSame([], $this->drawn($out), 'Never the first of the two');
        $this->assertError($out, 'more than one listing in Luster has the member table shared.');
    }

    public function testTheStandardSchemaUsesItsOwnTable(): void
    {
        $enth = ["define('TEST_ENTH_SCHEMA', true);"];

        self::assertSame([['join', 5]], $this->drawn($this->page(['$listing = 5;', $this->inc('join')], $enth)));
        self::assertSame([['join', 5]], $this->drawn($this->page(["\$listing = 'abc_';", $this->inc('join')], $enth)));

        $out = $this->page(['$listing = 10;', $this->inc('join')], $enth);
        self::assertSame([], $this->drawn($out), "Listing 10 is only in the owned table, which this schema doesn't use");
        $this->assertError($out, 'there is no listing 10 in Luster');
    }

    /** F4: Enthusiast's config.php always sets $listing, so a hand-picked listing has to beat it. */
    public function testAListingPickedByHandBeatsListing(): void
    {
        self::assertSame([['join', 30]], $this->drawn($this->page(['$listing = 10;', '$luster_listing_id = 30;', $this->inc('join')])));
        self::assertSame([['join', 55]], $this->drawn($this->page(["\$listing = 'huntrix';", '$luster_fanlisting_id = 55;', $this->inc('join')])));
        self::assertSame([['join', 30]], $this->drawn($this->page(['$listing = 11;', '$luster_listing_id = 30;', $this->inc('join')])), 'Even when $listing would be an error');
        self::assertSame([['join', 10]], $this->drawn($this->page(['$listing = 10;', '$luster_listing_id = 0;', $this->inc('join')])), 'A 0 set by hand is ignored');
    }

    public function testOnlyANumberOrAMemberTableNameCounts(): void
    {
        foreach (["'10.0'", "' 10'", "''", '-10', '[10]', '10.0', 'true', "'huntrix members'", "'huntrix;'", "'99999999999999999999'"] as $value) {
            $out = $this->page(["\$listing = {$value};", $this->inc('join')]);
            self::assertSame([], $this->drawn($out), "{$value} drew something");
            $this->assertError($out, "\$listing isn't a listing number or a member table name");
        }
    }

    public function testNoListingIsAnErrorOnAListingFile(): void
    {
        foreach ([[], ['$listing = 0;']] as $lines) {
            $out = $this->page(array_merge($lines, [$this->inc('stats')]));
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, 'this include shows one listing, and the page names none. Set $listing or $luster_listing_id above the include.');
        }
    }

    public function testTwoIncludesOnOnePageEachShowTheirOwnListing(): void
    {
        $out = $this->page([
            '$listing = 10;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            "\$listing = 'other';", $this->inc('members'),
            '$listing = 11;', $this->inc('stats'),
            "echo 'TITLE=[', \$luster_page_title, \"]\\n\";",
            "echo isset(\$luster_fanlisting_id) ? 'LEFT-BEHIND' : 'NOTHING-LEFT';",
        ]);

        self::assertSame([['stats', 10], ['members', 12]], $this->drawn($out));
        self::assertStringContainsString("TITLE=[Listing 10]\n", $out);
        self::assertStringContainsString("TITLE=[]\n", $out, "Listing 11 isn't there, so listing 10's title can't stay");
        self::assertStringContainsString('NOTHING-LEFT', $out);
    }

    public function testEveryFileDrawsItsOwnEmbed(): void
    {
        $out = $this->page(array_merge(['$listing = 10;'], array_map(
            fn(string $file): string => $this->inc($file),
            [
                'join', 'members', 'sort', 'update', 'delete', 'lostpass', 'stats', 'affiliates', 'codes',
                'collective_affiliates', 'collective_stats', 'owned', 'joined',
            ],
        )));

        self::assertSame([
            ['join', 10], ['members', 10], ['members', 10], ['update', 10], ['update', 10], ['reset', 10], ['stats', 10],
            ['affiliates', 10], ['codes', 10],
            ['affiliates', null], ['collective-stats', null], ['owned', null], ['joined', null],
        ], $this->drawn($out));
    }

    /**
     * Enthusiast's members page includes show_sort.php, then show_members.php
     * (install.txt, step 3, and samplefl/list.php). Enthusiast drew the sort links,
     * then the list, and its show_members.php skipped its own copy of the sort links
     * (require_once). Luster's list has its sort links in it, so show_sort.php draws
     * the list, and the show_members.php right after it draws nothing: one list, as
     * on the old page.
     */
    public function testTheStandardSortThenMembersPairShowsOneList(): void
    {
        $pairs = [
            'install.txt' => [$this->inc('sort'), $this->inc('members')],
            // install.txt's other snippet: $show_sort_field is Enthusiast's, not a Luster setting.
            'install.txt, $show_sort_field' => [$this->inc('sort'), '$show_sort_field = true;', $this->inc('members')],
            'samplefl/list.php' => ['$hide_members_until_final = true;', $this->inc('sort'), $this->inc('members')],
            'Luster settings above both' => ['$luster_per_page = 5;', "\$luster_sort_by = 'name';", $this->inc('sort'), $this->inc('members')],
            'something else in between' => [$this->inc('sort'), $this->inc('stats'), "echo '<h2>Fans</h2>';", $this->inc('members')],
        ];

        foreach ($pairs as $name => $lines) {
            $out   = $this->page(array_merge(['$listing = 10;'], $lines));
            $lists = array_values(array_filter($this->drawn($out), static fn(array $draw): bool => $draw[0] === 'members'));

            self::assertSame([['members', 10]], $lists, "{$name}: one list");
            self::assertStringContainsString(self::ALREADY_DRAWN, $out, "{$name}: the page source says why");
        }
    }

    /** The mark is used up: a second show_members.php after the pair is a second list the page asked for. */
    public function testAnotherShowMembersAfterThePairDrawsAgain(): void
    {
        // The comment has no line break after it, and the next stand-in's EMBED line has to start a line.
        $out = $this->page(['$listing = 10;', $this->inc('sort'), $this->inc('members'), 'echo "\n";', $this->inc('members')]);

        self::assertSame([['members', 10], ['members', 10]], $this->drawn($out));
        self::assertSame(1, substr_count($out, self::ALREADY_DRAWN));
    }

    /**
     * Only the same list is left out. A show_members.php with other Luster settings
     * is a different list, and draws. One for another listing draws too, and the
     * mark waits for the show_members.php that would repeat show_sort.php's list.
     */
    public function testAShowMembersForAnotherListOrListingStillDraws(): void
    {
        $out = $this->page(['$listing = 10;', $this->inc('sort'), '$luster_per_page = 5;', $this->inc('members')]);
        self::assertSame([['members', 10], ['members', 10]], $this->drawn($out));
        self::assertSame([null, 5], array_map(static fn(array $seen): mixed => $seen['luster_per_page'] ?? null, $this->membersSettings($out)));
        self::assertStringNotContainsString(self::ALREADY_DRAWN, $out);

        $out = $this->page([
            '$listing = 10;', $this->inc('sort'),
            "\$listing = 'other';", $this->inc('members'),
            '$listing = 10;', $this->inc('members'),
        ]);
        self::assertSame([['members', 10], ['members', 12]], $this->drawn($out));
        self::assertSame(1, substr_count($out, self::ALREADY_DRAWN));

        $out = $this->page(['$listing = 10;', $this->inc('sort'), '$luster_listing_id = 12;', $this->inc('members')]);
        self::assertSame([['members', 10], ['members', 12]], $this->drawn($out), 'A listing picked by hand is another listing too');
    }

    /** S8: a page with only show_sort.php (a "sort by country" page) shows Luster's list, sort links and all. */
    public function testShowSortAloneShowsTheList(): void
    {
        self::assertSame([['members', 10]], $this->drawn($this->page(['$listing = 10;', $this->inc('sort')])));
    }

    /** Only show_sort.php leaves the mark: show_members.php before it, or on its own, draws as always. */
    public function testShowMembersBeforeShowSortBothDraw(): void
    {
        $out = $this->page(['$listing = 10;', $this->inc('members'), $this->inc('sort')]);
        self::assertSame([['members', 10], ['members', 10]], $this->drawn($out));

        $out = $this->page(['$listing = 10;', $this->inc('members'), $this->inc('members')]);
        self::assertSame([['members', 10], ['members', 10]], $this->drawn($out));
        self::assertStringNotContainsString(self::ALREADY_DRAWN, $out);
    }

    /**
     * A show_sort.php that drew no list leaves no mark, so the show_members.php
     * after it still tries (and shows its own error, if it has one).
     */
    public function testAShowSortThatDrewNoListLeavesNoMark(): void
    {
        // Listing 11 isn't there; the members stand-in throws for listing 66.
        foreach (['$listing = 11;', '$luster_listing_id = 66;'] as $listing) {
            $out = $this->page([$listing, $this->inc('sort'), $this->inc('members')]);

            self::assertSame(2, substr_count($out, self::bridgeErrorLine()), "{$listing}: both includes say so");
            self::assertStringNotContainsString(self::ALREADY_DRAWN, $out);
        }
    }

    /**
     * Enthusiast's show_delete.php is Luster's update form (a member signs in, then
     * chooses to leave). show_codes.php is Fanatically's addition to Enthusiast
     * folders: the listing's codes with the donation form under them, as
     * Fanatically drew it. show_credits.php printed Enthusiast's credit line;
     * Luster's embeds have their own, so it only leaves a comment.
     */
    public function testDeleteCodesAndCredits(): void
    {
        $out = $this->page(['$listing = 10;', $this->inc('delete'), $this->inc('codes'), "echo '[CREDITS]';", $this->inc('credits'), "echo '[END]';"]);

        self::assertSame([['update', 10], ['codes', 10]], $this->drawn($out));
        self::assertTrue($this->seen($out, 'codes')['luster_append_submit']);
        self::assertMatchesRegularExpression('/\[CREDITS\]<!-- Luster compat: show_credits\.php [^\n]*? -->\[END\]/', $out, 'Only a comment');

        $out = $this->page([$this->inc('codes')]);
        self::assertSame([], $this->drawn($out), "Enthusiast's 0 isn't the collective, so a page with no listing doesn't show the collective's codes");
        $this->assertError($out, 'this include shows one listing, and the page names none.');
    }

    public function testCollectiveFilesLookNothingUpAndHandBackTheirCounts(): void
    {
        $out = $this->page([
            '$listing = 11;',
            $this->inc('collective_affiliates'), $this->inc('collective_stats'), $this->inc('owned'), $this->inc('joined'),
            "echo 'OWNED=', \$owned, ' LUSTER_OWNED=', \$luster_owned, ' CATS=', count(\$luster_categories);",
        ]);

        self::assertCount(4, $this->drawn($out), "Listing 11 isn't there, which doesn't matter here");
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
        self::assertArrayNotHasKey('luster_fanlisting_id', $this->seen($out, 'affiliates'), "Collective affiliates are the collective's");
        self::assertStringContainsString('OWNED=5 LUSTER_OWNED=5 CATS=2', $out);
    }

    public function testAFailedReadIsAnError(): void
    {
        // A number reads the import's links first (C20), a member table name the listings.
        foreach (['$listing = 10;' => "Luster couldn't read its listing links", "\$listing = 'huntrix';" => "Luster couldn't read its listings"] as $listing => $error) {
            $out = $this->page([$listing, $this->inc('join')], ["define('TEST_BROKEN_DB', true);"]);
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, $error);
        }
        self::assertStringContainsString('no such table', $this->phpLog());
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function inc(string $file): string
    {
        return $this->bridgeInclude('enthusiast', $file);
    }

    /**
     * The $luster_* variables each members draw could see, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function membersSettings(string $out): array
    {
        preg_match_all('/^EMBED\[members\](\{.*\})$/m', $out, $m);

        return array_map(static fn(string $json): array => json_decode($json, true), $m[1]);
    }

    /**
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, array $before = []): string
    {
        return $this->bridgePage($lines, [], $before);
    }
}
