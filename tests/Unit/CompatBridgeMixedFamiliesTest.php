<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsCompatBridgePages;
use PHPUnit\Framework\TestCase;

/**
 * One host page with includes from more than one bridge folder, as on a site that
 * moved from several scripts (RunsCompatBridgePages). Each include reads only its
 * own script's variables, so a number meant for one script never picks a listing
 * through another.
 *
 * The links:
 *   Fanatically listing 8 ('fanatically:site-a') → 15
 *   Listing Admin listing 7 ('listing-admin')    → 12
 *   CodeSort listing 5 ('codesort')              → 20
 * and Enthusiast's listing 10 is Luster listing 10.
 */
final class CompatBridgeMixedFamiliesTest extends TestCase
{
    use RunsCompatBridgePages;

    protected function setUp(): void
    {
        $this->setUpBridgeFolder([[15, 'fanatically:site-a', '8'], [12, 'listing-admin', '7'], [20, 'codesort', '5']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownBridgeFolder();
    }

    public function testEachIncludeFindsItsOwnScriptsListing(): void
    {
        $out = $this->bridgePage([
            '$fanatically_listing_id = 8;', $this->bridgeInclude('fanatically', 'stats'),
            '$fKey = 7;', $this->bridgeInclude('listing-admin', 'stats'),
            '$listing = 10;', $this->bridgeInclude('enthusiast', 'join'),
            '$listing = 5;', $this->bridgeInclude('codesort', 'codes'),
            '$fKey = 0;', $this->bridgeInclude('listing-admin', 'codes'),
            '$fanatically_listing_id = 0;', $this->bridgeInclude('fanatically', 'affiliates'),
        ]);

        self::assertSame([['stats', 15], ['stats', 12], ['join', 10], ['codes', 20], ['codes', 0], ['affiliates', 0]], $this->drawn($out));
        self::assertStringNotContainsString(self::bridgeErrorLine(), $out);
    }

    public function testAnotherScriptsNumberNeverPicksAListing(): void
    {
        $out = $this->bridgePage([
            '$fKey = 7;', '$listing = 10;',
            $this->bridgeInclude('fanatically', 'join'),
            "echo '[NEXT]';",
            '$fanatically_listing_id = 8;',
            'unset($fKey, $listing);',
            $this->bridgeInclude('listing-admin', 'join'),
            $this->bridgeInclude('enthusiast', 'join'),
            $this->bridgeInclude('codesort', 'codes'),
        ]);

        self::assertSame([], $this->drawn($out));
        self::assertSame(4, substr_count($out, self::bridgeErrorLine()));
        $this->assertError($out, 'Set $fanatically_listing_id or $luster_listing_id above the include.');
        $this->assertError($out, 'Set $fKey or $luster_listing_id above the include.');
        $this->assertError($out, 'Set $listing or $luster_listing_id above the include.');
    }

    public function testAListingPickedByHandCountsForEveryScriptUntilItsUnset(): void
    {
        $out = $this->bridgePage([
            '$luster_listing_id = 30;',
            '$fanatically_listing_id = 8;', $this->bridgeInclude('fanatically', 'join'),
            '$fKey = 7;', $this->bridgeInclude('listing-admin', 'join'),
            'unset($luster_listing_id);',
            '$listing = 10;', $this->bridgeInclude('enthusiast', 'join'),
        ]);

        self::assertSame([['join', 30], ['join', 30], ['join', 10]], $this->drawn($out));
    }

    public function testEachScriptsSourceSettingStaysWithItsOwnScript(): void
    {
        // A Source ID set for Listing Admin isn't one Fanatically has, and the
        // other way round: each lookup reads only its own script's setting.
        $out = $this->bridgePage([
            '$fanatically_listing_id = 8;', $this->bridgeInclude('fanatically', 'join'),
            '$fKey = 7;', $this->bridgeInclude('listing-admin', 'join'),
        ], ['LUSTER_FN_SOURCE' => 'site-a', 'LUSTER_LA_SOURCE' => 'second-site']);

        self::assertSame([['join', 15]], $this->drawn($out));
        $this->assertError($out, 'listing not found: Listing Admin listing 7 has no link in Luster for Source ID second-site.');
    }
}
