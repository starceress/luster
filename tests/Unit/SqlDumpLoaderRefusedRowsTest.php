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

    /** mysqldump --replace writes REPLACE INTO for every row. They used to be skipped without a word. */
    public function testAReplaceDumpLoadsLikeAnInsertOne(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "REPLACE INTO `fans` VALUES ('a@x.test','Ann'),('b@x.test','Bo');\n"
            . "replace into fans (`email`, `name`)\nVALUES ('c@x.test','Cy');\n");

        self::assertSame(0, $loader->refusedRows());
        self::assertSame(['a@x.test', 'b@x.test', 'c@x.test'], self::emails($pdo));
    }

    /** A row the file itself replaces isn't refused: the file says that's how the table ends up. */
    public function testARowTheFileReplacesIsntRefused(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "REPLACE INTO `fans` VALUES ('a@x.test','Ann');\n"
            . "REPLACE INTO `fans` VALUES ('a@x.test','Ann again'),('b@x.test','Bo');\n");

        self::assertSame(0, $loader->refusedRows());
        self::assertSame(['a@x.test' => 'Ann again', 'b@x.test' => 'Bo'], $pdo->query('SELECT email, name FROM ' . self::PREFIX . 'fans ORDER BY email')->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * MySQL's MyISAM keeps the rows before a bad one, and the loader counts what went in
     * from the table's size before it. A REPLACE's own count isn't how much the table
     * grew (a row it replaces counts too, twice on MySQL), so going by that count after
     * a replaced row would count rows that went in as refused.
     */
    public function testAfterAReplaceARefusedInsertStillCountsExactly(): void
    {
        $pdo = new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
            public function exec(string $statement): int|false
            {
                // Like MyISAM: the INSERT with a bad last row keeps the ones before it.
                if (str_contains($statement, "'z@x.test'")) {
                    parent::exec("INSERT INTO lstr_tmp_t_fans VALUES ('c@x.test','Cy'),('d@x.test','Di')");
                    throw new \PDOException('Duplicate entry');
                }
                return parent::exec($statement);
            }
        };

        [$loader] = $this->load(self::FANS
            . "REPLACE INTO `fans` VALUES ('a@x.test','Ann'),('b@x.test','Bo');\n"
            . "REPLACE INTO `fans` VALUES ('a@x.test','Ann again'),('b@x.test','Bo again');\n"
            . "INSERT INTO `fans` VALUES ('c@x.test','Cy'),('d@x.test','Di'),('z@x.test','Bad');\n", null, $pdo);

        self::assertSame(1, $loader->refusedRows(), 'two of the three went in');
        self::assertSame(['a@x.test', 'b@x.test', 'c@x.test', 'd@x.test'], self::emails($pdo));
    }

    public function testOtherWaysOfAddingRowsAreCountedNotRun(): void
    {
        [$loader, $pdo] = $this->load(self::FANS
            . "INSERT DELAYED INTO `fans` VALUES ('a@x.test','Ann'),('b@x.test','Bo');\n"
            . "INSERT LOW_PRIORITY INTO `fans` VALUES ('c@x.test','Cy');\n"
            . "REPLACE `fans` VALUES ('d@x.test','Di');\n"
            . "REPLACE INTO `fans` SELECT 'e@x.test', 'Ed';\n"
            . "REPLACE INTO `fans` VALUES ('f@x.test', NOW());\n");

        self::assertSame(6, $loader->refusedRows(), 'two, one, one, one without VALUES, and one for its function call');
        self::assertSame([], self::emails($pdo));
    }

    public function testEachLoadStartsFromNone(): void
    {
        [$loader] = $this->load(self::FANS . "INSERT INTO `elsewhere` VALUES (1);\n");
        self::assertSame(1, $loader->refusedRows());

        $this->load(str_replace('`fans`', '`other`', self::FANS) . "INSERT INTO `other` VALUES ('a@x.test','Ann');\n", $loader);
        self::assertSame(0, $loader->refusedRows());
    }
}
