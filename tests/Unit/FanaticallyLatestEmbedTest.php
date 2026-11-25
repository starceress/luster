<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The latest-listing and latest-joined-listing embeds with $luster_latest_by =
 * 'fanatically' (unit 6-4c), which Fanatically's latest owned and latest joined
 * files set through the compatibility bridge: the newest still-shown listing by
 * Fanatically ID, among one Fanatically site's imported listings.
 *
 * Owned (the harness's Moon 1 and Sun 2, plus three more), all current unless said:
 *   site-a: Sun 2 was Fanatically 1, Moon 1 was 5, Comet 4 (upcoming) was 8
 *   site-b: Star 3 was 9
 *   Native 6: added in Luster, the highest ID and the newest opened date
 * Joined:
 *   site-a: Old 1 was 3, Hidden 2 (not active) was 7, Waiting 3 (pending) was 6
 *   Native Joined 4: added in Luster, the newest joined date
 *
 * Runs the real embeds through Support/member-auth-harness.php.
 */
final class FanaticallyLatestEmbedTest extends TestCase
{
    use RunsMemberAuthHarness;

    /** @return list<array<string, string>> */
    private static function imported(): array
    {
        return [
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_listing_external_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, listing_id INTEGER NOT NULL, source TEXT NOT NULL, external_id TEXT NOT NULL,
                external_slug_or_url TEXT NOT NULL DEFAULT '', metadata_json TEXT NULL, UNIQUE (source, external_id))"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_import_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
                placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
                UNIQUE (source, entity, external_id, placement))"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_joined (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
                category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
                category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL)"],
            ['do' => 'sql', 'sql' => "UPDATE owned SET opened = '2020-01-01'"],
            ['do' => 'sql', 'sql' => "INSERT INTO owned (listingid, subject, url, status, opened) VALUES
                (3, 'The Star FL', 'https://fans.test/star/', 2, '2020-01-01'),
                (4, 'The Comet FL', 'https://fans.test/comet/', 1, '2020-01-01'),
                (6, 'The Native FL', 'https://fans.test/native/', 2, '2026-11-01')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES
                (2, 'fanatically:site-a', '1'), (1, 'fanatically:site-a', '5'), (4, 'fanatically:site-a', '8'), (3, 'fanatically:site-b', '9')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_joined (id, name, url, date_joined, active, status) VALUES
                (1, 'Old Joined', 'https://old.test/', '2020-01-01', 1, 'approved'),
                (2, 'Hidden Joined', 'https://hidden.test/', '2020-01-01', 0, 'approved'),
                (3, 'Waiting Joined', 'https://waiting.test/', '2020-01-01', 1, 'pending'),
                (4, 'Native Joined', 'https://native.test/', '2026-11-01', 1, 'approved')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_import_records (source, entity, external_id, target_id) VALUES
                ('fanatically:site-a', 'joined', '3', 1), ('fanatically:site-a', 'joined', '7', 2), ('fanatically:site-a', 'joined', '6', 3)"],
        ];
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @return list<string> Each embed's HTML.
     */
    private function draw(array $steps): array
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => array_merge(self::imported(), $steps)]);

        self::assertNull($r['error']);
        return array_column($r['embeds'], 'html');
    }

    /** @param array<string, mixed> $vars */
    private static function embed(string $embed, array $vars = []): array
    {
        return ['do' => 'embed', 'embed' => $embed, 'vars' => $vars];
    }

    private static function fanatically(string $embed, string $source): array
    {
        return self::embed($embed, ['luster_latest_by' => 'fanatically', 'luster_fanatically_source' => $source]);
    }

    public function testTheOwnedBoxShowsThatSitesNewestCurrentListingByFanaticallyId(): void
    {
        [$siteA, $siteB, $usual] = $this->draw([
            self::fanatically('latest-listing', 'site-a'),
            self::fanatically('latest-listing', 'site-b'),
            self::embed('latest-listing'),
        ]);

        // Comet was imported last but isn't current, so the one before it: Moon, whose
        // Luster ID is lower than Sun's. Native, added in Luster, never counts.
        self::assertStringContainsString('The Moon FL', $siteA);
        foreach (['The Comet FL', 'The Sun FL', 'The Native FL', 'The Star FL'] as $other) {
            self::assertStringNotContainsString($other, $siteA);
        }
        self::assertStringContainsString('The Star FL', $siteB, "site-b's own");
        self::assertStringNotContainsString('The Moon FL', $siteB);

        self::assertStringContainsString('The Native FL', $usual, 'Without it, the newest opened date, as before');
    }

    public function testWithoutASourceIdTheOnlySiteOrNothing(): void
    {
        [$twoSites, $oneSite] = $this->draw([
            self::fanatically('latest-listing', ''),
            ['do' => 'sql', 'sql' => "DELETE FROM lstr_listing_external_refs WHERE source = 'fanatically:site-b'"],
            self::fanatically('latest-listing', ''),
        ]);

        self::assertStringContainsString('more than one Fanatically site is imported', $twoSites);
        self::assertStringNotContainsString('fl-latest-listing-item', $twoSites, 'No listing at all');
        self::assertStringContainsString('The Moon FL', $oneSite, 'The only site, automatically');
    }

    public function testNoCurrentImportedListingIsTheEmptyBox(): void
    {
        [$html] = $this->draw([
            ['do' => 'sql', 'sql' => 'UPDATE owned SET status = 0 WHERE listingid IN (1, 2)'],
            self::fanatically('latest-listing', 'site-a'),
        ]);

        self::assertStringContainsString('<!-- Luster latest-listing: no current listing imported from this Fanatically site. -->', $html);
        self::assertStringNotContainsString('The Native FL', $html, "Not a fallback to Luster's own latest");
    }

    public function testTheJoinedBoxShowsThatSitesNewestApprovedActiveOne(): void
    {
        [$siteA, $siteB, $usual] = $this->draw([
            self::fanatically('latest-joined-listing', 'site-a'),
            self::fanatically('latest-joined-listing', 'site-b'),
            self::embed('latest-joined-listing'),
        ]);

        // Hidden (7) and Waiting (6) were imported later but aren't shown, so Old (3).
        self::assertStringContainsString('Old Joined', $siteA);
        foreach (['Hidden Joined', 'Waiting Joined', 'Native Joined'] as $other) {
            self::assertStringNotContainsString($other, $siteA);
        }
        self::assertStringContainsString('no active joined listing imported from this Fanatically site', $siteB);
        self::assertStringContainsString('Native Joined', $usual, 'Without it, the newest joined date, as before');
    }

    public function testAnyOtherValueIsLustersOwnOrder(): void
    {
        [$html] = $this->draw([self::embed('latest-listing', ['luster_latest_by' => 'Fanatically', 'luster_fanatically_source' => 'site-a'])]);

        self::assertStringContainsString('The Native FL', $html);
    }
}
