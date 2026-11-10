<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Repositories\CollectiveStatsRepo;
use Luster\Repositories\ListingRepo;

/**
 * Old Enthusiast databases are full of "no date" written as 0000-00-00. Strict MySQL 8
 * refuses to compare a date column with '', so these reads have to be written carefully.
 */
final class DatesCheck
{
    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Old and empty dates');

        // Those dates were saved long ago, so this has to be let in the way it was then.
        $pdo = $site->pdo();
        $pdo->exec("SET SESSION sql_mode = ''");
        $pdo->exec("UPDATE owned SET opened = '2024-03-05' WHERE listingid = " . (int) $ids['listing']);
        foreach (['Zero Date Listing' => "'0000-00-00'", 'No Date Listing' => 'NULL'] as $subject => $opened) {
            $table = 'datecheck_' . ($opened === 'NULL' ? 'none' : 'zero');
            $pdo->exec(
                "CREATE TABLE `{$table}` (`email` VARCHAR(64) NOT NULL DEFAULT '', `name` VARCHAR(128) NOT NULL DEFAULT '',
                 `country` VARCHAR(128) NOT NULL DEFAULT '', `url` VARCHAR(255) DEFAULT NULL, `pending` TINYINT(1) NOT NULL DEFAULT 0,
                 `password` VARCHAR(255) NOT NULL DEFAULT '', `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1,
                 `added` DATE DEFAULT NULL, PRIMARY KEY (`email`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "INSERT INTO owned (dbtable, title, subject, email, url, status, opened, additional)
                 VALUES ('{$table}', '{$subject}', '{$subject}', 'owner@example.com', 'https://example.com/', 1, {$opened}, '')"
            );
        }
        $pdo->exec("SET SESSION sql_mode = DEFAULT");

        $listings = new ListingRepo($site->luster(), $site->config());
        $latest   = $listings->getLatestOpened();
        $report->check('the newest listing skips the empty dates', ($latest[0]->subject ?? '') === EverydayWorkCheck::SUBJECT, 'got: ' . ($latest[0]->subject ?? 'nothing'));

        $stats = new CollectiveStatsRepo($site->luster(), $site->config());
        $last  = $stats->getLastOwnedOpenedDate();
        $report->check('collective stats find the real last opened date', str_starts_with((string) $last, '2024-03-05'), 'got: ' . (string) $last);

        $report->check('growth rates work out', is_array($stats->getGrowthRates(10, 3, 0)));

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }
}
