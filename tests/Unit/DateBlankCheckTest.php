<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Core\Config;
use Luster\Core\Database;
use Luster\Repositories\CollectiveStatsRepo;
use Luster\Repositories\ListingRepo;
use Luster\Tests\Unit\Support\TracingPdo;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * `opened` and `date_joined` are DATE columns, and a strict MySQL 8 session can refuse to
 * compare one with a blank or zero string. SQLite doesn't mind, so this makes it refuse
 * the same way. Each of these reads catches the error and quietly gives a worse answer.
 */
final class DateBlankCheckTest extends TestCase
{
    private const REFUSED_BY_STRICT_MYSQL = "/\\b(?:opened|date_joined)\\s*(?:!=|<>|=)\\s*'/";

    private Config $config;
    private Database $db;

    protected function setUp(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_dates_' . uniqid('', true) . '.php';
        file_put_contents($path, '<?php return ' . var_export(['enth_table_prefix' => ''], true) . ';');
        $this->config = new Config($path);
        unlink($path);

        $pdo = TracingPdo::memory();
        $this->db = new Database($this->config);
        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue($this->db, $pdo);

        $pdo->quiet("CREATE TABLE owned (
            listingid INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', status INTEGER NOT NULL DEFAULT 2, opened TEXT NULL,
            dbtable TEXT NOT NULL DEFAULT '', additional TEXT NOT NULL DEFAULT ''
        )");
        $pdo->quiet('CREATE TABLE lstr_joined (id INTEGER PRIMARY KEY AUTOINCREMENT, active INTEGER NOT NULL DEFAULT 1, date_joined TEXT NULL)');

        // The undated rows go in last, so picking by insertion order gets them first.
        foreach ([['Oldest', "'2020-02-01'"], ['Newest', "'2024-06-15'"], ['Middle', "'2022-03-10'"], ['No date', 'NULL'], ['Blank date', "''"], ['Zero date', "'0000-00-00'"]] as [$title, $opened]) {
            $pdo->quiet("INSERT INTO owned (title, opened) VALUES ('{$title}', {$opened})");
        }

        foreach ([["'2010-01-01'", 0], ["'2021-05-01'", 1], ["'2023-01-01'", 1], ['NULL', 1], ["''", 1], ["'0000-00-00'", 1]] as [$joined, $active]) {
            $pdo->quiet("INSERT INTO lstr_joined (date_joined, active) VALUES ({$joined}, {$active})");
        }

        $pdo->failOn = self::REFUSED_BY_STRICT_MYSQL;
    }

    public function testLatestListingGoesByDateAndSkipsListingsWithNone(): void
    {
        $titles = array_map(static fn($listing): string => $listing->title, (new ListingRepo($this->db, $this->config))->getLatestOpened(10));

        self::assertSame(['Newest', 'Middle', 'Oldest'], $titles);
    }

    public function testTheLastOpenedDateIsARealDate(): void
    {
        self::assertSame('2024-06-15', (new CollectiveStatsRepo($this->db, $this->config))->getLastOwnedOpenedDate());
    }

    public function testOwnedPerYearCountsFromTheEarliestRealDate(): void
    {
        $rates = (new CollectiveStatsRepo($this->db, $this->config))->getGrowthRates(0, 3, 0);

        self::assertEqualsWithDelta($this->threePerYearSince('2020-02-01'), (float) $rates['owned_per_year'], 0.011);
    }

    public function testJoinedPerYearCountsFromTheEarliestRealDate(): void
    {
        $rates = (new CollectiveStatsRepo($this->db, $this->config))->getGrowthRates(0, 0, 3);

        self::assertEqualsWithDelta($this->threePerYearSince('2021-05-01'), (float) $rates['joined_per_year'], 0.011);
    }

    private function threePerYearSince(string $date): float
    {
        $days = max(1, (int) round((time() - (int) strtotime($date)) / 86400));

        return 3 / ($days / 365.25);
    }
}
