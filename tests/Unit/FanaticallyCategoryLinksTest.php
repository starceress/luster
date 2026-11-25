<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyCategorySlugs;
use Luster\Repositories\CategoryRepo;
use Luster\Repositories\ImportRecordRepo;
use Luster\Support\FanaticallyBridgeResolver;
use Luster\Tests\Unit\Support\SqliteDatabase;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Where an old Fanatically category link leads (FanaticallyBridgeResolver::category()):
 * ?fan_cat= or ?category=, a slug or a Fanatically category number, through the
 * records the Fanatically import saved. And those records going with their category.
 *
 * Two imported sites, each with a category 3 called Anime:
 *   site-a: 3 => Luster 21 (slug 'anime'), 'anime-characters' => 23
 *   site-b: 3 => Luster 22 (slug 'anime'), 'books' => 24
 */
final class FanaticallyCategoryLinksTest extends TestCase
{
    private const DDL = "
        CREATE TABLE lstr_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '');
        CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NULL);
        CREATE TABLE lstr_import_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, entity TEXT NOT NULL, external_id TEXT NOT NULL,
            placement TEXT NOT NULL DEFAULT '', target_id INTEGER NOT NULL, fingerprint TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NULL,
            UNIQUE (source, entity, external_id, placement));
    ";

    private PDO $pdo;
    private CategoryRepo $categories;

    protected function setUp(): void
    {
        $db               = SqliteDatabase::make(self::DDL);
        $this->pdo        = $db->pdo();
        $this->categories = new CategoryRepo($db);
        $this->pdo->exec("INSERT INTO lstr_categories (id, name) VALUES (21, 'Anime'), (22, 'Anime (2)'), (23, 'Characters'), (24, 'Books')");
        self::addLinks($this->pdo);
    }

    private static function addLinks(PDO $pdo): void
    {
        $records = new ImportRecordRepo($pdo);
        $records->save('fanatically:site-a', ImportRecordRepo::CATEGORY, '3', '', 21);
        $records->save('fanatically:site-a', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime'), '', 21);
        $records->save('fanatically:site-a', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime-characters'), '', 23);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY, '3', '', 22);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime'), '', 22);
        $records->save('fanatically:site-b', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('books'), '', 24);
    }

    private function leadsTo(string $value, string $key = ''): ?int
    {
        return FanaticallyBridgeResolver::category($this->pdo, $value, $key);
    }

    public function testASlugOrNumberLeadsToThatSitesCategory(): void
    {
        self::assertSame(21, $this->leadsTo('anime', 'site-a'));
        self::assertSame(22, $this->leadsTo('anime', 'site-b'));
        self::assertSame(21, $this->leadsTo('3', 'site-a'));
        self::assertSame(22, $this->leadsTo('003', 'site-b'), 'Fanatically reads digits as a number');
        self::assertSame(23, $this->leadsTo('anime-characters', 'site-a'));
        self::assertNull($this->leadsTo('books', 'site-a'), "Never another site's");
        self::assertNull($this->leadsTo('Anime', 'site-a'), "A slug is matched exactly, as Fanatically did");
    }

    /** Without LUSTER_FN_SOURCE, every site's links count, and only one category is an answer. */
    public function testWithoutASourceKeyTheSitesHaveToAgree(): void
    {
        self::assertNull($this->leadsTo('anime'), 'Two sites, two categories');
        self::assertNull($this->leadsTo('3'));
        self::assertSame(24, $this->leadsTo('books'), 'Only one site has it');

        (new ImportRecordRepo($this->pdo))->save('fanatically:site-b', ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId('anime-characters'), '', 23);
        self::assertSame(23, $this->leadsTo('anime-characters'), 'Two sites, one category');
    }

    public function testNothingIsNoAnswer(): void
    {
        foreach (['', 'nothing', '99', '0', '000', str_repeat('9', 19)] as $value) {
            self::assertNull($this->leadsTo($value, 'site-a'), "'{$value}'");
        }
        self::assertNull($this->leadsTo('anime', 'not a source id!'), 'A key that isn\'t a valid Source ID');

        $this->pdo->exec('DROP TABLE lstr_import_records');
        self::assertNull($this->leadsTo('anime', 'site-a'), 'Before Migration 115');
    }

    public function testARecordsReadThatFailsThrows(): void
    {
        $pdo = TracingPdo::memory();
        $pdo->exec(str_replace('lstr_categories', 'lstr_unused', self::DDL));
        self::addLinks($pdo);
        $pdo->failOn = '/SELECT DISTINCT target_id/';

        $this->expectException(\PDOException::class);
        FanaticallyBridgeResolver::category($pdo, 'anime', 'site-a');
    }

    /**
     * A deleted category's links go with it, so a new category given the same ID
     * (as some servers do after a restart) isn't where an old link leads.
     */
    public function testADeletedCategorysLinksGoWithIt(): void
    {
        $this->categories->delete(21);

        self::assertNull($this->leadsTo('anime', 'site-a'));
        self::assertNull($this->leadsTo('3', 'site-a'));
        self::assertSame(23, $this->leadsTo('anime-characters', 'site-a'), "Another category's links stay");

        $this->pdo->exec("INSERT INTO lstr_categories (id, name) VALUES (21, 'Something new')");
        self::assertNull($this->leadsTo('anime', 'site-a'), 'The new #21 is nobody\'s old link');
    }
}
