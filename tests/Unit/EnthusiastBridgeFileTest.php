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
            ['join', 'members', 'sort', 'update', 'lostpass', 'stats', 'affiliates', 'collective_affiliates', 'collective_stats', 'owned', 'joined'],
        )));

        self::assertSame([
            ['join', 10], ['members', 10], ['members', 10], ['update', 10], ['reset', 10], ['stats', 10], ['affiliates', 10],
            ['affiliates', null], ['collective-stats', null], ['owned', null], ['joined', null],
        ], $this->drawn($out));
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
        foreach (['$listing = 10;', "\$listing = 'huntrix';"] as $listing) {
            $out = $this->page([$listing, $this->inc('join')], ["define('TEST_BROKEN_DB', true);"]);
            self::assertSame([], $this->drawn($out));
            $this->assertError($out, "Luster couldn't read its listings");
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
     * @param list<string> $lines  PHP statements, in order.
     * @param list<string> $before PHP statements before LUSTER_PATH is defined.
     */
    private function page(array $lines, array $before = []): string
    {
        return $this->bridgePage($lines, [], $before);
    }
}
