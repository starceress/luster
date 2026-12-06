<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The KIM list embed's grouped view ($luster_kim_group_by_subject, unit 6-6 of the
 * Fanatically audit's Phase 6, built for Fanatically's KIM page), its navigation
 * safety net, $luster_kim_id_param, and the sign-up form's $luster_kim_preselect_id.
 *
 * The listings (besides the harness's Moon 1 and Sun 2, which have no sign-ups):
 *   3 to 28: Group 01 to Group 26, one approved sign-up each, except Group 01 (3),
 *            which has 51 (Fan 01 to Fan 51, the odd ones with a website)
 *   7:       Group 05 is Closed (status 0 and a lifecycle row), so it still shows
 *   40:      Group 99 Pending, plain Pending (status 0, no lifecycle row), with two
 *            approved sign-ups: never shown
 *   41:      Group 98 Waiting, current, with only a pending sign-up: never shown
 * So there are 26 groups: 25 on the first page, Group 26 on the second.
 *
 * Runs the real embeds through Support/member-auth-harness.php.
 */
final class KimGroupedListTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const GROUPED = ['luster_kim_group_by_subject' => true];

    /** @return list<array<string, mixed>> */
    private static function fixture(): array
    {
        $owned = [];
        for ($n = 1; $n <= 26; $n++) {
            $owned[] = sprintf("(%d, 'Group %02d', 'https://fans.test/g%02d/', %d)", $n + 2, $n, $n, $n === 5 ? 0 : 2);
        }
        $owned[] = "(40, 'Group 99 Pending', 'https://fans.test/pending/', 0)";
        $owned[] = "(41, 'Group 98 Waiting', 'https://fans.test/waiting/', 2)";

        $members = [];
        for ($n = 1; $n <= 51; $n++) {
            $members[] = sprintf("(3, 'Fan %02d', '%s', 0)", $n, $n % 2 === 1 ? sprintf('https://fan%02d.test/', $n) : '');
        }
        for ($id = 4; $id <= 28; $id++) {
            $members[] = sprintf("(%d, 'Only %d', '', 0)", $id, $id);
        }
        $members[] = "(40, 'Hidden One', '', 0)";
        $members[] = "(40, 'Hidden Two', '', 0)";
        $members[] = "(41, 'Waiting One', '', 1)";

        return [
            ['do' => 'sql', 'sql' => 'INSERT INTO owned (listingid, subject, url, status) VALUES ' . implode(', ', $owned)],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_listing_lifecycle (fanlisting_id, lifecycle_status) VALUES (7, 'closed')"],
            ['do' => 'sql', 'sql' => 'INSERT INTO lstr_kim_members (fanlisting_id, name, url, pending) VALUES ' . implode(', ', $members)],
        ];
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @return array{0: list<string>, 1: list<string>} Each embed's HTML, and the statements traced.
     */
    private function draw(array $steps): array
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => array_merge(self::fixture(), $steps)]);

        self::assertNull($r['error']);

        return [array_column($r['embeds'], 'html'), $r['statements']];
    }

    /** @param array<string, mixed> $vars */
    private static function list(array $vars = [], ?string $url = null): array
    {
        return ['do' => 'embed', 'embed' => 'kim-list', 'vars' => $vars] + ($url !== null ? ['url' => $url] : []);
    }

    // -----------------------------------------------------------------------
    // Which listings and members
    // -----------------------------------------------------------------------

    public function testTheGroupedViewShowsTwentyFiveListingsAPageWithAtMostFiftyMembersEach(): void
    {
        [[$html]] = $this->draw([self::list(self::GROUPED)]);

        $at = -1;
        for ($n = 1; $n <= 25; $n++) {
            $heading = sprintf('>Group %02d<', $n);
            self::assertStringContainsString($heading, $html);
            self::assertGreaterThan($at, strpos($html, $heading), "Group {$n} in order");
            $at = (int) strpos($html, $heading);
        }
        self::assertStringNotContainsString('>Group 26<', $html, 'The 26th listing is on page 2');

        for ($n = 1; $n <= 50; $n++) {
            self::assertStringContainsString(sprintf('>Fan %02d<', $n), $html);
        }
        self::assertStringNotContainsString('>Fan 51<', $html, 'At most 50 a group');
        self::assertStringContainsString('<a href="kim.php?id=3">See all 51</a>', $html);
        self::assertSame(1, substr_count($html, 'See all'), 'Only the capped group has one');
        self::assertStringContainsString('<a class="fl-kim-member-name" href="https://fan01.test/"', $html);

        self::assertStringContainsString('>Only 7<', $html, 'Closed listings stay in');
        foreach (['Group 99 Pending', 'Hidden One', 'Group 98 Waiting', 'Waiting One', 'The Moon FL'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html, "{$hidden} never shows");
        }
        self::assertStringContainsString('href="/kim-list?page=2"', $html, "Luster's pagination to page 2");
    }

    public function testTheSecondPageShowsTheRest(): void
    {
        [[$html]] = $this->draw([self::list(self::GROUPED, 'https://fans.test/kim-list?page=2')]);

        self::assertStringContainsString('>Group 26<', $html);
        self::assertStringContainsString('>Only 28<', $html);
        self::assertStringNotContainsString('>Group 01<', $html);
        self::assertStringContainsString('href="/kim-list?page=1"', $html);
        // The hidden ones sort after Group 26, so this is where they would show.
        foreach (['Group 99 Pending', 'Hidden One', 'Group 98 Waiting', 'Waiting One'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html, "{$hidden} never shows");
        }
    }

    /** C8/C15: one bounded query a group on the page, never one big read of every sign-up. */
    public function testEachGroupsMembersAreLimitedInTheDatabase(): void
    {
        [, $statements] = $this->draw([['do' => 'trace_from_here'], self::list(self::GROUPED + ['luster_kim_group_limit' => 3])]);

        $memberReads = array_values(array_filter(
            $statements,
            static fn(string $sql): bool => str_contains($sql, 'lstr_kim_members') && !str_contains($sql, 'COUNT('),
        ));
        self::assertCount(25, $memberReads, 'One read for each group on the page');
        foreach ($memberReads as $sql) {
            self::assertMatchesRegularExpression('/\bLIMIT\b/i', $sql, $sql);
        }
    }

    // -----------------------------------------------------------------------
    // The navigation safety net
    // -----------------------------------------------------------------------

    /** A saved template without {pagination} or the "See all" link still gets both. */
    public function testAHandMadeGroupedTemplateStillGetsItsPagesAndSeeAllLines(): void
    {
        [[$html]] = $this->draw([
            ['do' => 'site_setting', 'key' => 'collective_kim_list_grouped_template',
                'value' => '{each_kim_listing}<h4>{listing_subject}</h4>{each_kim_member}<i>{member_name}</i>{/each_kim_member}{/each_kim_listing}'],
            self::list(self::GROUPED),
        ]);

        self::assertStringContainsString(
            '<i>Fan 50</i><p class="fl-kim-more"><a href="kim.php?id=3">See all 51</a></p><h4>Group 02</h4>',
            $html,
            'At the end of the capped group',
        );
        self::assertMatchesRegularExpression('#<div class="fl-pagination-wrap">.*href="/kim-list\?page=2".*</div>#s', $html);
    }

    public function testAHandMadeGroupedTemplateWithItsOwnLinksGetsNothingAdded(): void
    {
        [[$html]] = $this->draw([
            ['do' => 'site_setting', 'key' => 'collective_kim_list_grouped_template',
                'value' => '{each_kim_listing}<h4>{listing_subject}</h4>{if_listing_kim_more}<a class="mine" href="{listing_kim_more_url}">all {listing_kim_count}</a>{/if_listing_kim_more}{/each_kim_listing}<nav>{pagination}</nav>'],
            self::list(self::GROUPED),
        ]);

        self::assertStringContainsString('<a class="mine" href="kim.php?id=3">all 51</a>', $html);
        self::assertStringNotContainsString('fl-kim-more', $html);
        self::assertStringNotContainsString('fl-pagination-wrap', $html);
        self::assertSame(1, substr_count($html, 'class="fl-pagination-nav"'), 'Pagination once, where the template puts it');
        self::assertMatchesRegularExpression('#<nav>\s*<div class="fl-pagination-nav"#', $html);
    }

    /** C17: a saved subject template without {pagination}, Luster's default included, keeps its pages. */
    public function testASubjectTemplateWithoutPaginationStillGetsItsPages(): void
    {
        [[$html]] = $this->draw([
            ['do' => 'site_setting', 'key' => 'collective_kim_list_subject_template',
                'value' => '<h3>{listing_subject}</h3>{each_kim_member}<i>{member_name}</i>{/each_kim_member}'],
            self::list(['luster_kim_subject_id' => 3]),
        ]);

        self::assertStringContainsString('<i>Fan 25</i>', $html);
        self::assertStringNotContainsString('<i>Fan 26</i>', $html);
        self::assertMatchesRegularExpression(
            '#^<div class="fl-embed fl-embed--kim-list"><h3>Group 01</h3>.*<div class="fl-pagination-wrap">.*href="/kim-list\?id=3&amp;page=2".*</div></div>#s',
            $html,
            'Inside the same fl-embed box',
        );
    }

    public function testAGroupThatFitsOnOnePageLooksTheSameAsBefore(): void
    {
        [[$html]] = $this->draw([
            ['do' => 'site_setting', 'key' => 'collective_kim_list_subject_template', 'value' => '<h3>{listing_subject}</h3>'],
            self::list(['luster_kim_subject_id' => 4]),
        ]);

        self::assertStringStartsWith('<div class="fl-embed fl-embed--kim-list"><h3>Group 02</h3></div>', $html);
    }

    // -----------------------------------------------------------------------
    // Where the links go
    // -----------------------------------------------------------------------

    /** Luster's own KIM pages: ?id=, and subject pages count from the address without its query, as before. */
    public function testLustersOwnKimPagesKeepTheirLinks(): void
    {
        [[$overview, $subject]] = $this->draw([
            self::list(),
            self::list(['luster_kim_subject_id' => 3], 'https://fans.test/kim.php?theme=dark&id=3'),
        ]);

        self::assertStringContainsString('href="kim.php?id=3"', $overview);
        self::assertStringContainsString('<a href="kim-join.php">Join KIM</a>', $overview, 'with nothing saved, Join KIM is kim-join.php');
        self::assertStringContainsString('href="/kim.php?id=3&amp;page=2"', $subject);
        self::assertStringContainsString('<a href="kim.php"><strong>View List</strong></a>', $subject, "the menu's View List goes back to the list");
    }

    /**
     * C18: with $luster_kim_id_param (the bridge's kim_id) every link uses that name,
     * and the page's own parameters survive "See all", pagination and the KIM menu's View List.
     */
    public function testABridgePageKeepsItsOwnParametersInEveryLink(): void
    {
        $bridge = ['luster_kim_id_param' => 'kim_id'];

        [[$grouped, $subject, $overview]] = $this->draw([
            self::list(self::GROUPED + $bridge + ['luster_kim_list_base' => '/kim.php?theme=dark'], 'https://fans.test/kim.php?theme=dark'),
            self::list(
                $bridge + ['luster_kim_subject_id' => 3, 'luster_kim_list_base' => '/kim.php?theme=dark&kim_id=3&page=2'],
                'https://fans.test/kim.php?theme=dark&kim_id=3&page=2',
            ),
            self::list($bridge + ['luster_kim_list_base' => '/kim.php?theme=dark'], 'https://fans.test/kim.php?theme=dark'),
        ]);

        self::assertStringContainsString('<a href="/kim.php?theme=dark&amp;kim_id=3">See all 51</a>', $grouped);
        self::assertStringContainsString('href="/kim.php?theme=dark&amp;page=2"', $grouped);

        self::assertStringContainsString('href="/kim.php?theme=dark&amp;kim_id=3&amp;page=1"', $subject, 'Back a page');
        self::assertStringContainsString('<a href="/kim.php?theme=dark"><strong>View List</strong></a>', $subject);
        self::assertDoesNotMatchRegularExpression('/[?;]id=/', $subject, 'Never a plain id=');

        self::assertStringContainsString('href="/kim.php?theme=dark&amp;kim_id=3"', $overview);
    }

    /**
     * Unit 6-7: whether a listing has a subject and a title, in both views, and the
     * subject view's subject-or-title (a listing with only a title is headed by it).
     */
    public function testBothViewsKnowWhetherAListingHasASubjectAndATitle(): void
    {
        [[$subject, $grouped]] = $this->draw([
            ['do' => 'sql', 'sql' => "UPDATE owned SET subject = '', title = 'Titled Only' WHERE listingid = 4"],
            ['do' => 'site_setting', 'key' => 'collective_kim_list_subject_template',
                'value' => '<h3>{listing_subject_or_title}</h3>{if_listing_subject}[has subject]{/if_listing_subject}{if_listing_title}[has title]{/if_listing_title}'],
            ['do' => 'site_setting', 'key' => 'collective_kim_list_grouped_template',
                'value' => '{each_kim_listing}<h4>{listing_subject_or_title}</h4>{if_listing_subject}[s]{/if_listing_subject}{if_listing_title}[t]{/if_listing_title}{/each_kim_listing}'],
            self::list(['luster_kim_subject_id' => 4]),
            self::list(self::GROUPED),
        ]);

        self::assertStringContainsString('<h3>Titled Only</h3>[has title]', $subject);
        self::assertStringNotContainsString('[has subject]', $subject);
        self::assertStringContainsString('<h4>Titled Only</h4>[t]<h4>', $grouped, 'Only a title');
        self::assertStringContainsString('<h4>Group 03</h4>[s]<h4>', $grouped, 'Only a subject');
    }

    /** Member names come from the public sign-up form, so they're never read as template syntax. */
    public function testMemberNamesAreNeverReadAsTemplateSyntax(): void
    {
        [[$html]] = $this->draw([
            ['do' => 'sql', 'sql' => "UPDATE lstr_kim_members SET name = '{listing_title}{if_member_url}X{/if_member_url}{pagination}' WHERE name = 'Only 4'"],
            self::list(self::GROUPED),
        ]);

        self::assertStringContainsString('>{listing_title}{if_member_url}X{/if_member_url}{pagination}<', $html);
    }

    // -----------------------------------------------------------------------
    // The sign-up form's preselect
    // -----------------------------------------------------------------------

    public function testTheSignUpFormPreselectsAListingItOffers(): void
    {
        [[$offered, $notOffered]] = $this->draw([
            ['do' => 'embed', 'embed' => 'kim-signup', 'vars' => ['luster_kim_preselect_id' => 3]],
            ['do' => 'embed', 'embed' => 'kim-signup', 'vars' => ['luster_kim_preselect_id' => 999]],
        ]);

        self::assertStringContainsString('<option value="3" selected>Group 01</option>', $offered);
        self::assertSame(1, substr_count($offered, ' selected>'));
        self::assertStringNotContainsString(' selected>', $notOffered);
    }

    /** The fan's own answer, back after a failed send, still wins. */
    public function testTheFansOwnAnswerBeatsThePreselect(): void
    {
        [[, $again]] = $this->draw([
            ['do' => 'embed', 'embed' => 'kim-signup'],
            ['do' => 'session_set', 'key' => 'lstr_flash_old:kim_signup', 'value' => ['fanlisting_id' => '4'], 'keep_flashes' => true],
            ['do' => 'embed', 'embed' => 'kim-signup', 'vars' => ['luster_kim_preselect_id' => 3]],
        ]);

        self::assertStringContainsString('<option value="4" selected>Group 02</option>', $again);
        self::assertStringNotContainsString('<option value="3" selected>', $again);
    }
}
