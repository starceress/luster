<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * {wishlist_granted} and $luster_wishlist_granted on the collective stats embed: the
 * wishes marked granted that aren't hidden (Star's D2). With the Wishlist add-on off it's
 * 0 and nothing reads the wishlist, cache or no cache. A cache from before the count
 * existed is rebuilt once. Collective -> Templates' Preview counts the same way.
 */
final class CollectiveStatsWishlistGrantedTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const TEMPLATE = '[W:{wishlist_granted}{if_wishlist_granted} granted{/if_wishlist_granted}]';

    /** @return list<array<string, mixed>> The collective tables the member harness doesn't have, and the wishlist. */
    private static function collectiveTables(): array
    {
        return [
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', image TEXT NULL, category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL,
                date_joined TEXT NULL, active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved',
                sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL)"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
                slug TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL, source TEXT NOT NULL DEFAULT 'custom')"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_wishlist (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '', image TEXT NULL, category TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'wanted',
                description TEXT NULL, added_at TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1)"],
            // Two that count; a hidden granted one, a wanted one and a top one that don't.
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_wishlist (subject, type, active) VALUES
                ('Moon', 'granted', 1), ('Sun', 'granted', 1), ('Hidden', 'granted', 0), ('Stars', 'wanted', 1), ('Sky', 'top', 1)"],
            ['do' => 'site_setting', 'key' => 'collective_stats_template', 'value' => self::TEMPLATE],
        ];
    }

    /** @return array<string, mixed> A cache as collective-stats.php writes it, with $granted (null: from before the count). */
    private static function cache(?int $granted): array
    {
        $cache = [
            'owned_counts'        => ['total' => 2, 'active' => 2, 'upcoming' => 0, 'trouble' => 0],
            'joined_counts'       => ['total' => 0, 'active' => 0, 'approved' => 0, 'upcoming' => 0, 'pending' => 0],
            'affiliates_sitewide' => 0,
            'affiliates_total'    => 0,
            'members'             => ['approved' => 0, 'pending' => 0, 'total' => 0],
            'growth_rates'        => ['owned_per_year' => 0, 'joined_per_year' => 0, 'members_per_day' => 0],
            'categories'          => [],
            'countries_count'     => 0,
        ];

        return $granted === null ? $cache : $cache + ['wishlist_granted' => $granted];
    }

    /** @param list<array<string, mixed>> $steps */
    private function collectiveRun(array $steps): array
    {
        $r = $this->runOne(['layout' => 'owned', 'steps' => array_merge(self::collectiveTables(), $steps)]);
        self::assertNull($r['error']);

        return $r;
    }

    /** @param list<string> $statements */
    private static function readTheWishlist(array $statements): bool
    {
        foreach ($statements as $sql) {
            if (stripos((string) $sql, 'lstr_wishlist') !== false) {
                return true;
            }
        }

        return false;
    }

    public function testOnlyGrantedWishesThatArentHiddenCount(): void
    {
        $r     = $this->collectiveRun([['do' => 'embed', 'embed' => 'collective-stats']]);
        $embed = $r['embeds'][0];

        self::assertStringContainsString('[W:2 granted]', $embed['html']);
        self::assertSame(2, $embed['vars']['luster_wishlist_granted']);
    }

    public function testNoGrantedWishesHidesTheCondition(): void
    {
        $r = $this->collectiveRun([
            ['do' => 'sql', 'sql' => "UPDATE lstr_wishlist SET type = 'wanted'"],
            ['do' => 'embed', 'embed' => 'collective-stats'],
        ]);

        self::assertStringContainsString('[W:0]', $r['embeds'][0]['html']);
        self::assertSame(0, $r['embeds'][0]['vars']['luster_wishlist_granted']);
    }

    public function testTheAddonOffGivesZeroWithoutReadingTheWishlist(): void
    {
        $r = $this->collectiveRun([
            ['do' => 'addon_off', 'key' => 'Wishlist'],
            ['do' => 'trace_from_here'],
            ['do' => 'embed', 'embed' => 'collective-stats'],
        ]);

        self::assertStringContainsString('[W:0]', $r['embeds'][0]['html']);
        self::assertSame(0, $r['embeds'][0]['vars']['luster_wishlist_granted']);
        self::assertFalse(self::readTheWishlist($r['statements']), 'No query reads the wishlist');
    }

    public function testACachedCountNeverShowsWhileTheAddonIsOff(): void
    {
        $r = $this->collectiveRun([
            ['do' => 'collective_stats_cache', 'cache' => self::cache(5)],
            ['do' => 'addon_off', 'key' => 'Wishlist'],
            ['do' => 'trace_from_here'],
            ['do' => 'embed', 'embed' => 'collective-stats', 'vars' => ['luster_cache_ttl' => 3600]],
        ]);

        self::assertStringContainsString('[W:0]', $r['embeds'][0]['html'], 'Not the cached 5');
        self::assertSame(0, $r['embeds'][0]['vars']['luster_wishlist_granted']);
        self::assertFalse(self::readTheWishlist($r['statements']));
    }

    public function testACachedCountIsUsedWhileTheAddonIsOn(): void
    {
        $r = $this->collectiveRun([
            ['do' => 'collective_stats_cache', 'cache' => self::cache(5)],
            ['do' => 'trace_from_here'],
            ['do' => 'embed', 'embed' => 'collective-stats', 'vars' => ['luster_cache_ttl' => 3600]],
        ]);

        self::assertStringContainsString('[W:5 granted]', $r['embeds'][0]['html'], 'The cached number, not a fresh 2');
        self::assertFalse(self::readTheWishlist($r['statements']), 'A cache hit reads nothing');
    }

    public function testACountCachedWhileTheAddonWasOffIsTakenOnceItsBackOn(): void
    {
        $withCache = ['do' => 'embed', 'embed' => 'collective-stats', 'vars' => ['luster_cache_ttl' => 3600]];
        $r = $this->collectiveRun([
            ['do' => 'addon_off', 'key' => 'Wishlist'],
            $withCache,
            ['do' => 'read_collective_stats_cache'],
            ['do' => 'addon_on', 'key' => 'Wishlist'],
            ['do' => 'trace_from_here'],
            $withCache,
        ]);

        self::assertStringContainsString('[W:0]', $r['embeds'][0]['html'], 'Off');
        self::assertArrayHasKey('wishlist_granted', $r['reads'][0]);
        self::assertNull($r['reads'][0]['wishlist_granted'], 'Cached as not counted, not as 0');
        self::assertStringContainsString('[W:2 granted]', $r['embeds'][1]['html'], 'Back on: counted, though the cache is still fresh');
        self::assertTrue(self::readTheWishlist($r['statements']), 'It read the wishlist to count');
    }

    public function testACacheFromBeforeTheCountIsRebuilt(): void
    {
        $r = $this->collectiveRun([
            ['do' => 'collective_stats_cache', 'cache' => self::cache(null)],
            ['do' => 'embed', 'embed' => 'collective-stats', 'vars' => ['luster_cache_ttl' => 3600]],
            ['do' => 'read_collective_stats_cache'],
        ]);

        self::assertStringContainsString('[W:2 granted]', $r['embeds'][0]['html'], 'Counted fresh');
        self::assertSame(2, $r['reads'][0]['wishlist_granted'] ?? null, 'The rebuilt cache has the count');
    }

    public function testThePreviewCountsTheSameWay(): void
    {
        $preview = ['do' => 'collective_stats_preview', 'template' => self::TEMPLATE];
        $r = $this->collectiveRun([
            $preview,
            ['do' => 'sql', 'sql' => "UPDATE lstr_wishlist SET type = 'wanted'"],
            $preview,
            ['do' => 'sql', 'sql' => "UPDATE lstr_wishlist SET type = 'granted'"],
            ['do' => 'addon_off', 'key' => 'Wishlist'],
            $preview,
        ]);

        self::assertStringContainsString('[W:2 granted]', $r['reads'][0], 'Two granted');
        self::assertStringContainsString('[W:0]', $r['reads'][1], 'None granted');
        self::assertStringContainsString('[W:0]', $r['reads'][2], 'The add-on off, though five are granted now');
    }
}
