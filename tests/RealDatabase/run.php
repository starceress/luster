<?php

declare(strict_types=1);

/*
 The real-database check.

 The tests in tests/Unit use a small stand-in database (SQLite), so they can't tell
 us whether Luster works on real MySQL or MariaDB. This does: it makes throwaway
 Luster sites, puts them on a real server, and uses them the way an owner would.

 GitHub runs it on every push, on Linux, against real MySQL 8 and MariaDB. Linux is
 the point as much as MySQL is: there, `Members` and `members` are two different
 tables, which never happens on Windows.

 To run it yourself, give it a database login that has a password and is allowed to
 create databases named luster_realdb_...

   LUSTER_REALDB_USER=name LUSTER_REALDB_PASS=secret php tests/RealDatabase/run.php

 Also LUSTER_REALDB_HOST and LUSTER_REALDB_PORT if they aren't 127.0.0.1 and 3306.

 It's safe to run: the sites are copies in the system's temp folder, your
 config/app.php is left out of them, the databases are new ones it drops again
 afterwards, and no email can leave the machine.
*/

use Luster\Tests\RealDatabase\AddonsSwitchedOffCheck;
use Luster\Tests\RealDatabase\AdminSessionUpgradeCheck;
use Luster\Tests\RealDatabase\AdminSearchCheck;
use Luster\Tests\RealDatabase\AutoLinkCheckCheck;
use Luster\Tests\RealDatabase\BackupCheck;
use Luster\Tests\RealDatabase\BulkEmailOrderCheck;
use Luster\Tests\RealDatabase\CapitalsCheck;
use Luster\Tests\RealDatabase\CategoryDepthCheck;
use Luster\Tests\RealDatabase\ChangeTablePrefixCheck;
use Luster\Tests\RealDatabase\CompatBridgesCheck;
use Luster\Tests\RealDatabase\CountryCleanupCheck;
use Luster\Tests\RealDatabase\DatabaseServer;
use Luster\Tests\RealDatabase\DatesCheck;
use Luster\Tests\RealDatabase\EmailChangesCheck;
use Luster\Tests\RealDatabase\EverydayWorkCheck;
use Luster\Tests\RealDatabase\ExtendedStatsCheck;
use Luster\Tests\RealDatabase\FreshInstallCheck;
use Luster\Tests\RealDatabase\ImportCheck;
use Luster\Tests\RealDatabase\JoinFormGateCheck;
use Luster\Tests\RealDatabase\JoinRulesUpgradeCheck;
use Luster\Tests\RealDatabase\KimMenuUpgradeCheck;
use Luster\Tests\RealDatabase\ListingWordingUpgradeCheck;
use Luster\Tests\RealDatabase\LusterSite;
use Luster\Tests\RealDatabase\OwnListingsCheck;
use Luster\Tests\RealDatabase\PageDataCheck;
use Luster\Tests\RealDatabase\PagesCheck;
use Luster\Tests\RealDatabase\Report;
use Luster\Tests\RealDatabase\ScheduledChecksCheck;
use Luster\Tests\RealDatabase\TemplateContractsCheck;
use Luster\Tests\RealDatabase\TemplateReportCheck;
use Luster\Tests\RealDatabase\UpgradeCheck;
use Luster\Tests\RealDatabase\WishlistWatcherCheck;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

$report = new Report();
$work   = str_replace('\\', '/', sys_get_temp_dir()) . '/luster-realdb-' . bin2hex(random_bytes(4));
mkdir($work, 0777, true);

$server = null;
$sites  = [];

try {
    $server = DatabaseServer::fromEnvironment();
    $server->waitUntilReady();
    echo 'Database server: ' . $server->describe() . PHP_EOL;

    $newSite = static function (string $label) use (&$sites, $server, $work): LusterSite {
        return $sites[] = new LusterSite($server, $work, $label);
    };

    $main = $newSite('main');
    FreshInstallCheck::run($report, $main);
    $ids = EverydayWorkCheck::run($report, $main);
    EmailChangesCheck::run($report, $main);
    DatesCheck::run($report, $main, $ids);
    $ids = CapitalsCheck::run($report, $server, $main, $ids);
    PagesCheck::run($report, $main, $ids);
    PageDataCheck::run($report, $main, $ids);
    ScheduledChecksCheck::run($report, $server, $main, $ids);
    AutoLinkCheckCheck::run($report, $server, $main);
    AddonsSwitchedOffCheck::run($report, $main, $ids);
    JoinFormGateCheck::run($report, $main, $ids);
    TemplateContractsCheck::run($report, $main, $ids);
    CompatBridgesCheck::run($report, $main, $ids);
    ImportCheck::run($report, $server, $newSite('imports'));
    BackupCheck::run($report, $server, $newSite('backups'));
    JoinRulesUpgradeCheck::run($report, $newSite('rulesupgrade'));
    KimMenuUpgradeCheck::run($report, $newSite('kimmenu'));
    ListingWordingUpgradeCheck::run($report, $newSite('wording'));
    $watcherSite = $newSite('watcher');
    WishlistWatcherCheck::run($report, $server, $main, $watcherSite);
    OwnListingsCheck::run($report, $main, $watcherSite);
    ChangeTablePrefixCheck::run($report, $server, $newSite('prefix'));
    ExtendedStatsCheck::run($report, $newSite('stats'));
    TemplateReportCheck::run($report, $server, $newSite('templatereport'));
    CategoryDepthCheck::run($report, $newSite('categories'));
    AdminSessionUpgradeCheck::run($report, $newSite('adminsessions'));
    BulkEmailOrderCheck::run($report, $newSite('bulkorder'));
    AdminSearchCheck::run($report, $newSite('search'));
    CountryCleanupCheck::run($report, $newSite('countries'));

    foreach (UpgradeCheck::STARTING_POINTS as $label => $gitRef) {
        UpgradeCheck::run($report, $newSite('from' . $label), $gitRef, $label);
    }
} catch (Throwable $e) {
    $report->fail('The check stopped early', get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($sites as $site) {
        $site->stopWebServer();
    }
    if ($server !== null) {
        $server->dropDatabases();
    }

    // Give Windows a moment to let go of the server's files.
    usleep(500_000);
    LusterSite::removeFolder($work);
}

exit($report->finish());
