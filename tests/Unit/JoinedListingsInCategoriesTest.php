<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\JoinedListingRepo;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * JoinedListingRepo::visibleInCategories(): the joined listings an old Fanatically
 * category link shows through the bridge. Matched by the row's own category_id
 * (which a rename doesn't break) or by a name it carries; never through ?cat='s
 * special words.
 */
final class JoinedListingsInCategoriesTest extends TestCase
{
    private const DDL = "
        CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', parent_id INTEGER NULL);
        CREATE TABLE lstr_joined (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, url TEXT NOT NULL, image TEXT NULL,
            category TEXT NOT NULL DEFAULT '', categories_json TEXT NULL, date_joined TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'approved', sort_order INTEGER NOT NULL DEFAULT 0,
            category_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, description TEXT NULL, comments TEXT NULL,
            link_status TEXT NOT NULL DEFAULT 'unchecked', link_checked_at TEXT NULL, link_redirect_url TEXT NULL,
            listed_status TEXT NOT NULL DEFAULT 'unchecked', listed_checked_at TEXT NULL, listed_members_url TEXT NULL);
    ";

    private PDO $pdo;
    private JoinedListingRepo $repo;

    protected function setUp(): void
    {
        $db         = SqliteDatabase::make(self::DDL);
        $this->pdo  = $db->pdo();
        $this->repo = new JoinedListingRepo($db);

        $this->pdo->exec("INSERT INTO lstr_categories (id, name, parent_id) VALUES (1, 'Anime', NULL), (2, 'Characters', 1), (3, 'Books', NULL)");
        $joined = $this->pdo->prepare('INSERT INTO lstr_joined (name, url, category, categories_json, category_id, active) VALUES (?, ?, ?, ?, ?, ?)');
        $joined->execute(['Moon', 'https://moon.test', 'Anime', null, 1, 1]);
        $joined->execute(['Star', 'https://star.test', 'Characters', null, 2, 1]);
        // Books first, Anime second: only its name says so.
        $joined->execute(['Sun', 'https://sun.test', 'Books', '[{"name":"Books","network":"Custom"},{"name":"Anime","network":"Custom"}]', 3, 1]);
        $joined->execute(['Hidden', 'https://hidden.test', 'Anime', null, 1, 0]);
        $joined->execute(['Other', 'https://other.test', 'Books', null, 3, 1]);
    }

    /** @return list<string> */
    private function names(array $ids): array
    {
        return array_map(static fn($fl): string => $fl->name, $this->repo->visibleInCategories($ids)['items']);
    }

    public function testACategoryAndItsChildrenByIdOrByName(): void
    {
        self::assertSame(['Moon', 'Sun', 'Star'], $this->names([1, 2]), 'By category, then name, as the embed lists them');
        self::assertSame('Anime', $this->repo->visibleInCategories([1, 2])['name'], "The first category's name");
        self::assertSame(['Moon', 'Sun'], $this->names([1]));
        self::assertSame(['Other', 'Sun'], $this->names([3]));
    }

    /** A rename doesn't touch joined rows, which keep the old name; their category_id still holds. */
    public function testARenamedCategoryStillHasItsListings(): void
    {
        $this->pdo->exec("UPDATE lstr_categories SET name = 'Anime renamed' WHERE id = 1");

        $found = $this->repo->visibleInCategories([1]);
        self::assertSame(['Moon'], array_map(static fn($fl): string => $fl->name, $found['items']), "Sun's second category is by name only");
        self::assertSame('Anime renamed', $found['name']);
    }

    /** A category named like one of ?cat='s words is still only that category. */
    public function testANameLikeACatWordIsJustAName(): void
    {
        $this->pdo->exec("UPDATE lstr_categories SET name = 'all' WHERE id = 3");

        self::assertSame(['Other', 'Sun'], $this->names([3]));
    }

    public function testNothingIsNothing(): void
    {
        self::assertSame(['name' => '', 'items' => []], $this->repo->visibleInCategories([]));
        self::assertSame(['name' => '', 'items' => []], $this->repo->visibleInCategories([0, -1]));
        self::assertSame([], $this->names([99]));
    }
}
