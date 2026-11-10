<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Import\EnthusiastImportSource;
use Luster\Import\ImportOptions;
use Luster\Import\ImportResult;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\SqlDumpLoader;

/** Runs the real importers from a separate database into a fresh Luster. */
final class ImportCheck
{
    private const MEMBER_TABLE = 'ImportedFans';

    public static function run(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $report->section('Imports');

        $site->useCurrentCode();
        $site->startWebServer();
        $site->runInstaller();
        $site->logIn();

        self::enthusiast($report, $server, $site);
        self::listingAdmin($report, $server, $site);
        self::sqlDumps($report, $site);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    private static function enthusiast(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $name   = $server->createDatabase('enthsource');
        $source = $server->connect($name);
        LegacyTables::enthusiast($source, $name, self::MEMBER_TABLE);

        $adapter = new EnthusiastImportSource();
        $report->check('Enthusiast: the layout is recognized', $adapter->detectSchema($source) === 'enthusiast_unprefixed', $adapter->detectSchema($source));

        $choices = [
            'source'                => 'enthusiast',
            'conflict_strategy'     => 'skip',
            'import_categories'     => '1',
            'import_owned_listings' => '1',
            'import_members'        => '1',
            'import_affiliates'     => '1',
            'import_joined'         => '1',
            '_source_host'          => $server->host,
        ];

        if (self::importAndReport($report, 'Enthusiast', $adapter, $source, $site, $choices) === null) {
            return;
        }

        $row = $site->rows("SELECT listingid, dbtable FROM owned WHERE subject = 'Imported Moons'")[0] ?? null;
        if (!$report->check('Enthusiast: the listing arrives', $row !== null)) {
            return;
        }

        $table = (string) $row['dbtable'];
        $count = (int) $site->value("SELECT COUNT(*) FROM `{$table}`");
        $report->check("Enthusiast: its members arrive in {$table}", $count === 2, "found {$count}");

        // Old servers stored 0000-00-00 for "no date", and a strict server refuses it.
        $added = $site->rows("SELECT added FROM `{$table}` WHERE email = 'moon2@example.com'");
        $report->check(
            'Enthusiast: a member dated 0000-00-00 comes in with no date',
            count($added) === 1 && $added[0]['added'] === null,
            json_encode($added) ?: ''
        );
        $joined = $site->rows("SELECT date_joined FROM lstr_joined WHERE name = 'Somewhere Joined'");
        $report->check(
            'Enthusiast: a joined listing dated 0000-00-00 comes in with no date',
            count($joined) === 1 && $joined[0]['date_joined'] === null,
            json_encode($joined) ?: ''
        );

        $page = $site->browser->get('/public/admin/members/' . (int) $row['listingid']);
        $report->check('Enthusiast: the members page shows them', $page->status === 200 && $page->contains('Moon Fan'), $page->excerpt());
    }

    /**
     * .sql dumps, loaded the way the import wizard loads them. Dumps from old servers
     * hold 0000-00-00 dates, and old servers wrote `date NOT NULL` as defaulting to it.
     * A strict server refuses both, and one refused row loses its whole INSERT, which
     * in a dump is many rows.
     */
    private static function sqlDumps(Report $report, LusterSite $site): void
    {
        $dumps = [
            'zero dates in its rows' => [
                "-- MySQL dump 10.11\n"
                . "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n"
                . "CREATE TABLE `DumpFans` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default '',\n"
                . "  `added` date default NULL,\n  PRIMARY KEY (`email`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
                . "INSERT INTO `DumpFans` VALUES ('one@example.com','Fan One','0000-00-00'),('two@example.com','Fan Two','2009-05-05'),"
                . "('three@example.com','Fan Three','2009-05-00');\n"
                . "CREATE TABLE `joined` (\n  `joinedid` int(10) NOT NULL auto_increment,\n  `subject` varchar(255) NOT NULL default '',\n"
                . "  `added` date default NULL,\n  PRIMARY KEY (`joinedid`)\n) ENGINE=InnoDB DEFAULT CHARSET=latin1;\n"
                . "INSERT INTO `joined` VALUES (1,'First','2010-01-01'),(2,'Second','0000-00-00');\n",
                ['DumpFans' => 3, 'joined' => 2],
            ],
            'a date that defaults to 0000-00-00' => [
                "CREATE TABLE `owned` (\n  `listingid` int(8) NOT NULL auto_increment,\n  `subject` varchar(255) NOT NULL default '',\n"
                . "  `opened` date NOT NULL default '0000-00-00',\n  PRIMARY KEY (`listingid`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
                . "INSERT INTO `owned` VALUES (1,'Old','0000-00-00'),(2,'Newer','2009-05-05');\n",
                ['owned' => 2],
            ],
        ];

        $pdo    = $site->luster()->pdo();
        $prefix = 'lstr_tmp_realdb_';
        $loader = new SqlDumpLoader();
        $before = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

        foreach ($dumps as $label => [$sql, $expected]) {
            $file = (string) tempnam(sys_get_temp_dir(), 'luster-dump-');
            file_put_contents($file, $sql);

            try {
                $loader->load($file, $pdo, $prefix);
                $report->check("SQL dump with {$label}: it loads", true);
                foreach ($expected as $table => $rows) {
                    $found = (int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
                    $report->check("SQL dump with {$label}: every row of {$table} arrives", $found === $rows, "found {$found} of {$rows}");
                }
            } catch (\Throwable $e) {
                $report->fail("SQL dump with {$label}: it loads", get_class($e) . ': ' . $e->getMessage());
            } finally {
                $loader->cleanup(array_keys($expected), $prefix, $pdo);
                unlink($file);
            }

            $after = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $report->check("SQL dump with {$label}: the connection is as strict afterwards as before", $after === $before, "was '{$before}', now '{$after}'");
        }

        // One it refuses partway through leaves the connection as it found it too.
        $file = (string) tempnam(sys_get_temp_dir(), 'luster-dump-');
        file_put_contents($file, "CREATE TABLE `Early` (\n  `id` int NOT NULL\n) ENGINE=MyISAM;\nCREATE TABLE `Unsafe` SELECT 1;\n");
        try {
            $loader->load($file, $pdo, $prefix);
            $report->fail('SQL dump refused partway: it is refused');
        } catch (\RuntimeException $e) {
            $report->check('SQL dump refused partway: it is refused', str_contains($e->getMessage(), 'Unsafe'), $e->getMessage());
        } finally {
            $loader->cleanup(['Early'], $prefix, $pdo);
            unlink($file);
        }

        $after = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $report->check('SQL dump refused partway: the connection is as strict afterwards as before', $after === $before, "was '{$before}', now '{$after}'");
    }

    private static function listingAdmin(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $name   = $server->createDatabase('lasource');
        $source = $server->connect($name);
        LegacyTables::listingAdmin($source);

        $choices = [
            'source'            => 'listing-admin',
            'conflict_strategy' => 'skip',
            'import_categories' => '1',
            'import_listings'   => '1',
            'import_members'    => '1',
            'import_affiliates' => '1',
            'import_joined'     => '1',
        ];

        if (self::importAndReport($report, 'Listing Admin', new ListingAdminImportSource(), $source, $site, $choices) === null) {
            return;
        }

        $row = $site->rows("SELECT listingid, dbtable FROM owned WHERE subject = 'Imported Suns'")[0] ?? null;
        if (!$report->check('Listing Admin: the listing arrives', $row !== null)) {
            return;
        }

        $table = (string) $row['dbtable'];
        $count = (int) $site->value("SELECT COUNT(*) FROM `{$table}`");
        $report->check("Listing Admin: its members arrive in {$table}", $count === 2, "found {$count}");
    }

    /** @param array<string, string> $choices What the owner picked in the wizard. */
    private static function importAndReport(Report $report, string $label, ImportSourceInterface $adapter, \PDO $source, LusterSite $site, array $choices): ?ImportResult
    {
        $target = $site->luster()->pdo();

        try {
            $options = ImportOptions::fromPost($choices);
            $preview = $adapter->preview($source, $target, $options);
            $report->check("{$label}: the preview runs", true);

            // The wizard shows where the members are and asks the owner to confirm it.
            if ($preview->memberConfirmation !== null) {
                $options = ImportOptions::fromPost($choices + ['_member_consent' => $preview->memberConfirmation['fingerprint']]);
            }

            $result = $adapter->run($source, $target, $options);
        } catch (\Throwable $e) {
            $report->fail("{$label}: the import ran", get_class($e) . ': ' . $e->getMessage());
            return null;
        }

        $report->check("{$label}: the import has no errors ({$result->totalImported()} records)", !$result->hasErrors() && $result->totalImported() > 0, $result->toText());

        return $result;
    }
}
