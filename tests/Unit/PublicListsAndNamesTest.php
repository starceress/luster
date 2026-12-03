<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use DOMDocument;
use DOMXPath;
use Luster\Addons\Newsfeed\NewsfeedAuthor;
use Luster\Core\Countries;
use Luster\Models\AdminUser;
use Luster\Support\PublicCategoryPresenter;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Star's Dec 2 list of small public fixes:
 *  - Owned (and Past) listings: the category dropdown shows how many listings each has.
 *  - Joined listings, Dropdown View: every listing shows until a category is picked, and
 *    "All Listings" no longer draws a second category dropdown under the first.
 *  - News Feed: a post shows the admin's display name, not their username.
 *  - Countries: England, Scotland, Wales and Northern Ireland are saved as United Kingdom.
 *  - Adoptions: the "nothing to adopt" text is italic like every other empty list.
 */
final class PublicListsAndNamesTest extends TestCase
{
    use RunsMemberAuthHarness;

    private static function xpath(string $html): DOMXPath
    {
        $doc      = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    /** @return list<string> the text of each option in $html's <select name="cat"> elements */
    private static function catOptions(string $html): array
    {
        $texts = [];
        foreach (self::xpath($html)->query('//select[@name="cat"]/option | //select[@name="cat"]/optgroup/option') as $option) {
            $texts[] = trim((string) $option->textContent);
        }

        return $texts;
    }

    // --- Owned: counts in the dropdown

    public function testTheOwnedDropdownShowsEachCategorysCount(): void
    {
        $cats = [
            ['id' => 1, 'name' => 'Anime', 'slug' => 'anime', 'source' => 'custom', 'parent_id' => null, 'parent_name' => null, 'listing_count' => 5],
            ['id' => 2, 'name' => 'Characters', 'slug' => 'characters', 'source' => 'custom', 'parent_id' => 1, 'parent_name' => 'Anime', 'listing_count' => 3],
            ['id' => 3, 'name' => 'Books', 'slug' => 'books', 'source' => 'custom', 'parent_id' => null, 'parent_name' => null, 'listing_count' => 2],
        ];

        // 7 listings on the site in all; this page's status has 6 of them.
        $html = PublicCategoryPresenter::renderOwned($cats, 0, '/owned.php', false, false, false, false, 7, dropdownAllCount: 6)['html'];

        self::assertSame(['All (6)', 'All Anime (5)', 'Characters (3)', 'Books (2)'], self::catOptions($html));
    }

    public function testTheOwnedDropdownsAllCountsOnlyThisPagesStatus(): void
    {
        // Moon is current, Sun is upcoming; both are in Anime. The current page's All shows
        // one listing, so it says 1, not the site's 2.
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => [
            ['do' => 'sql', 'sql' => "CREATE TABLE IF NOT EXISTS lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', slug TEXT NOT NULL DEFAULT '', source TEXT NOT NULL DEFAULT 'custom', parent_id INTEGER NULL)"],
            ['do' => 'sql', 'sql' => 'CREATE TABLE IF NOT EXISTS lstr_listing_categories (fanlisting_id INTEGER NOT NULL, category_id INTEGER NOT NULL)'],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_categories (id, name, slug) VALUES (1, 'Anime', 'anime')"],
            ['do' => 'sql', 'sql' => 'INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (1, 1), (2, 1)'],
            ['do' => 'sql', 'sql' => 'UPDATE owned SET status = 1 WHERE listingid = 2'],
            ['do' => 'embed', 'embed' => 'owned', 'url' => 'https://fans.test/owned.php'],
        ]]);

        self::assertNull($r['error']);
        $options = self::catOptions($r['embeds'][0]['html']);
        self::assertContains('All (1)', $options, implode(' | ', $options));
        self::assertContains('Anime (1)', $options);
    }

    // --- Joined: Dropdown View starts on All, with one dropdown

    /** @return list<array<string, string>> two categories, one joined listing in each */
    private static function joinedListings(): array
    {
        return [
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL)"],
            ['do' => 'sql', 'sql' => "CREATE TABLE lstr_joined (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
                category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
                category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
                link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
                listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_categories (id, name) VALUES (1, 'Anime'), (2, 'Books')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_joined (name, url, category, category_id) VALUES
                ('Moon Joined', 'https://moon.test/', 'Anime', 1), ('Book Joined', 'https://book.test/', 'Books', 2)"],
        ];
    }

    /** @return list<string> each embed's HTML */
    private function drawJoined(array $embeds): array
    {
        $steps = [];
        foreach ($embeds as [$vars, $url]) {
            $steps[] = ['do' => 'embed', 'embed' => 'joined', 'vars' => $vars, 'url' => $url];
        }
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => array_merge(self::joinedListings(), $steps)]);
        self::assertNull($r['error']);

        return array_column($r['embeds'], 'html');
    }

    public function testJoinedDropdownViewShowsEveryListingWithOneDropdown(): void
    {
        [$fresh, $allPicked, $oldShowAll, $oldDefault] = $this->drawJoined([
            [[], 'https://fans.test/joined.php'],
            [[], 'https://fans.test/joined.php?cat=all'],
            [['luster_category' => 'all'], 'https://fans.test/joined.php'],
            [['luster_show_all_by_default' => true], 'https://fans.test/joined.php'],
        ]);

        foreach (['a fresh visit' => $fresh, '?cat=all' => $allPicked, 'an old Show All snippet' => $oldShowAll, 'an old Show All By Default snippet' => $oldDefault] as $label => $html) {
            self::assertStringContainsString('Moon Joined', $html, $label);
            self::assertStringContainsString('Book Joined', $html, $label);
            self::assertSame(1, self::xpath($html)->query('//select[@name="cat"]')->length, $label . ': one dropdown');
            self::assertSame('All Listings (2)', trim((string) self::xpath($html)->query('//select[@name="cat"]/option[@selected]')->item(0)?->textContent), $label);
        }
        self::assertSame(['All Listings (2)', 'Anime (1)', 'Books (1)'], self::catOptions($fresh), 'counts for each category');
    }

    public function testJoinedPickingACategoryStillShowsOnlyThatCategory(): void
    {
        [$anime] = $this->drawJoined([[[], 'https://fans.test/joined.php?cat=Anime']]);

        self::assertStringContainsString('Moon Joined', $anime);
        self::assertStringNotContainsString('Book Joined', $anime);
    }

    public function testJoinedListViewStillStartsOnItsCategoryIndex(): void
    {
        [$index, $all] = $this->drawJoined([
            [['luster_browse_by_category' => true], 'https://fans.test/joined.php'],
            [['luster_browse_by_category' => true], 'https://fans.test/joined.php?cat=all'],
        ]);

        self::assertStringNotContainsString('Moon Joined', $index, 'the index, no listings yet');
        self::assertStringContainsString('Moon Joined', $all);
        self::assertSame(1, self::xpath($all)->query('//select[@name="cat"]')->length, 'List View keeps its one dropdown on All');
    }

    public function testTheEmbedWizardNoLongerOffersShowAll(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/admin.js');

        self::assertStringNotContainsString("['all','Show All']", $js);
        self::assertStringNotContainsString('show_all_by_default', $js);
    }

    // --- News Feed authors

    private static function admin(int $id, string $username, ?string $displayName): AdminUser
    {
        return AdminUser::fromRow([
            'id' => $id, 'username' => $username, 'email' => $username . '@example.com', 'display_name' => $displayName,
            'password' => '', 'failed_attempts' => 0, 'last_login' => null, 'created_at' => '', 'updated_at' => '',
        ]);
    }

    public function testBothNewsFeedsShowTheAdminsNameInTheBuiltInLayout(): void
    {
        // No saved template, so feed.php draws them. The site's Owner Name is "Owner".
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => [
            ['do' => 'sql', 'sql' => "CREATE TABLE IF NOT EXISTS lstr_newsfeed (id INTEGER PRIMARY KEY AUTOINCREMENT, fanlisting_id INTEGER NULL, title TEXT NOT NULL, body TEXT NOT NULL, category TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '', posted_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_admin_users (id, username, email, display_name, password) VALUES (1, 'starlogin', 'star@x.test', 'Star', '')"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_newsfeed (fanlisting_id, title, body, author, posted_at) VALUES
                (1, 'Moon news', 'Hello', 'starlogin', '2026-12-01 10:00:00'),
                (1, 'Old news', 'Hi', '', '2026-11-01 10:00:00'),
                (NULL, 'Site news', 'Hey', 'starlogin', '2026-12-01 10:00:00')"],
            ['do' => 'embed', 'embed' => 'newsfeed', 'url' => 'https://fans.test/news.php'],
            ['do' => 'embed', 'embed' => 'collective-newsfeed', 'url' => 'https://fans.test/news.php'],
        ]]);

        self::assertNull($r['error']);
        $authors = static function (string $html): array {
            $names = [];
            foreach (self::xpath($html)->query('//*[contains(@class, "fl-newsfeed-author")]') as $node) {
                $names[] = trim((string) $node->textContent);
            }
            return $names;
        };
        self::assertSame(['Star', 'Owner'], $authors($r['embeds'][0]['html']), 'listing feed: the admin\x27s name, and the Owner Name for a post with none');
        self::assertSame(['Star'], $authors($r['embeds'][1]['html']), 'collective feed');
    }

    public function testANewPostGoesUnderTheDisplayNameThenTheOwnerNameThenTheUsername(): void
    {
        self::assertSame('Star', NewsfeedAuthor::forPoster('Star', 'Site Owner', 'starlogin'));
        self::assertSame('Site Owner', NewsfeedAuthor::forPoster('  ', 'Site Owner', 'starlogin'));
        self::assertSame('starlogin', NewsfeedAuthor::forPoster('', '', 'starlogin'));
    }

    public function testAnOlderPostSavedUnderAUsernameShowsThatAdminsName(): void
    {
        $admins = [self::admin(1, 'starlogin', 'Star'), self::admin(2, 'moonlogin', null)];

        self::assertSame('Star', NewsfeedAuthor::shown('starlogin', $admins, 'Site Owner'));
        self::assertSame('Site Owner', NewsfeedAuthor::shown('moonlogin', $admins, 'Site Owner'), 'no display name: the Owner Name');
        self::assertSame('A Guest Writer', NewsfeedAuthor::shown('A Guest Writer', $admins, 'Site Owner'), 'anything else as saved');
        self::assertSame('', NewsfeedAuthor::shown('', $admins, 'Site Owner'));
    }

    // --- United Kingdom

    public function testThePartsOfTheUnitedKingdomBecomeUnitedKingdom(): void
    {
        foreach (['England', 'scotland', ' WALES ', "Northern  Ireland"] as $part) {
            self::assertSame('United Kingdom', Countries::canonical($part), $part);
        }
        foreach (['United Kingdom', 'Canada', '', 'New England', 'Ireland'] as $other) {
            self::assertSame($other, Countries::canonical($other), $other);
        }
    }

    public function testAQueuedCountryFromBeforeMigration121IsSavedAsUnitedKingdom(): void
    {
        // A request queued as "Wales" before the upgrade, approved after the member was
        // changed to United Kingdom: it mustn't put Wales back.
        foreach (['owned', 'enth'] as $layout) {
            $r = $this->runOne([
                'layout'  => $layout,
                'members' => [['email' => 'a@x.test', 'name' => 'Fan', 'country' => 'United Kingdom', 'listing' => 1]],
                'steps'   => [
                    ['do' => 'queue', 'changes' => ['name' => 'Renamed Fan', 'country' => 'Wales']],
                    ['do' => 'approve'],
                ],
            ]);

            self::assertNull($r['error'], $layout);
            self::assertSame('Renamed Fan', $r['members'][1][0]['name'], $layout);
            self::assertSame('United Kingdom', $r['members'][1][0]['country'], $layout);
            self::assertSame([], $r['queue'], $layout . ': the request is done');
        }
    }

    public function testMigration121ChangesTheSameFourNames(): void
    {
        $migrate = (string) file_get_contents(dirname(__DIR__, 2) . '/public/migrate/index.php');
        $block   = substr($migrate, (int) strpos($migrate, '// --- Migration 121:'));

        self::assertSame(1, preg_match('/\$ukParts\s*=\s*\[([^\]]*)\]/', $block, $m));
        self::assertSame(Countries::UK_PARTS, array_map(static fn(string $s): string => trim($s, " '"), explode(',', $m[1])));
    }

    public function testEveryMemberImporterSavesTheUnitedKingdom(): void
    {
        foreach (['BellaBuffs', 'Enthusiast', 'Fanatically', 'ListingAdmin'] as $source) {
            $code = (string) file_get_contents(dirname(__DIR__, 2) . "/src/Import/{$source}ImportSource.php");
            self::assertStringContainsString('Countries::canonical(', $code, $source);
        }
        self::assertStringContainsString('Countries::canonical(', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Import/MemberFileImport.php'));
    }

    // --- Adoptions

    public function testNothingToAdoptIsShownLikeEveryOtherEmptyList(): void
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => [
            ['do' => 'sql', 'sql' => 'UPDATE lstr_fanlisting_settings SET for_adoption = 0'],
            ['do' => 'embed', 'embed' => 'adopt', 'url' => 'https://fans.test/adopt.php'],
        ]]);

        self::assertNull($r['error']);
        $empty = self::xpath($r['embeds'][0]['html'])->query('//p[contains(., "No listings are currently available for adoption.")]');
        self::assertSame(1, $empty->length, 'the message is there');
        self::assertSame('fl-empty', $empty->item(0)?->getAttribute('class'));
    }
}
