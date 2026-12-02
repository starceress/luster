<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\ExtendedStatsRepo;

/**
 * Extended Stats, unit E1, on a real server under the installer's schema: the
 * strict reader's UNION ALL reads under ONLY_FULL_GROUP_BY and strict mode, a real
 * `0000-00-00` join date, and a case-insensitive `country` column holding "france",
 * "France" twice and " FRANCE " (grouped by exact spelling, then merged).
 */
final class ExtendedStatsCheck
{
    /** Noon UTC on 2026-12-02: that day in any site zone within 12 hours of UTC. */
    private const NOW = 1_796_212_800;

    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('Extended Stats: the numbers on a real server');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $pdo = $site->pdo();

        $moon = self::listing($site, 'Moon', 'rdb_stats_moon');
        $sun  = self::listing($site, 'Sun', 'rdb_stats_moon');
        $none = self::listing($site, 'None', 'rdb_stats_gone');
        foreach ([
            ['a@x.test', 'France', '2026-03-03', 0],
            ['b@x.test', 'France', '2026-03-20', 0],
            ['c@x.test', 'france', '2024-02-29', 0],
            ['d@x.test', ' FRANCE ', null, 0],
            ['e@x.test', 'Canada', '2026-12-01', 0],
            ['f@x.test', '', '2026-11-11', 0],
            ['g@x.test', 'Peru', '2026-06-06', 1],
        ] as [$email, $country, $added, $pending]) {
            $pdo->prepare('INSERT INTO `rdb_stats_moon` (email, country, added, pending) VALUES (?, ?, ?, ?)')->execute([$email, $country, $added, $pending]);
        }
        // An old install's zero date, which strict mode won't write.
        $pdo->exec("SET SESSION sql_mode = ''");
        $pdo->exec("INSERT INTO `rdb_stats_moon` (email, country, added, pending) VALUES ('h@x.test', 'Canada', '0000-00-00', 0)");
        $pdo->exec('SET SESSION sql_mode = DEFAULT');

        $report->check(
            "the member table's country column ignores case, so the spelling check means something",
            (int) $site->value("SELECT COUNT(*) FROM `rdb_stats_moon` WHERE country = 'FRANCE'") === 3,
        );

        $stats = new ExtendedStatsRepo($site->luster(), $site->config(), static fn(): int => self::NOW);
        $site->newDatabaseErrors();

        try {
            $growth    = $stats->growth(null, 12);
            $countries = $stats->countries(null);
            $listings  = $stats->listings(null);
        } catch (\Throwable $e) {
            $report->fail('the numbers can be read', get_class($e) . ': ' . $e->getMessage());
            return;
        }

        // Moon and Sun share the table: 7 approved each.
        $report->check(
            'growth adds up, the zero date and the missing one counted as no usable join date',
            $growth['approved'] === 14
                && $growth['approved'] === $growth['baseline'] + array_sum($growth['months']) + $growth['undated']
                && $growth['undated'] === 4 && $growth['baseline'] === 2
                && $growth['months']['2026-03'] === 4 && $growth['months']['2026-12'] === 2,
            json_encode(['approved' => $growth['approved'], 'baseline' => $growth['baseline'], 'undated' => $growth['undated'], 'march' => $growth['months']['2026-03'] ?? null]),
        );
        $report->check(
            'countries are counted by exact spelling and merged: France 4 times per listing, in its most common spelling',
            ($countries['rows'][0] ?? null) === ['country' => 'France', 'count' => 8]
                && $countries['none'] === 2
                && $countries['approved'] === array_sum(array_column($countries['rows'], 'count')) + $countries['elsewhere'] + $countries['none'],
            json_encode($countries['rows']),
        );
        $rows = array_column($listings['rows'], null, 'id');
        $report->check(
            'each listing: the shared table counted for both and marked, the missing one left out',
            ($rows[$moon]['approved'] ?? null) === 7 && ($rows[$moon]['pending'] ?? null) === 1
                && ($rows[$moon]['shared_with'] ?? null) === [$sun] && ($rows[$sun]['approved'] ?? null) === 7
                && ($rows[$none]['state'] ?? null) === ExtendedStatsRepo::NO_STORAGE
                && ($rows[$moon]['newest'] ?? null) === '2026-12-01',
            json_encode($rows),
        );
        $errors = $site->newDatabaseErrors();
        $report->check('with no database errors', $errors === [], implode(' | ', $errors));
    }

    private static function listing(LusterSite $site, string $title, string $table): int
    {
        $site->pdo()->prepare(
            "INSERT INTO owned (title, subject, dbtable, email, url, status, opened, additional)
             VALUES (?, ?, ?, 'owner@example.com', ?, 2, '2010-01-01', '')"
        )->execute([$title, $title, $table, 'https://example.com/' . strtolower($title) . '/']);
        $id = (int) $site->pdo()->lastInsertId();

        if ($table === 'rdb_stats_moon' && $title === 'Moon') {
            // An Enthusiast member table, as an old install has it.
            $site->pdo()->exec(
                "CREATE TABLE `{$table}` (
                    `email` VARCHAR(64) NOT NULL DEFAULT '', `name` VARCHAR(128) NOT NULL DEFAULT '',
                    `country` VARCHAR(128) NOT NULL DEFAULT '', `url` VARCHAR(255) DEFAULT NULL,
                    `pending` TINYINT(1) NOT NULL DEFAULT 0, `password` VARCHAR(255) NOT NULL DEFAULT '',
                    `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1,
                    `added` DATE DEFAULT NULL, PRIMARY KEY (`email`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        return $id;
    }
}
