<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\SqlDumpLoader;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SqlDumpLoader puts its temp prefix on the table a statement makes or fills, and
 * nowhere else. It used to search the whole statement for the table's name, so a
 * fan's answer that mentioned it (`members`, "FROM members") was saved with the
 * prefix in it, with no warning, and a column named like its table was renamed.
 * On SQLite here; the real-database check covers MySQL.
 */
final class SqlDumpLoaderKeepsValuesTest extends TestCase
{
    private const PREFIX = 'lstr_tmp_v_';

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
    private function load(string $sql): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lstr-dump-');
        $this->files[] = $file;
        file_put_contents($file, $sql);

        $loader = new SqlDumpLoader();
        $pdo    = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tables = $loader->load($file, $pdo, self::PREFIX);

        return [$loader, $pdo, array_values($tables)];
    }

    /** @return list<string> */
    private static function tableNames(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    private static function notes(PDO $pdo): array
    {
        return $pdo->query('SELECT note FROM ' . self::PREFIX . 'members ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testAnswersThatMentionTheTableKeepEveryCharacter(): void
    {
        $answers = [
            'I wrote `members` and FROM members in my answer',
            'SELECT * FROM members JOIN members ON 1',
            'INSERT INTO members, then UPDATE members, then CREATE TABLE members',
            "It''s `members` with a quote",
            'Ünïcødé `members` ☆',
        ];
        $values = implode(',', array_map(
            static fn(int $i, string $a): string => "('fan{$i}@example.com','Fan {$i}','{$a}')",
            array_keys($answers),
            $answers,
        ));

        [$loader, $pdo, $tables] = $this->load(
            "CREATE TABLE `members` (`email` TEXT, `name` TEXT, `note` TEXT);\n"
            . "INSERT INTO `members` (`email`,`name`,`note`) VALUES {$values};\n"
        );

        self::assertSame(['members'], $tables);
        self::assertSame(0, $loader->refusedRows());
        self::assertSame(array_map(static fn(string $a): string => str_replace("''", "'", $a), $answers), self::notes($pdo));
    }

    public function testAMultilineInsertKeepsItsValues(): void
    {
        [$loader, $pdo] = $this->load(
            "CREATE TABLE `members` (`email` TEXT, `note` TEXT);\n"
            . "INSERT INTO `members` (`email`, `note`)\nVALUES\n('a@example.com','line one FROM members\nline two `members`'),\n('b@example.com','plain');\n"
        );

        self::assertSame(0, $loader->refusedRows());
        self::assertSame(["line one FROM members\nline two `members`", 'plain'], self::notes($pdo));
    }

    public function testAColumnNamedLikeItsTableKeepsItsName(): void
    {
        [, $pdo] = $this->load(
            "CREATE TABLE `members` (`email` TEXT, `members` TEXT);\n"
            . "INSERT INTO `members` (`email`,`members`) VALUES ('a@example.com','yes');\n"
        );

        $value = $pdo->query('SELECT `members` FROM ' . self::PREFIX . 'members')->fetchColumn();
        self::assertSame('yes', $value);
    }

    public function testATableDefinitionKeepsItsTextDefaults(): void
    {
        [, $pdo] = $this->load(
            "CREATE TABLE `members` (`email` TEXT, `note` TEXT NOT NULL DEFAULT 'from `members`');\n"
            . "INSERT INTO `members` (`email`) VALUES ('a@example.com');\n"
        );

        self::assertSame(['from `members`'], self::notes($pdo));
    }

    public function testReplaceIntoKeepsItsValues(): void
    {
        [$loader, $pdo] = $this->load(
            "CREATE TABLE `members` (`email` TEXT PRIMARY KEY, `note` TEXT);\n"
            . "REPLACE INTO `members` VALUES ('a@example.com','REPLACE INTO `members`');\n"
        );

        self::assertSame(0, $loader->refusedRows());
        self::assertSame(['REPLACE INTO `members`'], self::notes($pdo));
    }

    /** @return array<string, array{string}> */
    public static function tableNameStyles(): array
    {
        return [
            'backticks'      => ['`members`'],
            'no quotes'      => ['members'],
            'double quotes'  => ['"members"'],
            'if not exists'  => ['IF NOT EXISTS `members`'],
        ];
    }

    #[DataProvider('tableNameStyles')]
    public function testTheTableAlwaysGetsThePrefixAndNothingElseIsMade(string $name): void
    {
        $insertName = str_replace('IF NOT EXISTS ', '', $name);

        [$loader, $pdo, $tables] = $this->load(
            "CREATE TABLE {$name} (`email` TEXT, `note` TEXT);\n"
            . "INSERT INTO {$insertName} VALUES ('a@example.com','note');\n"
        );

        self::assertSame(['members'], $tables);
        self::assertSame([self::PREFIX . 'members'], self::tableNames($pdo), 'only the prefixed table exists');
        self::assertSame(0, $loader->refusedRows());
        self::assertSame(['note'], self::notes($pdo));
    }

    public function testAnInsertForATableTheFileNeverMadeStillGoesNowhere(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lstr-dump-');
        $this->files[] = $file;
        file_put_contents($file, "INSERT INTO `members` VALUES ('a@example.com','note');\n");

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE members (email TEXT, note TEXT)');

        $loader = new SqlDumpLoader();
        $loader->load($file, $pdo, self::PREFIX);

        self::assertSame(1, $loader->refusedRows());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM members')->fetchColumn(), 'an unprefixed table is never written to');
    }
}
