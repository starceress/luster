<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Import\EnthusiastImportSource;
use Luster\Import\ImportOptions;
use Luster\Import\ImportResult;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;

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

        $page = $site->browser->get('/public/admin/members/' . (int) $row['listingid']);
        $report->check('Enthusiast: the members page shows them', $page->status === 200 && $page->contains('Moon Fan'), $page->excerpt());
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
