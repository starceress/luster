<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The joined embed with $luster_category_ids, which the compatibility bridge sets for
 * an old Fanatically category link (the category and its children). That's a picked
 * category like ?cat='s: in browse mode it used to count as "nothing picked", so the
 * page drew the category index and hid the listings the link was for.
 *
 * Runs the real public/embed/joined.php and templates/default/joined.php through
 * Support/member-auth-harness.php.
 */
final class JoinedEmbedCategoryByIdsTest extends TestCase
{
    use RunsMemberAuthHarness;

    private const URL = 'https://fans.test/joined.php?category=anime';

    /** @return list<array<string, string>> Anime (1) with a child, Characters (2); Books (3). One joined listing in each. */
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
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_categories (id, name, parent_id) VALUES (1, 'Anime', NULL), (2, 'Characters', 1), (3, 'Books', NULL)"],
            ['do' => 'sql', 'sql' => "INSERT INTO lstr_joined (name, url, category, category_id) VALUES
                ('Moon Joined', 'https://moon.test/', 'Anime', 1),
                ('Star Joined', 'https://star.test/', 'Characters', 2),
                ('Other Joined', 'https://other.test/', 'Books', 3)"],
        ];
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @return list<string> Each embed's HTML.
     */
    private function draw(array $steps): array
    {
        $r = $this->runOne(['layout' => 'owned', 'members' => [], 'steps' => array_merge(self::joinedListings(), $steps)]);

        self::assertNull($r['error']);
        return array_column($r['embeds'], 'html');
    }

    /** @param array<string, mixed> $vars */
    private static function embed(array $vars, string $url = self::URL): array
    {
        return ['do' => 'embed', 'embed' => 'joined', 'vars' => $vars, 'url' => $url];
    }

    private static function assertShowsAnime(string $html, string $label): void
    {
        self::assertStringContainsString('Moon Joined', $html, $label);
        self::assertStringContainsString('Star Joined', $html, $label . ': and its child');
        self::assertStringNotContainsString('Other Joined', $html, $label . ': and nothing else');
    }

    public function testBrowseModeShowsTheLinkedCategoryLikeAPickedOne(): void
    {
        [$linked, $index, $byCat] = $this->draw([
            self::embed(['luster_browse_by_category' => true, 'luster_category_ids' => [1, 2]]),
            self::embed(['luster_browse_by_category' => true], 'https://fans.test/joined.php'),
            self::embed(['luster_browse_by_category' => true], 'https://fans.test/joined.php?cat=Anime'),
        ]);

        self::assertShowsAnime($linked, 'Browse mode with an old category link');
        self::assertStringContainsString('class="fl-category-back"', $linked, 'The back link, not the index');
        self::assertStringNotContainsString('class="fl-category-list"', $linked);
        self::assertStringContainsString('<option value="Anime" selected>', $linked);
        self::assertStringContainsString('<h2 class="fl-cat-heading">Anime (2)</h2>', $linked, "Its count is what's shown, the child's too");

        // Browse mode really is on: with nothing picked, the index and no listings.
        self::assertStringContainsString('class="fl-category-list"', $index);
        self::assertStringNotContainsString('Moon Joined', $index);

        // Luster's own ?cat= in browse mode draws the same navigation.
        self::assertStringContainsString('class="fl-category-back"', $byCat);
        self::assertStringContainsString('<option value="Anime" selected>', $byCat);
    }

    public function testTheDropdownHasTheLinkedCategorySelected(): void
    {
        [$html] = $this->draw([self::embed(['luster_category_ids' => [1, 2]])]);

        self::assertShowsAnime($html, 'The dropdown layout');
        self::assertMatchesRegularExpression('~<option value="Anime" selected>Anime \(\d+\)</option>~', $html, 'picked, with its count');
        self::assertStringNotContainsString('disabled selected', $html, 'No "Choose a category" placeholder');
        self::assertStringNotContainsString('<option value="all" selected', $html);
    }

    /** Renamed to one of ?cat='s words, it's still only a name; its joined rows keep the old one. */
    public function testACategoryRenamedToAllIsStillJustThatCategory(): void
    {
        [$browse, $dropdown] = $this->draw([
            ['do' => 'sql', 'sql' => "UPDATE lstr_categories SET name = 'all' WHERE id = 1"],
            self::embed(['luster_browse_by_category' => true, 'luster_category_ids' => [1, 2]]),
            self::embed(['luster_category_ids' => [1, 2]]),
        ]);

        foreach (['browse' => $browse, 'dropdown' => $dropdown] as $label => $html) {
            self::assertShowsAnime($html, $label);
            self::assertStringNotContainsString('<option value="all" selected', $html, $label . ': All Listings isn\'t picked');
            self::assertStringContainsString('<option value="" disabled selected>', $html, $label . ": 'all' isn't one of the options");
            self::assertStringNotContainsString('All Listings (3)</h2>', $html, $label);
        }
        self::assertStringContainsString('class="fl-category-back"', $browse);
        self::assertStringContainsString('<h2 class="fl-cat-heading">all (2)</h2>', $browse);
    }

    public function testLustersOwnCatStillWinsInBrowseMode(): void
    {
        [$html] = $this->draw([
            self::embed(['luster_browse_by_category' => true, 'luster_category_ids' => [1, 2]], 'https://fans.test/joined.php?cat=Books'),
        ]);

        self::assertStringContainsString('Other Joined', $html);
        self::assertStringNotContainsString('Moon Joined', $html);
        self::assertStringContainsString('<h2 class="fl-cat-heading">Books (1)</h2>', $html);
    }
}
