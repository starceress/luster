<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * {affiliates} on the collective stats page: the site-wide affiliates, the same as
 * {affiliates_sitewide} (and $luster_affiliates). Collective -> Templates offers it and
 * its Preview fills it, so the page fills it too.
 */
final class CollectiveStatsAffiliatesTokenTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const TEMPLATE = '[A:{affiliates}|S:{affiliates_sitewide}|T:{affiliates_total}]';

    /** @return list<array<string, mixed>> The collective tables the member harness doesn't have, and some affiliates. */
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
            // Two site-wide ones that count, a hidden site-wide one, and one of a listing's.
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_affiliates (fanlisting_id, name, active) VALUES
                (NULL, 'Moon', 1), (NULL, 'Sun', 1), (NULL, 'Hidden', 0), (1, 'Stars', 1)"],
            ['do' => 'site_setting', 'key' => 'collective_stats_template', 'value' => self::TEMPLATE],
        ];
    }

    public function testThePageFillsAffiliatesWithTheSiteWideCount(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'steps' => array_merge(self::collectiveTables(), [
            ['do' => 'embed', 'embed' => 'collective-stats'],
        ])]);
        self::assertNull($r['error']);

        self::assertStringContainsString('[A:2|S:2|T:3]', $r['embeds'][0]['html']);
        self::assertSame(2, $r['embeds'][0]['vars']['luster_affiliates']);
    }

    public function testThePreviewAndThePageAgree(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'steps' => array_merge(self::collectiveTables(), [
            ['do' => 'collective_stats_preview', 'template' => self::TEMPLATE],
            ['do' => 'embed', 'embed' => 'collective-stats'],
        ])]);
        self::assertNull($r['error']);

        self::assertStringContainsString('[A:2|S:2|T:3]', $r['reads'][0]);
        self::assertStringContainsString('[A:2|S:2|T:3]', $r['embeds'][0]['html']);
    }
}
