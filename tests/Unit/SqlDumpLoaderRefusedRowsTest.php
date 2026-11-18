<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\SqlDumpLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SqlDumpLoader counts the rows it couldn't load, so the import pages can say so
 * instead of losing them without a word. On SQLite here; the real-database check
 * covers MySQL's own cases (MyISAM keeping the rows before a bad one, INSERT IGNORE).
 */
final class SqlDumpLoaderRefusedRowsTest extends TestCase
{
    private const PREFIX = 'lstr_tmp_t_';

    private const FANS = "CREATE TABLE `fans` (\n  `email` TEXT NOT NULL PRIMARY KEY,\n  `name` TEXT NOT NULL DEFAULT ''\n);\n";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** @return array{0: SqlDumpLoader, 1: PDO, 2: list<string>} */
    private function load(string $sql, ?SqlDumpLoader $loader = null, ?PDO $pdo = null): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lstr-dump-');
        $this->files[] = $file;
        file_put_contents($file, $sql);

        $loader ??= new SqlDumpLoader();
        $pdo    ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tables = $loader->load($file, $pdo, self::PREFIX);

        return [$loader, $pdo, $tables];
    }

    /** @return list<string> */
    private static function emails(PDO $pdo): array
    {
        return $pdo->query('SELECT email FROM ' . self::PREFIX . 'fans ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testAFileThatLoadsWholeCountsNone(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "INSERT INTO `fans` VALUES ('a@x.test','Ann'),('b@x.test','Bo');\n"
            . "INSERT INTO `fans` (`email`, `name`)\nVALUES ('c@x.test','Cy');\n");

        self::assertSame(0, $loader->refusedRows());
        self::assertSame(['a@x.test', 'b@x.test', 'c@x.test'], self::emails($pdo));
    }

    public function testARefusedInsertCountsEveryRowInIt(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "INSERT INTO `fans` VALUES ('a@x.test','Ann');\n"
            . "INSERT INTO `fans` VALUES ('b@x.test','Bo'),('a@x.test','Again'),('c@x.test','Cy');\n"
            . "INSERT INTO `fans` VALUES ('d@x.test','Di');\n");

        self::assertSame(3, $loader->refusedRows(), 'SQLite keeps none of a refused INSERT');
        self::assertSame(['a@x.test', 'd@x.test'], self::emails($pdo), 'the rest still load');
    }

    public function testRowsForATableTheFileNeverMadeAreCounted(): void
    {
        [$loader] = $this->load(self::FANS . "INSERT INTO `elsewhere` VALUES (1),(2),(3);\n");

        self::assertSame(3, $loader->refusedRows());
    }

    public function testInsertsSkippedForSafetyAreCounted(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "INSERT INTO `fans` VALUES ('a@x.test', NOW()),('b@x.test','Bo');\n"
            . "INSERT INTO `fans` VALUES (@who, 'Ann');\n"
            . "INSERT INTO `fans` SELECT 'c@x.test', 'Cy';\n");

        self::assertSame(4, $loader->refusedRows(), 'two rows, one, and one for an INSERT without VALUES');
        self::assertSame([], self::emails($pdo));
    }

    public function testBracketsAndQuotesInsideTextDontCountAsRows(): void
    {
        [$loader] = $this->load(self::FANS
            . "INSERT INTO `fans` VALUES ('a@x.test','Ann (A),(B)');\n"
            . "INSERT INTO `fans` VALUES ('a@x.test','It''s (still), (one)'),('b@x.test','\"(\" and \")\"');\n");

        self::assertSame(2, $loader->refusedRows(), 'the repeated a@x.test refuses two rows');
    }

    public function testEachLoadStartsFromNone(): void
    {
        [$loader] = $this->load(self::FANS . "INSERT INTO `elsewhere` VALUES (1);\n");
        self::assertSame(1, $loader->refusedRows());

        $this->load(str_replace('`fans`', '`other`', self::FANS) . "INSERT INTO `other` VALUES ('a@x.test','Ann');\n", $loader);
        self::assertSame(0, $loader->refusedRows());
    }
}
