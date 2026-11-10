<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Core\Version;

/** Installs Luster from nothing, through the real wizard. */
final class FreshInstallCheck
{
    public static function run(Report $report, LusterSite $site): void
    {
        $report->section('A brand new install');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $report->check('the install wizard finishes', true);

        $site->logIn();
        $report->check('the new owner can log in', true);

        $run = $site->runMigrations();
        $report->check('the migration page has no errors', $run['errors'] === [], implode(' | ', $run['errors']));
        self::checkEveryMigrationIsRecorded($report, $site);
        self::checkEveryTableMatches($report, $site);
        self::checkNothingWasLogged($report, $site);
    }

    /** Migration 54 only runs once the Wishlist table exists, so it's expected here too. */
    public static function checkEveryMigrationIsRecorded(Report $report, LusterSite $site): void
    {
        $recorded = array_map('intval', array_column($site->rows('SELECT migration_number FROM lstr_migrations'), 'migration_number'));
        $missing  = array_values(array_diff(range(1, Version::LATEST_MIGRATION), $recorded));

        $report->check('every migration up to ' . Version::LATEST_MIGRATION . ' is recorded', $missing === [], 'missing: ' . implode(', ', $missing));
    }

    /**
     * Every table Luster makes has to say which collation it uses. MySQL 8 and MariaDB
     * have different defaults, and joining tables that differ is a hard error on MySQL 8.
     */
    private static function checkEveryTableMatches(Report $report, LusterSite $site): void
    {
        $tables = $site->rows(
            "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_COLLATION AS collation_name
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        );

        $wrong = [];
        foreach ($tables as $table) {
            if ($table['collation_name'] !== 'utf8mb4_unicode_ci' || $table['engine'] !== 'InnoDB') {
                $wrong[] = $table['name'] . ' (' . $table['engine'] . ', ' . $table['collation_name'] . ')';
            }
        }

        $report->check(count($tables) . ' tables are all InnoDB and utf8mb4_unicode_ci', $wrong === [], implode(', ', $wrong));
    }

    public static function checkNothingWasLogged(Report $report, LusterSite $site): void
    {
        $errors = $site->newDatabaseErrors();
        $report->check('no database errors were logged', $errors === [], implode(' | ', array_slice($errors, 0, 12)));
    }
}
