<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\CategoryRepo;
use Luster\Tests\Unit\Support\SqliteDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Categories go one level deep: a top-level category and its subcategories. The
 * edit form offers every other top-level category as a parent, and moving one
 * that had subcategories under another made a third level. buildIndentedList()
 * and the pickers built from it only show two, so the subcategories disappeared
 * from them. Making a category its own parent hid it the same way.
 */
final class CategoryRepoDepthTest extends TestCase
{
    private const DDL = "
        CREATE TABLE lstr_categories (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            slug       TEXT    NOT NULL DEFAULT '',
            parent_id  INTEGER NULL,
            source     TEXT    NOT NULL DEFAULT 'custom',
            created_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source, name),
            UNIQUE (source, slug)
        )
    ";

    private CategoryRepo $repo;
    private int $rootA;
    private int $childA;
    private int $rootB;

    protected function setUp(): void
    {
        $this->repo   = new CategoryRepo(SqliteDatabase::make(self::DDL));
        $this->rootA  = $this->repo->add('Root A', 'custom');
        $this->childA = $this->repo->add('Child A', 'custom', $this->rootA);
        $this->rootB  = $this->repo->add('Root B', 'custom');
    }

    /** @return array<string, int|null> name => parent_id, for every custom category */
    private function parents(): array
    {
        $parents = [];
        foreach ($this->repo->getAll() as $cat) {
            $parents[$cat->name] = $cat->parentId;
        }
        ksort($parents);

        return $parents;
    }

    private function assertEveryCategoryIsListed(): void
    {
        $listed = array_map(static fn(array $row): string => $row['name'], $this->repo->buildIndentedList());
        sort($listed);
        $all = array_keys($this->parents());

        self::assertSame($all, $listed, 'every category shows up in the pickers');
    }

    public function testASubcategoryCanMoveUnderAnotherTopLevelCategory(): void
    {
        $this->repo->update($this->childA, 'Child A', 'custom', null, $this->rootB);

        self::assertSame($this->rootB, $this->parents()['Child A']);
        $this->assertEveryCategoryIsListed();
    }

    public function testATopLevelCategoryWithNoSubcategoriesCanMoveUnderAnother(): void
    {
        $this->repo->update($this->rootB, 'Root B', 'custom', null, $this->rootA);

        self::assertSame($this->rootA, $this->parents()['Root B']);
        $this->assertEveryCategoryIsListed();
    }

    public function testACategoryWithSubcategoriesCantGoUnderAnother(): void
    {
        $before = $this->parents();

        try {
            $this->repo->update($this->rootA, 'Root A', 'custom', null, $this->rootB);
            self::fail('A third level was allowed');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Move its subcategories out first', $e->getMessage());
        }

        self::assertSame($before, $this->parents(), 'nothing moved');
        $this->assertEveryCategoryIsListed();
    }

    public function testItCanMoveOnceItsSubcategoriesAreOut(): void
    {
        $this->repo->update($this->childA, 'Child A', 'custom', null, null);
        $this->repo->update($this->rootA, 'Root A', 'custom', null, $this->rootB);

        self::assertSame($this->rootB, $this->parents()['Root A']);
        $this->assertEveryCategoryIsListed();
    }

    public function testACategoryCantBeItsOwnParent(): void
    {
        $before = $this->parents();

        try {
            $this->repo->update($this->rootB, 'Root B', 'custom', null, $this->rootB);
            self::fail('A category was made its own parent');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('its own parent', $e->getMessage());
        }

        self::assertSame($before, $this->parents());
        $this->assertEveryCategoryIsListed();
    }

    public function testSavingWithoutAParentStillWorksForACategoryWithSubcategories(): void
    {
        $this->repo->update($this->rootA, 'Root A Renamed', 'custom', null, null);

        self::assertNull($this->parents()['Root A Renamed']);
        self::assertSame($this->rootA, $this->parents()['Child A']);
        $this->assertEveryCategoryIsListed();
    }
}
