<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Addons\Kim\KimAddon;
use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Controllers\Admin\ImportController;
use Luster\Core\Application;
use Luster\Core\Database;
use Luster\Core\View;
use Luster\Import\AddonAutoInstaller;
use Luster\Import\BellaBuffsImportSource;
use Luster\Import\CodeSortImportSource;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\FanUpdateImportSource;
use Luster\Import\ImportKeeps;
use Luster\Import\ImportLocks;
use Luster\Import\ImportOptions;
use Luster\Import\ImportReport;
use Luster\Import\ImportResult;
use Luster\Import\ImportRuns;
use Luster\Repositories\ImportRunRepo;
use Luster\Import\TemplateCoverage;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\ImportPreview;
use Luster\Import\MatchesAddresses;
use Luster\Import\SourceConnection;
use Luster\Import\SqlDumpLoader;
use Luster\Import\TemplateRescueScope;
use Luster\Import\WritesMembers;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\FieldRepo;
use Luster\Repositories\ImportRecordRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\TemplateRevisionRepo;
use Luster\Support\FanaticallyBridgeResolver;
use Luster\Support\MemberAddressHandover;
use Luster\Support\MemberAddressLock;
use Luster\Support\MemberTableClaims;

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
        self::bellaBuffs($report, $site);
        self::listingAdmin($report, $server, $site);
        self::sqlDumps($report, $site);
        self::importMembers($report, $site);
        self::importMembersChoices($report, $site);
        self::fanatically($report, $server, $site);
        self::fanaticallyChecks($report, $server, $site);
        self::previewMatchesRun($report, $server, $site);
        self::fanaticallyBridge($report, $site);
        self::fanaticallyTemplates($report, $server, $site);
        self::fanaticallyOrigins($report, $server, $site);
        self::sourcePages($report, $server, $site);
        self::errorText($report, $server, $site);
        self::importRuns($report, $server, $site);
        self::connectionPort($report, $server, $site);

        FreshInstallCheck::checkNothingWasLogged($report, $site);
    }

    /**
     * The Connect step's Port box. Every database importer connects on the port it's
     * given, the real Connect page passes it on (in the Port box, or on the end of the
     * host the way Enthusiast saves it), and blank boxes reach Luster's own database on
     * Luster's own port. The check's server can be on 3306, so a wrong port is tried too,
     * to show the port is really used.
     */
    private static function connectionPort(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $name   = $server->createDatabase('portcheck');
        $source = $server->connect($name);
        LegacyTables::enthusiast($source, $name, self::MEMBER_TABLE);
        $login = ['host' => $server->host, 'port' => $server->port, 'name' => $name, 'user' => $server->user, 'pass' => $server->password];

        $adapters = [new EnthusiastImportSource(), new ListingAdminImportSource(), new FanaticallyImportSource(), new FanUpdateImportSource(), new CodeSortImportSource()];
        foreach ($adapters as $adapter) {
            $what = "Port box: {$adapter->getName()} connects on port {$server->port}";
            try {
                $reached = (string) $adapter->openConnection($login)->query('SELECT DATABASE()')->fetchColumn();
                $report->check($what, $reached === $name, $reached);
            } catch (\Throwable $e) {
                $report->fail($what, $e->getMessage());
            }
        }

        // Nothing listens on port 1. ("localhost" on Linux goes through the socket file
        // and never uses a port, so there's nothing to show there.)
        if (strtolower($server->host) !== 'localhost') {
            $wrong = (new FanUpdateImportSource())->testConnection(['port' => 1] + $login);
            $report->check('Port box: a wrong port is the one tried, and fails', $wrong !== null, 'it connected anyway');
        }

        $boxes = [
            'db_host' => $server->host,
            'db_port' => (string) $server->port,
            'db_name' => $name,
            'db_user' => $server->user,
            'db_pass' => $server->password,
        ];
        $test = static function (array $boxes) use ($site): array {
            $page = $site->browser->post('/public/admin/import/enthusiast/test-connection', $boxes);
            return (array) (json_decode($page->body, true) ?? ['ok' => false, 'message' => $page->excerpt()]);
        };

        $site->browser->get('/public/admin/import/enthusiast/connect');
        $answer = $test($boxes);
        $report->check('Port box: Test Connection uses it', ($answer['ok'] ?? false) === true, (string) ($answer['message'] ?? ''));

        // "localhost" on another port: on Linux PDO would use the socket file, which has no
        // port, so it has to go over the network to reach this server. (GitHub runs this on
        // port 3307 for that; on 3306 the socket is the usual server, nothing to show.)
        if ($server->port !== SourceConnection::DEFAULT_PORT && in_array($server->host, ['127.0.0.1', 'localhost'], true)) {
            $what = "Port box: localhost on port {$server->port} reaches this server";
            try {
                $reached = (string) (new EnthusiastImportSource())->openConnection(['host' => 'localhost'] + $login)->query('SELECT DATABASE()')->fetchColumn();
                $report->check($what, $reached === $name, $reached);
            } catch (\Throwable $e) {
                $report->fail($what, $e->getMessage());
            }
            $answer = $test(['db_host' => 'localhost'] + $boxes);
            $report->check("Port box: Test Connection with localhost on port {$server->port}", ($answer['ok'] ?? false) === true, (string) ($answer['message'] ?? ''));
        }
        $answer = $test(['db_host' => $server->host . ':' . $server->port, 'db_port' => ''] + $boxes);
        $report->check('Port box: a port on the end of the host works too', ($answer['ok'] ?? false) === true, (string) ($answer['message'] ?? ''));
        $answer = $test(['db_host' => '', 'db_port' => '', 'db_name' => '', 'db_user' => '', 'db_pass' => '']);
        $report->check("Port box: blank boxes reach Luster's own database on its own port", ($answer['ok'] ?? false) === true, (string) ($answer['message'] ?? ''));

        // Through the real steps: Connect saves it, and the Preview says where it read.
        $site->browser->get('/public/admin/import/enthusiast/connect');
        $page = $site->browser->post('/public/admin/import/enthusiast/connect', ['_conn_mode' => 'live'] + $boxes);
        $report->check('Port box: Connect goes on to Options', str_contains($page->url, '/admin/import/enthusiast/options'), $page->url . ' ' . $page->excerpt());
        $page  = $site->browser->get('/public/admin/import/enthusiast/preview');
        $label = SourceConnection::label($login);
        $report->check("Port box: the Preview names {$label}", $page->contains('<span style="color:var(--text-dim)">&mdash;</span>') && $page->contains(View::e($label)), $page->excerpt());
        // Unit 7-6b: and says what it reads, by kind of host only.
        $report->check('Port box: the Preview reads the old database as it is now', $page->contains('The old database as it is now, on '), $page->excerpt());

        // Blank boxes: Connect puts Luster's own login in, and the Preview says it reads
        // Luster's own database (not a live one on this server).
        $site->browser->get('/public/admin/import');
        $site->browser->get('/public/admin/import/enthusiast/connect');
        $site->browser->post('/public/admin/import/enthusiast/connect', ['_conn_mode' => 'live', 'db_host' => '', 'db_port' => '', 'db_name' => '', 'db_user' => '', 'db_pass' => '']);
        $page = $site->browser->get('/public/admin/import/enthusiast/preview');
        $report->check(
            "Port box: with blank boxes the Preview reads Luster's own database",
            $page->contains(View::e("The old tables in Luster's own database, as they are now")) && !$page->contains('The old database as it is now'),
            $page->excerpt()
        );

        // Leaving through the import page forgets the login, as an owner's Back does.
        $site->browser->get('/public/admin/import');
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

        // C20: its Enthusiast number is saved with it, for the bridge's old pages.
        $number = (string) $source->query("SELECT listingid FROM `owned` WHERE subject = 'Imported Moons'")->fetchColumn();
        $links  = $site->rows("SELECT external_id, listing_id FROM lstr_listing_external_refs WHERE source = 'enthusiast'");
        $report->check(
            "Enthusiast: the listing's Enthusiast number is saved with it",
            count($links) === 1 && (string) $links[0]['external_id'] === $number && (int) $links[0]['listing_id'] === (int) $row['listingid'],
            json_encode($links) ?: ''
        );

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

        self::enthusiastMemberLock($report, $site, $source, $choices, (int) $row['listingid'], $table);
        self::enthusiastNumberMarks($report, $site, $source, $choices, (int) $row['listingid'], $number);
    }

    /**
     * C20: the two marks an Enthusiast number can get instead of a link, on a real,
     * strict server. A listing the import refuses (its table is one of Luster's own)
     * is marked not imported. A number an earlier import saved for another listing
     * (another install's, here a made-up #999999) becomes two listings and stays one.
     * Everything is put back afterwards.
     *
     * @param array<string, string> $choices
     */
    private static function enthusiastNumberMarks(Report $report, LusterSite $site, \PDO $source, array $choices, int $listingId, string $number): void
    {
        $choices = ['source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', '_source_host' => $choices['_source_host']];
        $source->exec("INSERT INTO `owned` (dbserver, dbuser, dbpassword, dbdatabase, dbtable, title, subject, email, url, catid, additional,
                                            emailsignup, emailapproved, emailupdate, emaillostpass, listtemplate, opened, status)
                       VALUES ('localhost', 'old', 'old', DATABASE(), 'lstr_admin_users', 'Refused', 'Refused Listing', 'owner@example.com',
                               'https://example.com/refused/', '1', '', '', '', '', '', '', '2024-01-01', 2)");
        $refused = (string) $source->lastInsertId();
        $marks   = static fn(): array => $site->rows(
            "SELECT external_id, listing_id, external_slug_or_url FROM lstr_listing_external_refs WHERE source = 'enthusiast' ORDER BY external_id"
        );

        try {
            $site->pdo()->prepare("UPDATE lstr_listing_external_refs SET listing_id = 999999 WHERE source = 'enthusiast' AND external_id = ?")->execute([$number]);
            $result = self::runAsImportPage(new EnthusiastImportSource(), $source, $site, $choices);
            $rows   = $marks();
            $byNumber = array_column($rows, null, 'external_id');
            $report->check(
                'Enthusiast: a refused listing is marked not imported, and a number another import saved becomes two listings',
                ($byNumber[$refused]['external_slug_or_url'] ?? '') === EnthusiastImportSource::LINK_NOT_IMPORTED
                    && (int) ($byNumber[$refused]['listing_id'] ?? -1) === 0
                    && ($byNumber[$number]['external_slug_or_url'] ?? '') === EnthusiastImportSource::LINK_TWO_LISTINGS
                    && (int) ($byNumber[$number]['listing_id'] ?? -1) === 0
                    && str_contains($result->toText(), "Enthusiast listing #{$number} is "),
                json_encode($rows) . "\n" . $result->toText()
            );

            self::runAsImportPage(new EnthusiastImportSource(), $source, $site, $choices);
            $report->check('Enthusiast: importing again keeps both marks', $marks() === $rows, json_encode($marks()) ?: '');
        } finally {
            $source->prepare('DELETE FROM `owned` WHERE listingid = ?')->execute([$refused]);
            $site->pdo()->prepare("DELETE FROM lstr_listing_external_refs WHERE source = 'enthusiast' AND external_id = ?")->execute([$refused]);
            $site->pdo()->prepare("UPDATE lstr_listing_external_refs SET listing_id = ?, external_slug_or_url = '' WHERE source = 'enthusiast' AND external_id = ?")
                ->execute([$listingId, $number]);
        }
    }

    /**
     * A new fan's address held by another connection while an Enthusiast import copies
     * them, on a real server, as a fan joining at that moment would: they're reported
     * busy and not copied, and the members already here are left as they are. Once
     * it's free, a Skip import adds them, once.
     *
     * @param array<string, string> $choices
     */
    private static function enthusiastMemberLock(Report $report, LusterSite $site, \PDO $source, array $choices, int $listingId, string $table): void
    {
        $email = 'moon3@example.com';
        $source->prepare('INSERT INTO `' . self::MEMBER_TABLE . "` (email, name, country, pending, password, added) VALUES (?, 'Moon Fan Three', 'Peru', 0, '', '2010-01-01')")
               ->execute([$email]);
        $count  = static fn(): int => (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = ?", [$email]);
        $import = static fn(): ImportResult => self::runAsImportPage(new EnthusiastImportSource(), $source, $site, $choices);

        $lockName = (new MemberAddressLock($site->luster(), 'realdb-check'))->nameFor($listingId, $email);
        $other    = $site->pdo();
        $held     = $other->prepare('SELECT GET_LOCK(?, 5)');
        $held->execute([$lockName]);
        $report->check("Enthusiast members: another connection holds a new fan's address lock", (string) $held->fetchColumn() === '1');
        try {
            $busy = $import();
        } catch (\Throwable $e) {
            $report->fail('Enthusiast members: the import with a busy address ran', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }

        $row = ['errors' => ['no Members row'], 'skipped_items' => []];
        foreach ($busy->rows as $candidate) {
            if ($candidate['type'] === 'Members') {
                $row = $candidate;
            }
        }
        $reasons = [];
        foreach ($row['skipped_items'] as $item) {
            $reasons[$item['label']] = $item['reason'];
        }
        $report->check(
            "Enthusiast members: a busy address is reported, and that fan isn't copied",
            ($reasons[$email] ?? null) === ImportLocks::MEMBER_ADDRESS_BUSY && $count() === 0 && $row['errors'] === [],
            json_encode([$reasons, $count(), $row['errors']])
        );
        $report->check(
            'Enthusiast members: the fans already here are left as they are (Skip)',
            ($reasons['moon1@example.com'] ?? null) === 'Already exists' && ($reasons['moon2@example.com'] ?? null) === 'Already exists',
            json_encode($reasons)
        );

        $free = $import();
        $report->check("Enthusiast members: once it's free, the next import adds them, once", !$free->hasErrors() && $count() === 1, "found {$count()} " . $free->toText());
        $import();
        $report->check('Enthusiast members: importing again never adds them twice', $count() === 1, "found {$count()}");
    }

    /**
     * A BellaBuffs members file into the listing the Enthusiast import brought, on a real
     * server, while another connection holds one fan's address lock, as a fan joining
     * at that moment would: that fan is reported busy and not imported, the other one
     * is. Once it's free, the next import adds them, once.
     */
    private static function bellaBuffs(Report $report, LusterSite $site): void
    {
        $listing = $site->rows("SELECT listingid, dbtable FROM owned WHERE subject = 'Imported Moons'")[0] ?? null;
        if (!$report->check('BellaBuffs: the Enthusiast listing is there to import into', $listing !== null)) {
            return;
        }
        $listingId = (int) $listing['listingid'];
        $table     = (string) $listing['dbtable'];

        $file = $site->root . '/bb-members.txt';
        file_put_contents($file, "BB One,bb1ATTIEexampleDOTTYcom,no,,Canada,\nBB Two,bb2ATTIEexampleDOTTYcom,no,,Japan,\n");
        $choices = ['source' => 'bellabuffs', 'bb_target_listing_id' => (string) $listingId, 'bb_mode' => 'upload', '_bb_approved_path' => $file];
        // BellaBuffs reads files, so Luster's own connection stands in as the source too.
        $import  = static fn(): ImportResult => self::runAsImportPage(new BellaBuffsImportSource(), $site->pdo(), $site, $choices);
        $count   = static fn(string $email): int => (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = ?", [$email]);

        $lockName = (new MemberAddressLock($site->luster(), 'realdb-check'))->nameFor($listingId, 'bb1@example.com');
        $other    = $site->pdo();
        $held     = $other->prepare('SELECT GET_LOCK(?, 5)');
        $held->execute([$lockName]);
        $report->check("BellaBuffs members: another connection holds a fan's address lock", (string) $held->fetchColumn() === '1');
        try {
            $busy = $import();
        } catch (\Throwable $e) {
            $report->fail('BellaBuffs members: the import with a busy address ran', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }

        $reasons = [];
        foreach ($busy->rows as $row) {
            foreach ($row['skipped_items'] ?? [] as $item) {
                $reasons[$item['label']] = $item['reason'];
            }
        }
        $report->check(
            "BellaBuffs members: a busy address is reported, and only that fan isn't imported",
            !$busy->hasErrors() && ($reasons['bb1@example.com'] ?? null) === ImportLocks::MEMBER_ADDRESS_BUSY
                && $count('bb1@example.com') === 0 && $count('bb2@example.com') === 1,
            json_encode([$reasons, $count('bb1@example.com'), $count('bb2@example.com')]) . ' ' . $busy->toText()
        );

        $free = $import();
        $import();
        $report->check(
            "BellaBuffs members: once it's free, the next import adds them, once, and never adds anyone twice",
            !$free->hasErrors() && $count('bb1@example.com') === 1 && $count('bb2@example.com') === 1,
            json_encode([$count('bb1@example.com'), $count('bb2@example.com')]) . ' ' . $free->toText()
        );
        if (is_file($file)) {
            unlink($file);
        }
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
                $report->check("SQL dump with {$label}: no row is counted as refused", $loader->refusedRows() === 0, 'counted ' . $loader->refusedRows());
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

        // Rows the database turns down are counted, not lost without a word. A repeated
        // key stops a MyISAM INSERT there, keeping the row before it (2 lost), and an
        // InnoDB one keeps none (3 lost); INSERT IGNORE drops just the repeat (1); a
        // table the file never made refuses its INSERT (2). The bracket and "),(" in a
        // quoted name don't count as rows.
        $file = (string) tempnam(sys_get_temp_dir(), 'luster-dump-');
        file_put_contents(
            $file,
            "CREATE TABLE `Refusals` (\n  `email` varchar(64) NOT NULL,\n  `name` varchar(128) NOT NULL default '',\n  PRIMARY KEY (`email`)\n) ENGINE=MyISAM;\n"
            . "INSERT INTO `Refusals` VALUES ('a@example.com','Ann (A),(B)');\n"
            . "INSERT INTO `Refusals` VALUES ('b@example.com','Bo'),('a@example.com','Again'),('c@example.com','Cy');\n"
            . "INSERT IGNORE INTO `Refusals` VALUES ('d@example.com','Di'),('a@example.com','Again');\n"
            . "CREATE TABLE `RefusalsInno` (\n  `email` varchar(64) NOT NULL,\n  PRIMARY KEY (`email`)\n) ENGINE=InnoDB;\n"
            . "INSERT INTO `RefusalsInno` VALUES ('x@example.com'),('y@example.com'),('x@example.com');\n"
            . "INSERT INTO `NeverMade` VALUES (1),(2);\n"
        );
        try {
            $loader->load($file, $pdo, $prefix);
            $kept = array_column($site->rows("SELECT email FROM `{$prefix}Refusals` ORDER BY email"), 'email');
            $report->check('SQL dump with refused rows: the rest arrive', $kept === ['a@example.com', 'b@example.com', 'd@example.com'], implode(', ', $kept));
            $inno = (int) $site->value("SELECT COUNT(*) FROM `{$prefix}RefusalsInno`");
            $report->check('SQL dump with refused rows: a refused InnoDB INSERT keeps none', $inno === 0, "found {$inno}");
            $report->check('SQL dump with refused rows: each refused row is counted', $loader->refusedRows() === 8, 'counted ' . $loader->refusedRows());
        } catch (\Throwable $e) {
            $report->fail('SQL dump with refused rows: it loads', get_class($e) . ': ' . $e->getMessage());
        } finally {
            $loader->cleanup(['Refusals', 'RefusalsInno'], $prefix, $pdo);
            unlink($file);
        }
    }

    /**
     * Import Members, through the real pages: an old dump's 0000-00-00 and impossible
     * dates come in as no date, as the import wizard makes them (INSERT IGNORE used to
     * store 0000-00-00 on a strict server), and the preview says when rows in the file
     * couldn't be loaded.
     */
    private static function importMembers(Report $report, LusterSite $site): void
    {
        $listing = $site->rows("SELECT listingid, dbtable FROM owned WHERE subject = 'Imported Moons'")[0] ?? null;
        if (!$report->check('Import Members: the Enthusiast listing is there to import into', $listing !== null)) {
            return;
        }
        $table = (string) $listing['dbtable'];

        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'luster-members-' . uniqid('', true) . '.sql';
        file_put_contents(
            $file,
            "CREATE TABLE `OldFans` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default '',\n"
            . "  `country` varchar(128) NOT NULL default '',\n  `pending` tinyint(1) NOT NULL default 0,\n  `added` date default NULL,\n"
            . "  PRIMARY KEY (`email`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
            . "INSERT INTO `OldFans` VALUES ('im-zero@example.com','Zero Date','Norway',0,'0000-00-00'),"
            . "('im-day@example.com','Day Zero','Norway',0,'2009-05-00'),('im-real@example.com','Real Date','Norway',0,'2010-02-03');\n"
            // The repeat comes first, so even on MyISAM nothing of this INSERT goes in.
            . "INSERT INTO `OldFans` VALUES ('im-real@example.com','Again','Peru',0,'2011-01-01'),('im-lost@example.com','Lost','Peru',0,'2011-01-01');\n"
        );

        try {
            $site->browser->get('/public/admin/import-members');
            $page = $site->browser->upload('/public/admin/import-members/upload', 'sql_file', $file, ['listing_id' => (string) $listing['listingid']]);
            $report->check(
                'Import Members: the preview says 2 rows in the file couldn\'t be loaded',
                $page->contains("<strong>2 rows</strong> in your .sql file couldn't be loaded"),
                $page->excerpt(),
            );

            $page = self::importMembersRun($site, $page);
            $report->check('Import Members: it runs', $page->status === 200 && $page->contains('Import Members — Done'), $page->excerpt());

            $added = [];
            foreach ($site->rows("SELECT email, added FROM `{$table}` WHERE email LIKE 'im-%' ORDER BY email") as $row) {
                $added[(string) $row['email']] = $row['added'];
            }
            $report->check(
                'Import Members: 0000-00-00 and 2009-05-00 come in as no date, a real date as itself',
                $added === ['im-day@example.com' => null, 'im-real@example.com' => '2010-02-03', 'im-zero@example.com' => null],
                json_encode($added) ?: '',
            );
        } finally {
            unlink($file);
        }
    }

    /**
     * Import Members' choices, through the real pages:
     *
     * - a file with a KIM table before its members table: the members table is the first
     *   guess, the preview offers both, picking the KIM table and back works, and only the
     *   members come in;
     * - Listing Admin's central members table with two listings' members (fNiq 1 and 2):
     *   the preview asks which, there's no Import button and a run sent anyway is turned
     *   away until a listing is picked, then only that listing's members come in.
     *
     * The members they add are taken out again afterwards.
     */
    private static function importMembersChoices(Report $report, LusterSite $site): void
    {
        $listing = $site->rows("SELECT listingid, dbtable FROM owned WHERE subject = 'Imported Moons'")[0] ?? null;
        if (!$report->check('Import Members choices: the Enthusiast listing is there to import into', $listing !== null)) {
            return;
        }
        $table  = (string) $listing['dbtable'];
        $upload = static function (string $sql) use ($site, $listing): Page {
            $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'luster-members-' . uniqid('', true) . '.sql';
            file_put_contents($file, $sql);
            try {
                $site->browser->get('/public/admin/import-members');
                return $site->browser->upload('/public/admin/import-members/upload', 'sql_file', $file, ['listing_id' => (string) $listing['listingid']]);
            } finally {
                unlink($file);
            }
        };
        $emails = static fn(string $like): array => array_column($site->rows("SELECT email FROM `{$table}` WHERE email LIKE ? ORDER BY email", [$like]), 'email');
        $fromFile = static fn(Page $page, string $name): bool => str_contains($page->body, 'From your file</span>') && str_contains($page->body, '<code>' . $name . '</code>');

        try {
            // A KIM table first.
            $page = $upload(
                "CREATE TABLE `kim` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default '',\n  `subject` varchar(64) NOT NULL default ''\n) ENGINE=MyISAM;\n"
                . "INSERT INTO `kim` VALUES ('tbl-kim@example.com','Kim Fan','Moons');\n"
                . "CREATE TABLE `fl_tables` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default '',\n"
                . "  `country` varchar(128) NOT NULL default '',\n  `pending` tinyint(1) NOT NULL default 0,\n  PRIMARY KEY (`email`)\n) ENGINE=MyISAM;\n"
                . "INSERT INTO `fl_tables` VALUES ('tbl-one@example.com','Table One','Norway',0),('tbl-two@example.com','Table Two','Norway',0);\n"
            );
            $report->check(
                'Import Members: with a KIM table first, the members table is the first guess and both are offered',
                $page->status === 200 && $fromFile($page, 'fl_tables') && $page->contains('id="im-table"') && $page->contains('<option value="kim">'),
                $page->excerpt(),
            );
            $page = $site->browser->post('/public/admin/import-members/choose', ['table' => 'kim']);
            $report->check('Import Members: picking the KIM table shows it', $fromFile($page, 'kim') && $page->contains('Import 1 Members'), $page->excerpt());
            $page = $site->browser->post('/public/admin/import-members/choose', ['table' => 'fl_tables']);
            $report->check('Import Members: and picking the members table again shows that', $fromFile($page, 'fl_tables') && $page->contains('Import 2 Members'), $page->excerpt());
            self::importMembersRun($site, $page);
            $report->check(
                'Import Members: only the members table\'s members come in',
                $emails('tbl-%') === ['tbl-one@example.com', 'tbl-two@example.com'],
                implode(', ', $emails('tbl-%')),
            );

            // A table named only with digits: PHP makes such a name a number when it's an
            // array key, which used to stop the upload with an error.
            $page = $upload(
                "CREATE TABLE `123` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default ''\n) ENGINE=MyISAM;\n"
                . "INSERT INTO `123` VALUES ('tbl-digits@example.com','Digits Fan');\n"
            );
            $report->check(
                'Import Members: a table named only with digits gets its preview',
                $page->status === 200 && $fromFile($page, '123') && $page->contains('Import 1 Members'),
                $page->excerpt(),
            );
            self::importMembersRun($site, $page);
            $report->check(
                'Import Members: and its member comes in',
                in_array('tbl-digits@example.com', $emails('tbl-%'), true),
                implode(', ', $emails('tbl-%')),
            );

            // Listing Admin's central members table.
            $page = $upload(
                "CREATE TABLE `members` (\n  `mID` int(10) NOT NULL auto_increment,\n  `fNiq` int(10) NOT NULL default 0,\n"
                . "  `mEmail` varchar(64) NOT NULL default '',\n  `mName` varchar(128) NOT NULL default '',\n  `mCountry` varchar(64) NOT NULL default '',\n"
                . "  `mPending` tinyint(1) NOT NULL default 0,\n  PRIMARY KEY (`mID`)\n) ENGINE=MyISAM;\n"
                . "INSERT INTO `members` VALUES (1,1,'la-one@example.com','LA One','Peru',0),(2,2,'la-two@example.com','LA Two','Peru',0),"
                . "(3,2,'la-three@example.com','LA Three','Peru',1);\n"
            );
            $report->check(
                'Import Members: a Listing Admin table with two listings\' members asks which, and has no Import button yet',
                $page->status === 200 && $page->contains('Listing #1 (1 member)') && $page->contains('Listing #2 (2 members)')
                    && !$page->contains('/admin/import-members/run'),
                $page->excerpt(),
            );
            // The page has no Import form, so a run sent anyway carries nothing it showed.
            $page = self::importMembersRun($site, $page);
            $report->check(
                'Import Members: a run sent before picking is turned away, with nothing imported',
                ($page->contains('Pick which listing') || $page->contains('out of date')) && $emails('la-%') === [],
                $page->excerpt() . ' | ' . implode(', ', $emails('la-%')),
            );
            $two = $site->browser->post('/public/admin/import-members/choose', ['la_listing' => '2']);
            $report->check(
                'Import Members: picking listing 2 counts only its members',
                $two->contains('Import 2 Members') && $two->contains('listing #2') && $two->contains('/admin/import-members/run'),
                $two->excerpt(),
            );
            $report->check('Import Members: fNiq picks the rows, so it isn\'t listed as not brought over', !$two->contains('<code>fNiq</code>'), $two->excerpt());

            // Two tabs: listing 2's preview stays open while listing 1 is picked in another.
            $one = $site->browser->post('/public/admin/import-members/choose', ['la_listing' => '1']);
            $page = self::importMembersRun($site, $two);
            $report->check(
                'Import Members: an Import pressed on a preview another tab changed is turned away, with nothing imported',
                $one->contains('Import 1 Members') && $page->contains('out of date') && $emails('la-%') === [],
                $page->excerpt() . ' | ' . implode(', ', $emails('la-%')),
            );

            $two = $site->browser->post('/public/admin/import-members/choose', ['la_listing' => '2']);
            self::importMembersRun($site, $two);
            $report->check(
                'Import Members: only listing 2\'s members come in',
                $emails('la-%') === ['la-three@example.com', 'la-two@example.com'],
                implode(', ', $emails('la-%')),
            );
        } finally {
            $site->pdo()->exec("DELETE FROM `{$table}` WHERE email LIKE 'tbl-%' OR email LIKE 'la-%'");
        }
    }

    /** Presses Import on an Import Members preview: its form's fields, as a browser sends them. */
    private static function importMembersRun(LusterSite $site, Page $preview): Page
    {
        return $site->browser->post('/public/admin/import-members/run', [
            'upload'     => $preview->hiddenValue('upload'),
            'table'      => $preview->hiddenValue('table'),
            'la_listing' => $preview->hiddenValue('la_listing'),
        ]);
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

        self::listingAdminMemberLock($report, $site, $source, $choices, (int) $row['listingid'], $table);
    }

    /**
     * Listing Admin's members on a real server, after the first import. Overwrite keeps
     * the listing's own member table, with a fan who joined through Luster still in it
     * (it used to move the listing onto a new, empty table). Then a new fan's address
     * held by another connection: they're reported busy and not imported, and once it's
     * free a Skip import adds them, once.
     *
     * @param array<string, string> $choices
     */
    private static function listingAdminMemberLock(Report $report, LusterSite $site, \PDO $source, array $choices, int $listingId, string $table): void
    {
        $import = static fn(string $strategy): ImportResult => self::runAsImportPage(
            new ListingAdminImportSource(), $source, $site, ['conflict_strategy' => $strategy] + $choices
        );
        $count = static fn(string $email): int => (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = ?", [$email]);

        $site->pdo()->prepare("INSERT INTO `{$table}` (email, name) VALUES ('joined-here@example.com', 'Joined Here')")->execute();
        // The kept table keeps favcolor's answers as additional_favcolor, which Luster reads
        // too, and insists on a column Listing Admin knows nothing about. Listing Admin has
        // gained two extra fields since.
        $site->pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `additional_favcolor` TEXT NULL, ADD COLUMN `oldfield` VARCHAR(50) NOT NULL");
        $site->pdo()->exec("UPDATE `{$table}` SET additional_favcolor = 'blue' WHERE email = 'sun1@example.com'");
        $source->exec("UPDATE `main` SET fave_fields = 'favcolor,favsong' WHERE id = 1");
        $columns = static fn(): array => array_map('strtolower', array_column($site->rows("SELECT COLUMN_NAME AS name FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$table]), 'name'));

        try {
            $overwrite = $import('overwrite');
        } catch (\Throwable $e) {
            $report->fail('Listing Admin Overwrite: the import ran', get_class($e) . ': ' . $e->getMessage());
            return;
        }
        $now = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$listingId]);
        $report->check(
            "Listing Admin Overwrite: the listing keeps its member table, and everyone in it",
            !$overwrite->hasErrors() && $now === $table && $count('joined-here@example.com') === 1 && $count('sun1@example.com') === 1,
            json_encode([$now, $count('joined-here@example.com'), $count('sun1@example.com')]) . ' ' . $overwrite->toText()
        );
        $report->check(
            'Listing Admin Overwrite: a field already kept as additional_favcolor gets no second column, and a new one gets its own',
            !in_array('favcolor', $columns(), true) && in_array('favsong', $columns(), true)
                && $site->value("SELECT additional_favcolor FROM `{$table}` WHERE email = 'sun1@example.com'") === 'blue',
            json_encode($columns())
        );

        $email = 'sun3@example.com';
        $source->prepare("INSERT INTO `members` (fNiq, mName, mEmail, mCountry, mPassword, mAdd, mExtra) VALUES (1, 'Sun Fan Three', ?, 'Peru', '', '2015-05-05', 'red||metal')")
               ->execute([$email]);
        $lockName = (new MemberAddressLock($site->luster(), 'realdb-check'))->nameFor($listingId, $email);
        $other    = $site->pdo();
        $held     = $other->prepare('SELECT GET_LOCK(?, 5)');
        $held->execute([$lockName]);
        $report->check("Listing Admin members: another connection holds a new fan's address lock", (string) $held->fetchColumn() === '1');
        try {
            $busy = $import('skip');
        } catch (\Throwable $e) {
            $report->fail('Listing Admin members: the import with a busy address ran', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }

        $reasons = [];
        foreach ($busy->rows as $candidate) {
            if ($candidate['type'] === 'Members') {
                foreach ($candidate['skipped_items'] as $item) {
                    $reasons[$item['label']] = $item['reason'];
                }
            }
        }
        $report->check(
            "Listing Admin members: a busy address is reported, and that fan isn't imported",
            ($reasons[$email] ?? null) === ImportLocks::MEMBER_ADDRESS_BUSY && $count($email) === 0 && ($reasons['sun1@example.com'] ?? null) === 'Already exists',
            json_encode([$reasons, $count($email)])
        );

        $free = $import('skip');
        $report->check("Listing Admin members: once it's free, the next import adds them, once", !$free->hasErrors() && $count($email) === 1, "found {$count($email)} " . $free->toText());
        $sun3 = $site->rows("SELECT oldfield, additional_favcolor, favsong FROM `{$table}` WHERE email = ?", [$email])[0] ?? null;
        $report->check(
            'Listing Admin members: a new fan fills the required column with nothing and puts each answer where its field keeps them',
            $sun3 === ['oldfield' => '', 'additional_favcolor' => 'red', 'favsong' => 'metal'],
            json_encode($sun3)
        );
    }

    /**
     * Two Fanatically sites imported into one Luster, each twice (Skip, then
     * Overwrite), on a real server: each site's listing #1 stays its own, and the
     * categories, joined listings, wishes, affiliate placements and adoption
     * applications each site brings are kept apart and never copied, through
     * Migration 115's lstr_import_records and the real ENUMs and unique keys.
     */
    private static function fanatically(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $sources = [];
        foreach (['a', 'b'] as $name) {
            $sources[$name] = $server->connect($server->createDatabase('fnsource' . $name));
            LegacyTables::fanatically($sources[$name], $name);
        }
        $choices = static fn(string $strategy): array => [
            'source'             => 'fanatically',
            'conflict_strategy'  => $strategy,
            'fn_table_prefix'    => 'fanatic_',
            'import_categories'  => '1',
            'import_listings'    => '1',
            'import_members'     => '1',
            'import_joined'      => '1',
            'import_wishlist'    => '1',
            'import_affiliates'  => '1',
            'import_codes'       => '1',
            'fn_import_adoption' => '1',
        ];

        // As the import page runs it: holding the run lock, with the address lock for
        // queued updates, all on the import's own connection.
        $db          = $site->luster();
        $target      = $db->pdo();
        $runLock     = new MemberTableClaims($db, 'realdb-check');
        $addressLock = new MemberAddressLock($db, 'realdb-check');
        $locks       = new ImportLocks($db, $runLock, $addressLock, new MemberAddressHandover($db, $site->config()), new FieldRepo($db, $site->config()));
        // Any picture goes into the throwaway site's uploads folder, never this checkout's.
        $publicDir   = $site->root . '/public';
        $import      = static function (\PDO $source, string $strategy) use ($target, $runLock, $locks, $choices, $publicDir): ImportResult {
            $adapter = new FanaticallyImportSource($publicDir);
            $adapter->useLocks($locks);
            return $runLock->run(static fn(): ImportResult => $adapter->run($source, $target, ImportOptions::fromPost($choices($strategy))));
        };
        foreach ([['a', 'skip'], ['b', 'skip'], ['a', 'overwrite'], ['b', 'overwrite']] as [$name, $strategy]) {
            $label = 'Fanatically site ' . strtoupper($name) . ", {$strategy}";
            try {
                $result = $import($sources[$name], $strategy);
            } catch (\Throwable $e) {
                $report->fail("{$label}: the import ran", get_class($e) . ': ' . $e->getMessage());
                return;
            }
            $report->check("{$label}: the import has no errors", !$result->hasErrors(), $result->toText());
        }

        $keyOf     = static fn(string $name): string => (string) FanaticallySourceKey::resolve('', "https://{$name}.example.com/fanatically", 'fanatic_')['key'];
        $listingOf = static function (string $name) use ($site, $keyOf): int {
            return (int) $site->value(
                "SELECT listing_id FROM lstr_listing_external_refs WHERE source = ? AND external_id = '1'",
                [FanaticallySourceKey::refSource($keyOf($name))]
            );
        };
        $moon = $listingOf('a');
        $sun  = $listingOf('b');
        $report->check('Fanatically: each site\'s listing #1 is its own listing', $moon > 0 && $sun > 0 && $moon !== $sun, "site A: {$moon}, site B: {$sun}");
        $report->check(
            'Fanatically: they keep their own titles',
            [$site->value('SELECT title FROM owned WHERE listingid = ?', [$moon]), $site->value('SELECT title FROM owned WHERE listingid = ?', [$sun])] === ['FN Moon', 'FN Sun']
        );
        foreach (['a' => $moon, 'b' => $sun] as $name => $listingId) {
            $table  = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$listingId]);
            $emails = $table !== '' ? array_column($site->rows("SELECT email FROM `{$table}`"), 'email') : [];
            $report->check("Fanatically: site " . strtoupper($name) . "'s members are only in its own listing", $emails === ["fan-{$name}@example.com"], implode(', ', $emails));
        }

        $names = array_column($site->rows("SELECT name FROM lstr_categories WHERE source = 'custom' AND name LIKE 'FN Anime%' ORDER BY id"), 'name');
        $report->check('Fanatically: two sites\' categories with one name stay two', $names === ['FN Anime', 'FN Anime (2)'], implode(', ', $names));
        $counts = [
            'wishes with no address'  => (int) $site->value("SELECT COUNT(*) FROM lstr_wishlist WHERE subject = 'FN Dream'"),
            'joined listings'         => (int) $site->value("SELECT COUNT(*) FROM lstr_joined WHERE url = 'https://example.com/fn-joined'"),
            'affiliate placements'    => (int) $site->value("SELECT COUNT(*) FROM lstr_affiliates WHERE url = 'https://example.com/fn-friend' AND name = 'FN Friend'"),
        ];
        $report->check('Fanatically: one of each per site, never copied', $counts === ['wishes with no address' => 2, 'joined listings' => 2, 'affiliate placements' => 4], json_encode($counts));
        $statuses = array_column($site->rows("SELECT status FROM lstr_adoption_applications WHERE email = 'adopter@example.com'"), 'status');
        $report->check('Fanatically: adoption applications come in as pending', $statuses === ['pending', 'pending'], implode(', ', $statuses));
        $requests = array_column($site->rows("SELECT member_email FROM lstr_pending_updates WHERE import_ref LIKE 'fanatically:%' ORDER BY id"), 'member_email');
        $report->check("Fanatically: each site's queued update is queued once", $requests === ['fan-a@example.com', 'fan-b@example.com'], implode(', ', $requests));

        // Unit 7-7a1 and 7-7a2: Compare on a strict server. Each site compares clean, through
        // its own records, members and queued updates included (addresses matched in
        // temporary tables on a connection of its own); a status changed in Luster since is
        // one difference, on that site's only.
        $compare = static function (string $name) use ($sources, $target, $choices, $publicDir, $site): \Luster\Import\FanaticallyComparison {
            $adapter = new FanaticallyImportSource($publicDir);
            $adapter->useOwnConnection(static fn(): \PDO => $site->luster()->pdo());
            return $adapter->compare(
                $sources[$name], $target, ImportOptions::fromPost($choices('skip')),
                ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]],
            );
        };
        foreach (['a', 'b'] as $name) {
            $c     = $compare($name);
            $clean = [];
            foreach (['listings', 'members', 'queued', 'codes', 'affiliates', 'kim', 'collective'] as $section) {
                $s = $c->section($section);
                $clean[$section] = $s['state'] === 'compared' && $s['counts']['unknown'] === 0 && $s['counts']['check'] === 0;
            }
            $report->check(
                'Fanatically Compare: site ' . strtoupper($name) . ' compares clean, its members, queued updates, codes, affiliates, KIM and the collective too',
                $clean === ['listings' => true, 'members' => true, 'queued' => true, 'codes' => true, 'affiliates' => true, 'kim' => true, 'collective' => true]
                    && $c->section('pictures')['state'] === 'compared' && $c->section('affiliates')['matched'] > 0 && $c->section('collective')['matched'] > 0 && $c->section('listings')['matched'] > 0 && $c->section('members')['matched'] > 0 && $c->section('codes')['matched'] > 0,
                json_encode([$c->section('listings'), $c->section('members'), $c->section('queued'), $c->section('codes'), $c->section('affiliates'), $c->section('kim'), $c->section('collective'), $c->section('pictures')['state']])
            );
        }

        // Under Overwrite (site A's last run), members are read from the last id back.
        $adapter = new FanaticallyImportSource($publicDir);
        $adapter->useOwnConnection(static fn(): \PDO => $site->luster()->pdo());
        $members = $adapter->compare($sources['a'], $target, ImportOptions::fromPost($choices('overwrite')),
            ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'copy' => ['kind' => 'live', 'where' => 'this_server', 'uploaded' => null]])->section('members');
        $report->check(
            'Fanatically Compare: with Overwrite\'s Options too',
            $members['state'] === 'compared' && $members['matched'] > 0 && $members['counts']['unknown'] === 0 && $members['counts']['check'] === 0,
            json_encode($members)
        );

        // An address Fanatically spells with an accent where Luster has none is the same
        // member to the database (utf8mb4_unicode_ci), so Compare finds it the same way.
        $sources['a']->exec("UPDATE fanatic_members SET email = 'fán-a@example.com' WHERE email = 'fan-a@example.com'");
        $members = $compare('a')->section('members');
        $sources['a']->exec("UPDATE fanatic_members SET email = 'fan-a@example.com' WHERE email = 'fán-a@example.com'");
        $report->check(
            'Fanatically Compare: an address the database treats as the same is the same member',
            $members['state'] === 'compared' && $members['counts']['unknown'] === 0 && $members['counts']['check'] === 0 && $members['matched'] > 0,
            json_encode($members)
        );
        $status = (int) $site->value('SELECT status FROM owned WHERE listingid = ?', [$moon]);
        $target->prepare('UPDATE owned SET status = 0 WHERE listingid = ?')->execute([$moon]);
        $siteA  = $compare('a')->section('listings');
        $siteB  = $compare('b')->section('listings');
        $target->prepare('UPDATE owned SET status = ? WHERE listingid = ?')->execute([$status, $moon]);
        $report->check(
            'Fanatically Compare: a status changed in Luster is one unknown difference, on that site only',
            $siteA['counts']['unknown'] === 1 && str_contains($siteA['items'][0]['what'] ?? '', 'but Inactive in Luster') && $siteB['items'] === [],
            json_encode([$siteA, $siteB])
        );
        // A category's old links (CATEGORY_SLUG, 6-4b) aren't rows of their own, so they're not counted here.
        $records = (int) $site->value("SELECT COUNT(*) FROM lstr_import_records WHERE source LIKE 'fanatically:%' AND entity <> 'category_slug'");
        $report->check('Fanatically: every one of them is recorded once', $records === 14, "found {$records}");

        // Codes remember their site and Fanatically ID in import_ref instead.
        $codes = array_map(
            static fn(array $code): string => $code['import_ref'] . ' ' . ($code['fanlisting_id'] ?? 'collective') . ' ' . $code['donor'],
            $site->rows(
                "SELECT c.import_ref, c.fanlisting_id, COALESCE(d.name, c.submitter_name) AS donor
                   FROM lstr_codes c LEFT JOIN lstr_code_donors d ON d.id = c.donor_id
                  WHERE c.import_source_file = 'fn-button.png' ORDER BY c.id"
            )
        );
        $expected = [];
        foreach (['a' => $moon, 'b' => $sun] as $name => $listingId) {
            $expected[] = FanaticallySourceKey::codeRef($keyOf($name), 1) . " {$listingId} Donor {$name}";
            $expected[] = FanaticallySourceKey::codeRef($keyOf($name), 2) . " collective Donor {$name}";
        }
        $report->check("Fanatically: each site's codes with one file name are its own, never copied", $codes === $expected, implode('; ', $codes));

        // Overwrite follows a joined listing that moved in Fanatically.
        $sources['a']->exec("UPDATE `fanatic_joined` SET url = 'https://example.com/fn-joined-moved/' WHERE id = 1");
        $result = $import($sources['a'], 'overwrite');
        $report->check('Fanatically: an overwrite after a move has no errors', !$result->hasErrors(), $result->toText());
        $moved = [
            'moved'  => (int) $site->value("SELECT COUNT(*) FROM lstr_joined WHERE url = 'https://example.com/fn-joined-moved'"),
            'stayed' => (int) $site->value("SELECT COUNT(*) FROM lstr_joined WHERE url = 'https://example.com/fn-joined'"),
        ];
        $report->check('Fanatically: a joined listing that moved there moves here, never copied', $moved === ['moved' => 1, 'stayed' => 1], json_encode($moved));

        // Skip on a listing Luster already has only fills in what's blank there, and
        // Overwrite takes Fanatically's description, an empty one included.
        $sources['a']->exec("UPDATE `fanatic_listings` SET description = 'From Fanatically', last_updated = '2024-02-02' WHERE id = 1");
        $target->prepare('UPDATE owned SET opened = NULL WHERE listingid = ?')->execute([$moon]);
        $target->prepare("UPDATE lstr_fanlisting_settings SET description = NULL, last_updated = '2001-01-01' WHERE fanlisting_id = ?")->execute([$moon]);
        $settings = static fn(): array => $site->rows(
            'SELECT o.opened, s.description, s.last_updated FROM owned o JOIN lstr_fanlisting_settings s ON s.fanlisting_id = o.listingid WHERE o.listingid = ?',
            [$moon]
        );
        $result = $import($sources['a'], 'skip');
        $report->check('Fanatically Skip on a listing Luster has: no errors', !$result->hasErrors(), $result->toText());
        $report->check(
            'Fanatically Skip on a listing Luster has: only its blank opened date and description are filled in',
            $settings() === [['opened' => '2015-05-05', 'description' => 'From Fanatically', 'last_updated' => '2001-01-01']],
            json_encode($settings())
        );

        // The four counts (2C): every row's add up, and Skip counts a listing as
        // updated only when it filled something in, which comes from the server's
        // count of changed rows.
        $listingCounts = static function (ImportResult $result): ?array {
            foreach ($result->rows as $row) {
                if ($row['type'] === 'Owned Listings') {
                    return [$row['created'] ?? null, $row['updated'] ?? null, $row['unchanged'] ?? null, $row['not_imported'] ?? null];
                }
            }
            return null;
        };
        $addsUp = static function (ImportResult $result): bool {
            foreach ($result->rows as $row) {
                if (!ImportResult::hasFourCounts($row)
                    || $row['created'] + $row['updated'] !== $row['imported']
                    || $row['unchanged'] + $row['not_imported'] !== $row['skipped']) {
                    return false;
                }
            }
            return true;
        };
        $report->check(
            'Fanatically counts: every row has the four, they add up, and filling in blanks counts as updated',
            $addsUp($result) && ($listingCounts($result)[1] ?? null) === 1,
            json_encode($listingCounts($result)) . ' ' . $result->toText()
        );
        $result = $import($sources['a'], 'skip');
        $report->check(
            'Fanatically counts: with nothing blank left, Skip counts the listing as unchanged',
            !$result->hasErrors() && $addsUp($result) && ($listingCounts($result)[1] ?? null) === 0,
            json_encode($listingCounts($result)) . ' ' . $result->toText()
        );
        $sources['a']->exec("UPDATE `fanatic_listings` SET description = '' WHERE id = 1");
        $result = $import($sources['a'], 'overwrite');
        $report->check(
            'Fanatically Overwrite: an empty description in Fanatically clears Luster\'s',
            !$result->hasErrors() && $settings() === [['opened' => '2015-05-05', 'description' => null, 'last_updated' => '2024-02-02']],
            json_encode($settings()) . ' ' . $result->toText()
        );

        // Listing categories (R7) on a real server's columns: Overwrite gives the
        // listing exactly its Fanatically categories, taking off one only Luster
        // has; Skip leaves a listing that has some alone; none at all empties both.
        $target->exec("INSERT INTO lstr_categories (name, slug, source) VALUES ('RealDB Mine', 'realdb-mine', 'custom')");
        $mine = (int) $target->lastInsertId();
        $target->prepare('INSERT INTO lstr_listing_categories (fanlisting_id, category_id) VALUES (?, ?)')->execute([$moon, $mine]);
        $sources['a']->exec("INSERT INTO `fanatic_categories` (id, name) VALUES (2, 'FN Music')");
        $sources['a']->exec('INSERT INTO `fanatic_listing_categories` (listing_id, category_id) VALUES (1, 2)');
        $categories = static function () use ($site, $moon): array {
            $old = $site->rows('SELECT catid, category_id FROM owned WHERE listingid = ?', [$moon])[0];
            return [
                'all'         => array_map('intval', array_column($site->rows('SELECT category_id FROM lstr_listing_categories WHERE fanlisting_id = ? ORDER BY category_id', [$moon]), 'category_id')),
                'catid'       => (string) $old['catid'],
                'category_id' => $old['category_id'] === null ? null : (int) $old['category_id'],
            ];
        };
        $result = $import($sources['a'], 'overwrite');
        $anime  = (int) $site->value("SELECT id FROM lstr_categories WHERE source = 'custom' AND name = 'FN Anime'");
        $music  = (int) $site->value("SELECT id FROM lstr_categories WHERE source = 'custom' AND name = 'FN Music'");
        $both   = ['all' => [min($anime, $music), max($anime, $music)], 'catid' => "|{$anime}|{$music}|", 'category_id' => $anime];
        $report->check(
            'Fanatically Overwrite: a listing gets exactly its Fanatically categories, and one only Luster had comes off',
            !$result->hasErrors() && $categories() === $both,
            json_encode($categories()) . ' ' . $result->toText()
        );
        $sources['a']->exec('DELETE FROM `fanatic_listing_categories` WHERE listing_id = 1 AND category_id = 1');
        $result = $import($sources['a'], 'skip');
        $report->check('Fanatically Skip: a listing that has categories keeps them', !$result->hasErrors() && $categories() === $both, json_encode($categories()));
        $sources['a']->exec('DELETE FROM `fanatic_listing_categories` WHERE listing_id = 1');
        $result = $import($sources['a'], 'overwrite');
        $report->check(
            'Fanatically Overwrite: a listing with no categories in Fanatically has none',
            !$result->hasErrors() && $categories() === ['all' => [], 'catid' => '', 'category_id' => null],
            json_encode($categories()) . ' ' . $result->toText()
        );

        // Unit 6-4b: where Fanatically's category links lead (the import's CATEGORY_SLUG
        // records, worked out in the old database's own sort order), followed with the
        // bridge's own SQL. Both sites have an 'FN Anime', so only a site's key finds it.
        $animeB = (int) $site->value(
            "SELECT target_id FROM lstr_import_records WHERE source = ? AND entity = 'category' AND external_id = '1'",
            [FanaticallySourceKey::refSource($keyOf('b'))]
        );
        $leads = [
            'a fn-anime' => FanaticallyBridgeResolver::category($target, 'fn-anime', $keyOf('a')),
            'a fn-music' => FanaticallyBridgeResolver::category($target, 'fn-music', $keyOf('a')),
            'a 1'        => FanaticallyBridgeResolver::category($target, '1', $keyOf('a')),
            'b fn-anime' => FanaticallyBridgeResolver::category($target, 'fn-anime', $keyOf('b')),
            'fn-anime'   => FanaticallyBridgeResolver::category($target, 'fn-anime', ''),
        ];
        $report->check(
            "Fanatically: each site's old category links lead to its own categories",
            $leads === ['a fn-anime' => $anime, 'a fn-music' => $music, 'a 1' => $anime, 'b fn-anime' => $animeB, 'fn-anime' => null]
                && $animeB > 0 && $animeB !== $anime,
            json_encode($leads) . " anime={$anime} music={$music} animeB={$animeB}"
        );

        self::fanaticallyAddressLock($report, $site, $sources['a'], $import, $addressLock->nameFor($moon, 'fan-a@example.com'));
        self::fanaticallyMemberLock($report, $site, $sources['a'], $import, $addressLock, $moon);
        self::fanaticallyDeletes($report, $site);
        self::fanaticallyPictures($report, $site, $sources['a'], $target, $runLock, $locks, $moon, $keyOf('a'));
    }

    /**
     * Importing site A's pictures again, on a real server, once its records are in
     * Luster without them (the picture SQL: reading a record's picture, the one
     * UPDATE that fills it in, and a new code's empty file name in a NOT NULL
     * column). Keep existing fills in each one, an affiliate's two placements with
     * a file each, and a second run keeps them. Overwrite finds them the same and
     * stores nothing new, replaces and names one changed in Luster (whose file
     * stays), and never blanks one Fanatically can't give. A listing with no
     * settings row gets one for its picture.
     */
    /**
     * Fanatically's optional parts (KIM, Wishlist, queued updates and so on) checked on
     * a real server, where they're asked with SHOW TABLES and INFORMATION_SCHEMA, not
     * SQLite's own tables. Every part gets an answer, and a check the server refuses
     * stops the Preview and Run, naming the part, instead of skipping it.
     */
    private static function fanaticallyChecks(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $database = $server->createDatabase('fnsourced');
        LegacyTables::fanatically($server->connect($database), 'd');
        $options = ImportOptions::fromPost([
            'source' => 'fanatically', 'conflict_strategy' => 'skip', 'fn_table_prefix' => 'fanatic_',
            'import_listings' => '1', 'import_members' => '1', 'import_wishlist' => '1', 'fn_import_adoption' => '1',
        ]);
        $target  = $site->luster()->pdo();
        $adapter = new FanaticallyImportSource($site->root . '/public');
        $adapter->useOwnConnection(static fn(): \PDO => $site->luster()->pdo());
        $notes   = static fn(array $rows): array => array_merge(...array_map(static fn(array $row): array => $row['warnings'], $rows));

        $rows  = $adapter->preview($server->connect($database), $target, $options)->rows;
        $types = array_column($rows, 'type');
        $report->check('Fanatically checks: every optional part gets an answer', !in_array('Fanatically database', $types, true), implode("\n", $notes($rows)));
        $report->check('Fanatically checks: its Wishlist and adoption tables are found', in_array('Wishlist', $types, true) && in_array('Adoption Applications', $types, true), implode(', ', $types));
        $unread = array_filter($notes($rows), static fn(string $note): bool => str_starts_with($note, "Couldn't check"));
        $report->check('Fanatically checks: every Preview count is read', $unread === [] && !in_array(true, array_column($rows, 'unread'), true), implode("\n", $unread));

        // The server refuses the column checks: queued updates can't be checked.
        /** @var HookedPdo $refusing */
        $refusing = $server->connect($database, HookedPdo::class);
        $refusing->beforeStatement = static function (string $sql): void {
            if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
                throw new \PDOException('Refused for the check');
            }
        };
        $rows = $adapter->preview($refusing, $target, $options)->rows;
        $report->check(
            'Fanatically checks: a check the server refuses stops the Preview, naming the part',
            count($rows) === 1 && $rows[0]['type'] === 'Fanatically database'
                && str_contains($rows[0]['warnings'][0] ?? '', 'queued member updates (the pending_update column in fanatic_members)'),
            implode("\n", $notes($rows))
        );
        $listingsBefore = (int) $site->value('SELECT COUNT(*) FROM owned');
        $result = $adapter->run($refusing, $target, $options);
        $report->check(
            'Fanatically checks: and stops Run before anything is written',
            count($result->rows) === 1 && $result->rows[0]['type'] === 'Fanatically database'
                && (int) $site->value('SELECT COUNT(*) FROM owned') === $listingsBefore,
            $result->toText()
        );
    }

    /**
     * Unit 7-4a: the Fanatically Preview walks the import the way Run does, so on a
     * real server its Owned Listings and Members numbers are Run's, with addresses
     * compared by each member table's own collation (AddressMatcher's temporary tables,
     * on a connection of its own): café@ and cafe@ are one address under
     * utf8mb4_unicode_ci and under an accent-insensitive NO PAD collation; a trailing
     * space is the same address under PAD SPACE, and another one under NO PAD. Skip
     * first, then Overwrite on top of it.
     */
    private static function previewMatchesRun(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $name   = $server->createDatabase('fnwalk');
        $source = $server->connect($name);
        LegacyTables::fanatically($source, 'w');
        foreach (['listings', 'members', 'categories', 'listing_categories', 'joined', 'joined_categories', 'wishlist', 'affiliates', 'adoption_applications', 'codes'] as $table) {
            $source->exec("DELETE FROM `fanatic_{$table}`");
        }
        $source->exec("INSERT INTO `fanatic_listings` (id, title, subject, url) VALUES
            (1, 'Walk New', 'Walk New', 'https://walk.example.com/new/'),
            (2, 'Walk Pad', 'Walk Pad', 'https://walk.example.com/pad/'),
            (3, 'Walk NoPad', 'Walk NoPad', 'https://walk.example.com/nopad/')");
        $add = $source->prepare("INSERT INTO `fanatic_members` (listing_id, name, email, country) VALUES (?, 'Walking Fan', ?, 'Peru')");
        foreach ([
            [1, 'café@example.com'], [1, 'cafe@example.com'], [1, 'Plain@Example.com'],
            [2, 'pad@example.com'], [2, 'cafe@example.com'],
            [3, 'pad@example.com'], [3, 'café@example.com'], [3, 'cafe@example.com'],
        ] as [$listing, $email]) {
            $add->execute([$listing, $email]);
        }

        // Luster has Walk Pad and Walk NoPad already, each with a member at
        // 'pad@example.com ' (a trailing space): one table compares PAD SPACE, the other NO PAD.
        $pdo   = $site->pdo();
        $find  = $pdo->prepare('SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLLATIONS WHERE COLLATION_NAME = ?');
        $noPad = null;
        foreach (['utf8mb4_0900_ai_ci', 'utf8mb4_unicode_nopad_ci'] as $collation) {
            $find->execute([$collation]);
            if ($find->fetchColumn() !== false) {
                $noPad = $collation;
                break;
            }
        }
        $padded = $noPad === null ? null : (int) $pdo->query("SELECT 'pad@example.com ' = 'pad@example.com' COLLATE {$noPad}")->fetchColumn();
        if (!$report->check("Preview walk: the server has an accent-insensitive NO PAD collation ({$noPad})", $padded === 0, var_export($padded, true))) {
            return;
        }
        $addListing = $pdo->prepare("INSERT INTO owned (dbtable, title, subject, email, url, status, additional) VALUES (?, ?, ?, '', ?, 2, '')");
        foreach ([['walk_pad', 'utf8mb4_unicode_ci', 'Walk Pad', 'https://walk.example.com/pad/'], ['walk_nopad', $noPad, 'Walk NoPad', 'https://walk.example.com/nopad/']] as [$table, $collation, $title, $url]) {
            $pdo->exec("CREATE TABLE `{$table}` (
                `email` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL, `name` VARCHAR(100) NOT NULL DEFAULT '',
                `country` VARCHAR(100) NOT NULL DEFAULT '', `url` VARCHAR(500) NOT NULL DEFAULT '', `pending` TINYINT(1) NOT NULL DEFAULT 0,
                `password` VARCHAR(255) NOT NULL DEFAULT '', `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1,
                `added` DATE NULL, PRIMARY KEY (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("INSERT INTO `{$table}` (email, name) VALUES ('pad@example.com ', 'Padded Fan')");
            $addListing->execute([$table, $title, $title, $url]);
        }

        $rowOf = static function (array $rows, string $type): array {
            foreach ($rows as $row) {
                if ($row['type'] === $type) {
                    return $row;
                }
            }
            return ['warnings' => ["no {$type} row"], 'skipped_items' => null];
        };
        $four    = static fn(array $row): string => json_encode([$row['created'] ?? null, $row['updated'] ?? null, $row['unchanged'] ?? null, $row['not_imported'] ?? null]) ?: '';
        $choices = [
            'source' => 'fanatically', 'fn_table_prefix' => 'fanatic_', 'fn_source_id' => 'walk-check',
            'import_listings' => '1', 'import_members' => '1',
        ];
        $expected = [
            // café@/cafe@ are one address in the new listing and in NoPad; pad@ is Pad's
            // padded member, and a new one in NoPad.
            'skip'      => ['Owned Listings' => '[1,0,2,0]', 'Members' => '[5,0,3,0]'],
            'overwrite' => ['Owned Listings' => '[0,3,0,0]', 'Members' => '[0,8,0,0]'],
        ];
        foreach ($expected as $strategy => $numbers) {
            $preview = null;
            try {
                $result = self::runAsImportPage(new FanaticallyImportSource($site->root . '/public'), $source, $site, ['conflict_strategy' => $strategy] + $choices,
                    static function (ImportPreview $seen) use (&$preview): void {
                        $preview = $seen;
                    });
            } catch (\Throwable $e) {
                $report->fail("Preview walk, {$strategy}: the import ran", get_class($e) . ': ' . $e->getMessage());
                return;
            }
            foreach ($numbers as $type => $want) {
                $p = $rowOf($preview->rows, $type);
                $r = $rowOf($result->rows, $type);
                $report->check(
                    "Preview walk, {$strategy}: the Preview's {$type} numbers are Run's ({$want})",
                    empty($p['unread']) && $four($p) === $want && $four($r) === $want && ($p['skipped_items'] ?? null) === ($r['skipped_items'] ?? false),
                    "preview {$four($p)}, run {$four($r)}\n" . implode("\n", $p['warnings']) . "\n" . $result->toText()
                );
            }
        }

        $emails = static fn(string $table): array => array_map('strval', array_column($site->rows("SELECT email FROM `{$table}` ORDER BY email"), 'email'));
        $report->check(
            'Preview walk: and Run saved what it said (a padded address kept under PAD SPACE, a second one under NO PAD)',
            $emails('walk_pad') === ['cafe@example.com', 'pad@example.com '] && count($emails('walk_nopad')) === 3,
            json_encode(['walk_pad' => $emails('walk_pad'), 'walk_nopad' => $emails('walk_nopad')]) ?: ''
        );

        self::previewWalkEdges($report, $server, $site, $rowOf, $four);
    }

    /**
     * Unit 7-4a: two more places the Preview has to ask the database what Run asks it.
     *  - What Skip fills in: a description of spaces is blank under PAD SPACE, and Run
     *    counts the fill only when the row really changes (the same spaces from
     *    Fanatically change nothing).
     *  - One member table named two ways by two listings: where the server ignores
     *    capitals in table names it's one table, so a member the first brings is there
     *    when the second brings the same address; where it doesn't, they're two tables.
     *  - Unit 7-4b, queued updates: two requests for one member (café@ and cafe@, in two
     *    Fanatically listings going into one): the second finds the first waiting.
     */
    private static function previewWalkEdges(Report $report, DatabaseServer $server, LusterSite $site, \Closure $rowOf, \Closure $four): void
    {
        $name   = $server->createDatabase('fnwalkedges');
        $source = $server->connect($name);
        LegacyTables::fanatically($source, 'e');
        foreach (['listings', 'members', 'categories', 'listing_categories', 'joined', 'joined_categories', 'wishlist', 'affiliates', 'adoption_applications', 'codes'] as $table) {
            $source->exec("DELETE FROM `fanatic_{$table}`");
        }
        $source->exec("INSERT INTO `fanatic_listings` (id, title, subject, url, description) VALUES
            (1, 'Edge Spaces', 'Edge Spaces', 'https://edges.example.com/spaces/', 'From Fanatically'),
            (2, 'Edge Same', 'Edge Same', 'https://edges.example.com/same/', '   '),
            (3, 'Edge Empty', 'Edge Empty', 'https://edges.example.com/empty/', 'From Fanatically'),
            (4, 'Edge Alias One', 'Edge Alias One', 'https://edges.example.com/alias-one/', ''),
            (5, 'Edge Alias Two', 'Edge Alias Two', 'https://edges.example.com/alias-two/', ''),
            (6, 'Edge Cafe', 'Edge Cafe', 'https://edges.example.com/cafe/', ''),
            (7, 'Edge Cafe Again', 'Edge Cafe Again', 'https://edges.example.com/cafe/', '')");
        // Unit 7-4b: 6 and 7 go into one new Luster listing, where café@ and cafe@ are one
        // member, and both ask for a change: the first is queued, the second finds it
        // waiting (lstr_pending_updates.member_email compares them as one too).
        $source->exec("INSERT INTO `fanatic_members` (listing_id, name, email, country, pending_update) VALUES
            (4, 'Same Fan', 'same@example.com', 'Peru', '{\"name\":\"Alias\"}'), (5, 'Same Fan', 'same@example.com', 'Peru', NULL),
            (6, 'Cafe Fan', 'café@example.com', 'Peru', '{\"name\":\"First\"}'), (7, 'Cafe Fan', 'cafe@example.com', 'Peru', '{\"name\":\"Second\"}')");
        // Unit 7-4c (F14): KIM. café@ on Edge Alias One, where Luster's KIM list has cafe@
        // (one address under its collation: unchanged, never a duplicate), and café@ then
        // cafe@ on the new café listing (the first is new, the second is found).
        $source->exec("CREATE TABLE `fanatic_kim` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `listing_id` INT NOT NULL DEFAULT 0, `name` VARCHAR(255) NOT NULL DEFAULT '',
            `email` VARCHAR(255) NOT NULL DEFAULT '', `url` VARCHAR(255) NOT NULL DEFAULT '', `notes` TEXT NULL,
            `is_approved` TINYINT NOT NULL DEFAULT 1, `added_at` DATETIME NULL
        ) ENGINE=InnoDB");
        $source->exec("INSERT INTO `fanatic_kim` (listing_id, name, email) VALUES
            (4, 'Cafe Kim', 'café@example.com'), (6, 'Cafe Kim', 'café@example.com'), (7, 'Cafe Kim Again', 'cafe@example.com')");

        $pdo        = $site->pdo();
        $ignoreCase = $server->capitalsRule() !== 0;
        $memberDdl  = static fn(string $table): string => "CREATE TABLE `{$table}` (
            `email` VARCHAR(255) NOT NULL, `name` VARCHAR(100) NOT NULL DEFAULT '', `country` VARCHAR(100) NOT NULL DEFAULT '',
            `url` VARCHAR(500) NOT NULL DEFAULT '', `pending` TINYINT(1) NOT NULL DEFAULT 0, `password` VARCHAR(255) NOT NULL DEFAULT '',
            `showemail` TINYINT(1) NOT NULL DEFAULT 1, `showurl` TINYINT(1) NOT NULL DEFAULT 1, `added` DATE NULL, PRIMARY KEY (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $pdo->exec($memberDdl('EdgeAlias'));
        if (!$ignoreCase) {
            $pdo->exec($memberDdl('edgealias'));
        }
        $addListing  = $pdo->prepare("INSERT INTO owned (dbtable, title, subject, email, url, status, additional) VALUES (?, ?, ?, '', ?, 2, '')");
        $addSettings = $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, description) VALUES (?, ?)');
        $listingIds  = []; // title => Luster listing
        foreach ([
            ['edge_spaces', 'Edge Spaces', 'https://edges.example.com/spaces/', '   '],
            ['edge_same', 'Edge Same', 'https://edges.example.com/same/', '   '],
            ['edge_empty', 'Edge Empty', 'https://edges.example.com/empty/', ''],
            ['EdgeAlias', 'Edge Alias One', 'https://edges.example.com/alias-one/', null],
            ['edgealias', 'Edge Alias Two', 'https://edges.example.com/alias-two/', null],
        ] as [$table, $title, $url, $description]) {
            $addListing->execute([$table, $title, $title, $url]);
            $listingIds[$title] = (int) $pdo->lastInsertId();
            if ($description !== null) {
                $addSettings->execute([$listingIds[$title], $description]);
            }
        }
        // Unit 7-4b: a request left at Edge Alias One for SAME@ (someone who was there
        // before). Adding same@ clears it first, by member_email's own `=`, so same@'s own
        // request is queued, not "another one is waiting".
        $pdo->prepare("INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (?, 'SAME@example.com', '{\"name\":\"Before\"}')")
            ->execute([$listingIds['Edge Alias One']]);
        // Unit 7-4c: Luster's KIM list has cafe@ on Edge Alias One already.
        AddonAutoInstaller::ensureInstalled($pdo, KimAddon::class);
        $pdo->prepare("INSERT INTO lstr_kim_members (fanlisting_id, name, email, password, pending) VALUES (?, 'Cafe Here', 'cafe@example.com', '', 0)")
            ->execute([$listingIds['Edge Alias One']]);

        $choices  = [
            'source' => 'fanatically', 'fn_table_prefix' => 'fanatic_', 'fn_source_id' => 'walk-edges',
            'import_listings' => '1', 'import_members' => '1', 'import_kim' => '1',
        ];
        $expected = [
            // Spaces and the empty one are filled in; the same spaces change nothing. The
            // café listing is new, and its second Fanatically listing takes nothing of its own.
            'skip'      => [
                'Owned Listings'         => '[1,2,4,0]',
                'Members'                => $ignoreCase ? '[2,0,2,0]' : '[3,0,1,0]',
                'Pending Member Updates' => '[2,0,0,1]',
                'KIM List'               => '[1,0,2,0]',
            ],
            'overwrite' => [
                'Owned Listings'         => '[0,6,1,0]',
                'Members'                => '[0,4,0,0]',
                'Pending Member Updates' => '[0,0,2,1]', // the first two still waiting, the third still finds its one
                'KIM List'               => '[0,3,0,0]',
            ],
        ];
        $rule = $ignoreCase ? 'capitals ignored in table names' : 'capitals count in table names';
        foreach ($expected as $strategy => $numbers) {
            $preview = null;
            try {
                $result = self::runAsImportPage(new FanaticallyImportSource($site->root . '/public'), $source, $site, ['conflict_strategy' => $strategy] + $choices,
                    static function (ImportPreview $seen) use (&$preview): void {
                        $preview = $seen;
                    });
            } catch (\Throwable $e) {
                $report->fail("Preview walk edges, {$strategy}: the import ran", get_class($e) . ': ' . $e->getMessage());
                return;
            }
            foreach ($numbers as $type => $want) {
                $p = $rowOf($preview->rows, $type);
                $r = $rowOf($result->rows, $type);
                $report->check(
                    "Preview walk edges, {$strategy} ({$rule}): the Preview's {$type} numbers are Run's ({$want})",
                    empty($p['unread']) && $four($p) === $want && $four($r) === $want && ($p['skipped_items'] ?? null) === ($r['skipped_items'] ?? false),
                    "preview {$four($p)}, run {$four($r)}\n" . implode("\n", $p['warnings']) . "\n" . $result->toText()
                );
            }
        }
    }

    private static function fanaticallyPictures(
        Report $report,
        LusterSite $site,
        \PDO $source,
        \PDO $target,
        MemberTableClaims $runLock,
        ImportLocks $locks,
        int $moon,
        string $key
    ): void {
        $png       = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $publicDir = $site->root . '/public';
        $oldSite   = $site->root . '/fanatically-a';
        $given     = [
            'images/listings/moon.png'           => 'moon',
            'images/affiliates/1/friend.png'     => 'friend',
            'images/codes/1/88x31/fn-button.png' => 'code',
            'images/codes/0/88x31/fn-button.png' => 'collective code',
            'images/joined/joined.png'           => 'joined',
            'images/wishlist/dream.png'          => 'wish',
        ];
        foreach ($given as $path => $tail) {
            if (!is_dir(dirname($oldSite . '/' . $path))) {
                mkdir(dirname($oldSite . '/' . $path), 0777, true);
            }
            file_put_contents($oldSite . '/' . $path, $png . $tail);
        }
        $source->exec("UPDATE `fanatic_listings` SET image_file = 'images/listings/moon.png' WHERE id = 1");
        $source->exec("UPDATE `fanatic_affiliates` SET image_file = 'images/affiliates/1/friend.png' WHERE id = 1");
        $source->exec("UPDATE `fanatic_joined` SET image_file = 'images/joined/joined.png' WHERE id = 1");
        $source->exec("UPDATE `fanatic_wishlist` SET image_file = 'images/wishlist/dream.png' WHERE id = 1");

        // The connection the locks are on: named locks belong to one connection.
        $import = static function (string $strategy) use ($report, $source, $target, $runLock, $locks, $publicDir, $oldSite): ?ImportResult {
            $adapter = new FanaticallyImportSource($publicDir);
            $adapter->useLocks($locks);
            $options = ImportOptions::fromPost([
                'source'            => 'fanatically',
                'conflict_strategy' => $strategy,
                'fn_table_prefix'   => 'fanatic_',
                'image_path'        => $oldSite,
                'import_listings'   => '1',
                'import_joined'     => '1',
                'import_wishlist'   => '1',
                'import_affiliates' => '1',
                'import_codes'      => '1',
            ]);
            try {
                return $runLock->run(static fn(): ImportResult => $adapter->run($source, $target, $options));
            } catch (\Throwable $e) {
                $report->fail("Fanatically pictures, {$strategy}: the import ran", get_class($e) . ': ' . $e->getMessage());
                return null;
            }
        };

        // Each of site A's records: its uploads folder and the file Luster has for it.
        $refSource = FanaticallySourceKey::refSource($key);
        $recorded  = static fn(string $table, string $entity): array => array_map('strval', array_column($site->rows(
            "SELECT t.image FROM `{$table}` t JOIN lstr_import_records r ON r.target_id = t.id
              WHERE r.entity = ? AND r.source = ? ORDER BY r.placement",
            [$entity, $refSource]
        ), 'image'));
        $pictures = static function () use ($site, $moon, $key, $recorded): array {
            $codes      = array_column($site->rows(
                'SELECT import_ref, filename FROM lstr_codes WHERE import_ref IN (?, ?)',
                [FanaticallySourceKey::codeRef($key, 1), FanaticallySourceKey::codeRef($key, 2)]
            ), 'filename', 'import_ref');
            $affiliates = $recorded('lstr_affiliates', ImportRecordRepo::AFFILIATE);
            return [
                'listing'         => ['listings', (string) $site->value('SELECT image FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$moon])],
                'affiliate 1'     => ['affiliates', $affiliates[0] ?? ''],
                'affiliate 2'     => ['affiliates', $affiliates[1] ?? ''],
                'code'            => ['codes', (string) ($codes[FanaticallySourceKey::codeRef($key, 1)] ?? '')],
                'collective code' => ['codes', (string) ($codes[FanaticallySourceKey::codeRef($key, 2)] ?? '')],
                'joined'          => ['joined', $recorded('lstr_joined', ImportRecordRepo::JOINED)[0] ?? ''],
                'wish'            => ['wishlist', $recorded('lstr_wishlist', ImportRecordRepo::WISHLIST)[0] ?? ''],
            ];
        };
        $names = static fn(): array => array_map(static fn(array $picture): string => $picture[1], $pictures());
        // What's in each record's file, by the word each test picture ends with.
        $shown = static function () use ($pictures, $publicDir, $png): array {
            $shown = [];
            foreach ($pictures() as $label => [$folder, $file]) {
                $path  = "{$publicDir}/uploads/{$folder}/{$file}";
                $bytes = $file !== '' && is_file($path) ? (string) file_get_contents($path) : null;
                $shown[$label] = $bytes === null ? null : (str_starts_with($bytes, $png) ? substr($bytes, strlen($png)) : '(something else)');
            }
            return $shown;
        };
        $fanatically = [
            'listing' => 'moon', 'affiliate 1' => 'friend', 'affiliate 2' => 'friend', 'code' => 'code',
            'collective code' => 'collective code', 'joined' => 'joined', 'wish' => 'wish',
        ];
        $uploads = static function () use ($publicDir): array {
            $base  = str_replace('\\', '/', $publicDir . '/uploads/');
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($publicDir . '/uploads', \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && $file->getFilename() !== '.htaccess') {
                    $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($base));
                }
            }
            sort($files);
            return $files;
        };
        $sum  = static fn(ImportResult $result, string $key): int => (int) array_sum(array_column($result->imageRows, $key));
        $list = static fn(ImportResult $result, string $key): array => array_merge([], ...array_column($result->imageRows, $key));

        $codes = [$pictures()['code'][1], $pictures()['collective code'][1]];
        $report->check('Fanatically pictures: before, site A\'s codes have an empty file name, not Fanatically\'s', $codes === ['', ''], json_encode($codes));
        $start = $uploads();

        // Keep existing fills in every missing picture.
        if (($result = $import('skip')) === null) {
            return;
        }
        $report->check('Fanatically pictures, Keep existing: no errors', !$result->hasErrors(), $result->toText());
        $report->check('Fanatically pictures, Keep existing: every missing picture is filled in', $shown() === $fanatically, json_encode($shown()));
        $filled = $names();
        $report->check(
            'Fanatically pictures, Keep existing: each record has a file of its own, the affiliate\'s two placements too',
            count(array_unique($filled)) === 7 && $sum($result, 'copied') === 7 && count(array_diff($uploads(), $start)) === 7,
            json_encode($filled) . ', copied ' . $sum($result, 'copied')
        );
        $after = $uploads();

        // Again: they're all there, so they're kept and nothing is copied.
        if (($result = $import('skip')) === null) {
            return;
        }
        $report->check(
            'Fanatically pictures, Keep existing again: every picture is kept, nothing is copied',
            !$result->hasErrors() && $sum($result, 'copied') === 0 && $sum($result, 'kept') === 7 && $names() === $filled && $uploads() === $after,
            'copied ' . $sum($result, 'copied') . ', kept ' . $sum($result, 'kept') . ' ' . $result->toText()
        );

        // Overwrite: Luster's are the same, so there's no second copy.
        if (($result = $import('overwrite')) === null) {
            return;
        }
        $report->check(
            'Fanatically pictures, Overwrite: pictures that are the same aren\'t copied again',
            !$result->hasErrors() && $sum($result, 'copied') === 0 && $sum($result, 'already') === 7 && $list($result, 'replaced_images') === []
                && $names() === $filled && $uploads() === $after,
            'copied ' . $sum($result, 'copied') . ', already there ' . $sum($result, 'already') . ' ' . $result->toText()
        );

        // Overwrite replaces a picture changed in Luster, names it, and leaves the owner's file.
        file_put_contents("{$publicDir}/uploads/listings/owner-upload.png", $png . 'mine');
        $target->prepare("UPDATE lstr_fanlisting_settings SET image = 'owner-upload.png' WHERE fanlisting_id = ?")->execute([$moon]);
        if (($result = $import('overwrite')) === null) {
            return;
        }
        $report->check(
            'Fanatically pictures, Overwrite: a picture changed in Luster is replaced and named, and the owner\'s file stays',
            !$result->hasErrors() && $shown() === $fanatically && $sum($result, 'copied') === 1
                && $list($result, 'replaced_images') === ["Listing 'FN Moon'"] && is_file("{$publicDir}/uploads/listings/owner-upload.png"),
            json_encode($shown()) . ' ' . $result->toText()
        );

        // A picture Fanatically can't give is never blanked.
        $joined = $names()['joined'];
        unlink($oldSite . '/images/joined/joined.png');
        if (($result = $import('overwrite')) === null) {
            return;
        }
        $report->check(
            'Fanatically pictures, Overwrite: a picture Fanatically can\'t give is listed and Luster\'s stays',
            !$result->hasErrors() && $names()['joined'] === $joined && $shown()['joined'] === 'joined' && count($list($result, 'missing_images')) === 1,
            json_encode($list($result, 'missing_images')) . ' ' . $result->toText()
        );

        // A listing with no settings row, and no description in Fanatically to make one
        // with: Keep existing makes one holding just its picture (one INSERT ... SELECT).
        $target->prepare('DELETE FROM lstr_fanlisting_settings WHERE fanlisting_id = ?')->execute([$moon]);
        if (($result = $import('skip')) === null) {
            return;
        }
        $justThePicture = (int) $site->value(
            "SELECT COUNT(*) FROM lstr_fanlisting_settings
              WHERE fanlisting_id = ? AND description IS NULL AND last_updated IS NULL AND approved_by = '' AND queue_updates = 0",
            [$moon]
        );
        $report->check(
            'Fanatically pictures, Keep existing: a listing with no settings row gets one holding just its picture',
            !$result->hasErrors() && $shown()['listing'] === 'moon' && $sum($result, 'copied') === 1 && $justThePicture === 1,
            json_encode($site->rows('SELECT * FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$moon])) . ' ' . $result->toText()
        );

        // And Overwrite puts Fanatically's settings back, without copying the picture again.
        if (($result = $import('overwrite')) === null) {
            return;
        }
        $lastUpdated = (string) $site->value('SELECT last_updated FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$moon]);
        $report->check(
            'Fanatically pictures, Overwrite: that listing gets its settings back, and its picture isn\'t copied again',
            !$result->hasErrors() && $sum($result, 'copied') === 0 && $shown()['listing'] === 'moon' && $lastUpdated === '2024-02-02',
            "last_updated {$lastUpdated}, copied " . $sum($result, 'copied') . ' ' . $result->toText()
        );
    }

    /**
     * A queued update on a real server while another connection holds that member's
     * address lock, as a fan's own update or an approval would: nothing is written
     * for them, and once it's free the next import updates the request, once.
     *
     * @param \Closure(\PDO, string): ImportResult $import
     */
    private static function fanaticallyAddressLock(Report $report, LusterSite $site, \PDO $source, \Closure $import, string $lockName): void
    {
        $source->exec("UPDATE `fanatic_members` SET pending_update = '{\"name\":\"Fan A Again\"}'");
        $state = static fn(): string => json_encode([
            $site->rows("SELECT changes FROM lstr_pending_updates WHERE member_email = 'fan-a@example.com'"),
            $site->rows("SELECT fingerprint FROM lstr_import_records WHERE entity = 'queued_update' ORDER BY id"),
        ]);
        $before = $state();

        $other = $site->pdo();
        $held  = $other->prepare('SELECT GET_LOCK(?, 5)');
        $held->execute([$lockName]);
        $report->check('Fanatically queue: another connection holds the address lock', (string) $held->fetchColumn() === '1');
        try {
            $busy = $import($source, 'overwrite');
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
        $row = [];
        foreach ($busy->rows as $candidate) {
            if ($candidate['type'] === 'Pending Member Updates') {
                $row = $candidate;
            }
        }
        $reasons = implode(' ', array_column($row['skipped_items'] ?? [], 'reason'));
        $report->check('Fanatically queue: a busy address is reported', str_contains($reasons, "Someone was using this member's address"), $reasons);
        $report->check('Fanatically queue: a busy address changes neither the request nor its history', $state() === $before, $state());

        $free = $import($source, 'overwrite');
        $requests = array_column($site->rows("SELECT changes FROM lstr_pending_updates WHERE member_email = 'fan-a@example.com'"), 'changes');
        $report->check(
            'Fanatically queue: once it\'s free, the request is updated, once',
            !$free->hasErrors() && $requests === ['{"name":"Fan A Again"}'],
            json_encode($requests) . ' ' . $free->toText()
        );
    }

    /**
     * A new member's address held by another connection while a Fanatically import
     * adds them, on a real server, as a fan joining at that moment would: they're
     * reported busy and not added, and the other members still go through. Once it's
     * free the next import adds them, once, after clearing what was left at their
     * free address (a reset link, a request that isn't held, the Collective Update
     * link), keeping a held request.
     *
     * @param \Closure(\PDO, string): ImportResult $import
     */
    private static function fanaticallyMemberLock(
        Report $report,
        LusterSite $site,
        \PDO $source,
        \Closure $import,
        MemberAddressLock $addressLock,
        int $moon
    ): void {
        $email = 'fan-new@example.com';
        $source->prepare("INSERT INTO `fanatic_members` (listing_id, name, email, country, joined_at) VALUES (1, 'Fan New', ?, 'Canada', '2016-06-06 00:00:00')")
               ->execute([$email]);
        $table = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$moon]);
        $count = static fn(): int => (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = ?", [$email]);
        $left  = static fn(): array => [
            'resets'  => (int) $site->value('SELECT COUNT(*) FROM lstr_fan_password_resets WHERE fanlisting_id = ? AND email = ?', [$moon, $email]),
            'waiting' => (int) $site->value('SELECT COUNT(*) FROM lstr_pending_updates WHERE fanlisting_id = ? AND member_email = ? AND review_state IS NULL', [$moon, $email]),
            'held'    => (int) $site->value('SELECT COUNT(*) FROM lstr_pending_updates WHERE fanlisting_id = ? AND member_email = ? AND review_state IS NOT NULL', [$moon, $email]),
            'tokens'  => (int) $site->value('SELECT COUNT(*) FROM lstr_collective_update_tokens WHERE email = ?', [$email]),
        ];
        $membersRow = static function (ImportResult $result): array {
            foreach ($result->rows as $row) {
                if ($row['type'] === 'Members') {
                    return $row;
                }
            }
            return ['errors' => ['no Members row'], 'skipped_items' => [], 'imported' => 0];
        };

        // What someone who had this address before left behind.
        $other = $site->pdo();
        $other->prepare('INSERT INTO lstr_fan_password_resets (fanlisting_id, email, token_hash, expires_at) VALUES (?, ?, ?, ?)')
              ->execute([$moon, $email, str_repeat('a', 64), '2999-01-01 00:00:00']);
        $other->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes) VALUES (?, ?, ?)')
              ->execute([$moon, $email, '{"name":"Waiting"}']);
        $other->prepare('INSERT INTO lstr_pending_updates (fanlisting_id, member_email, changes, review_state) VALUES (?, ?, ?, ?)')
              ->execute([$moon, $email, '{"name":"Held"}', 'address_moved']);
        $other->prepare('INSERT INTO lstr_collective_update_tokens (token_hash, email, expires_at) VALUES (?, ?, ?)')
              ->execute([str_repeat('b', 64), $email, '2999-01-01 00:00:00']);
        $everything = ['resets' => 1, 'waiting' => 1, 'held' => 1, 'tokens' => 1];

        $lockName = $addressLock->nameFor($moon, $email);
        $held     = $other->prepare('SELECT GET_LOCK(?, 5)');
        $held->execute([$lockName]);
        $report->check("Fanatically members: another connection holds a new member's address lock", (string) $held->fetchColumn() === '1');
        try {
            $busy = $import($source, 'overwrite');
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
        $row     = $membersRow($busy);
        $reasons = [];
        foreach ($row['skipped_items'] as $item) {
            if ($item['label'] === $email) {
                $reasons[] = $item['reason'];
            }
        }
        $report->check(
            "Fanatically members: a busy address is reported, and that member isn't added or cleared",
            $reasons === [ImportLocks::MEMBER_ADDRESS_BUSY] && $count() === 0 && $left() === $everything,
            json_encode([$reasons, $count(), $left()])
        );
        $report->check(
            'Fanatically members: the other members still go through',
            $row['errors'] === [] && $row['imported'] > 0,
            json_encode([$row['errors'], $row['imported']])
        );

        $free = $import($source, 'skip');
        $report->check(
            "Fanatically members: once it's free, the next import adds them, once",
            !$free->hasErrors() && $count() === 1,
            "found {$count()} " . $free->toText()
        );
        $report->check(
            'Fanatically members: their free address was cleared first, except the held request',
            $left() === ['resets' => 0, 'waiting' => 0, 'held' => 1, 'tokens' => 0],
            json_encode($left())
        );
        $import($source, 'skip');
        $report->check('Fanatically members: importing again never adds them twice', $count() === 1, "found {$count()}");

        // The held request was only there to be kept; later checks don't expect it.
        $other->prepare('DELETE FROM lstr_pending_updates WHERE fanlisting_id = ? AND member_email = ?')->execute([$moon, $email]);
    }

    /**
     * Deleting imported rows on a real server: a delete that fails partway takes
     * nothing with it (InnoDB takes back the row and its import record together),
     * an uninstall whose table can't be dropped puts its records back (a drop can't
     * be inside a transaction), and a delete that works takes both.
     */
    private static function fanaticallyDeletes(Report $report, LusterSite $site): void
    {
        $db      = $site->luster();
        $pdo     = $db->pdo();
        $records = ImportRecordRepo::for($db);
        $before  = (int) $site->value('SELECT COUNT(*) FROM lstr_import_records');
        $wish    = (int) $site->value("SELECT MIN(id) FROM lstr_wishlist WHERE subject = 'FN Dream'");
        $left    = static fn(): array => [
            'wish'   => (int) $site->value('SELECT COUNT(*) FROM lstr_wishlist WHERE id = ?', [$wish]),
            'record' => (int) $site->value("SELECT COUNT(*) FROM lstr_import_records WHERE entity = 'wishlist' AND target_id = ?", [$wish]),
        ];

        try {
            $records->deleteWithRecords(ImportRecordRepo::WISHLIST, [$wish], static function () use ($pdo, $wish): void {
                $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = ?')->execute([$wish]);
                throw new \RuntimeException('Stopped on purpose');
            });
            $report->fail('Fanatically deletes: a delete that fails is reported', 'it went through');
        } catch (\RuntimeException $e) {
            $report->check('Fanatically deletes: a delete that fails is reported', $e->getMessage() === 'Stopped on purpose', $e->getMessage());
        }
        $report->check('Fanatically deletes: a delete that fails keeps the row and its import record', $left() === ['wish' => 1, 'record' => 1], json_encode($left()));

        try {
            $records->dropWithRecords(ImportRecordRepo::ADOPTION, static fn(): int|false => $pdo->exec('DROP TABLE `lstr_no_such_table`'));
            $report->fail('Fanatically deletes: a drop that fails is reported', 'it went through');
        } catch (\PDOException) {
            $report->check('Fanatically deletes: a drop that fails is reported', true);
        }
        $adoption = (int) $site->value("SELECT COUNT(*) FROM lstr_import_records WHERE entity = 'adoption'");
        $report->check('Fanatically deletes: an uninstall whose table can\'t be dropped keeps its import records', $adoption === 2, "found {$adoption}");

        (new WishlistRepo($db))->delete($wish);
        $after = (int) $site->value('SELECT COUNT(*) FROM lstr_import_records');
        $report->check('Fanatically deletes: a delete that works takes the row and its import record', $left() === ['wish' => 0, 'record' => 0] && $after === $before - 1, json_encode($left()) . ", {$after} of {$before} records left");
    }

    /**
     * The Fanatically bridge's lookup (FanaticallyBridgeResolver), on the real
     * listing records table through Luster's own connection, as the bridge
     * makes it: its 'fanatically:' start is compared with a bound SUBSTR length.
     * Listing numbers 9001-9003 are this check's own, removed again afterwards.
     */
    /**
     * Listings that came into Fanatically from Listing Admin or Enthusiast (Unit
     * 6-8a). Their old numbers are saved as the site's origin links, read from the
     * real 1.2.3 column types (an ENUM and an INT UNSIGNED), and rebuilt as a whole
     * set on every import: a number two listings share belongs to the lowest
     * Fanatically ID, a Skip-only import still moves one and removes a gone one, a
     * step with errors and a refused owner each keep the old set, and with the
     * columns gone (a version without them) nothing changes.
     */
    private static function fanaticallyOrigins(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $source = $server->connect($server->createDatabase('fnsourcec'));
        LegacyTables::fanaticallyWithOrigins($source);
        $key  = (string) FanaticallySourceKey::resolve('', 'https://c.example.com/fanatically', 'fanatic_')['key'];
        $la   = FanaticallySourceKey::originSource('listing_admin', $key);
        $enth = FanaticallySourceKey::originSource('enthusiast', $key);

        // The import's own connection, so one statement can be made to fail, with
        // its locks on it, as the import page has them.
        /** @var HookedPdo $hooked */
        $hooked  = $server->connect($site->database, HookedPdo::class);
        $db      = new Database($site->config());
        $prop    = new \ReflectionProperty(Database::class, 'pdo');
        $prop->setAccessible(true);
        $prop->setValue($db, $hooked);
        $runLock = new MemberTableClaims($db, 'realdb-origins');
        $locks   = new ImportLocks($db, $runLock, new MemberAddressLock($db, 'realdb-origins'), new MemberAddressHandover($db, $site->config()), new FieldRepo($db, $site->config()));
        $options = ImportOptions::fromPost(['source' => 'fanatically', 'conflict_strategy' => 'skip', 'fn_table_prefix' => 'fanatic_', 'import_listings' => '1']);
        $publicDir = $site->root . '/public';
        $import  = static function () use ($source, $hooked, $runLock, $locks, $options, $publicDir): ImportResult {
            $adapter = new FanaticallyImportSource($publicDir);
            $adapter->useLocks($locks);
            return $runLock->run(static fn(): ImportResult => $adapter->run($source, $hooked, $options));
        };
        $origins = static function () use ($site, $la, $enth): array {
            $found = [$la => [], $enth => []];
            foreach ($site->rows('SELECT source, external_id, listing_id FROM lstr_listing_external_refs WHERE source IN (?, ?) ORDER BY external_id', [$la, $enth]) as $row) {
                $found[$row['source']][(string) $row['external_id']] = (int) $row['listing_id'];
            }
            return $found;
        };
        $listingOf = static fn(int $fanaticallyId): int => (int) $site->value(
            'SELECT listing_id FROM lstr_listing_external_refs WHERE source = ? AND external_id = ?',
            [FanaticallySourceKey::refSource($key), (string) $fanaticallyId]
        );
        $notes = static function (ImportResult $result): string {
            foreach ($result->rows as $row) {
                if ($row['type'] === 'Owned Listings') {
                    return implode("\n", $row['warnings'] ?? []);
                }
            }
            return '';
        };
        $label = 'Fanatically origins';

        try {
            $preview = (new FanaticallyImportSource($publicDir))->preview($source, $hooked, $options);
            $previewNotes = implode("\n", array_merge(...array_map(static fn(array $row): array => $row['warnings'] ?? [], $preview->rows)));
            $report->check("{$label}: the preview counts the listings from each script",
                str_contains($previewNotes, 'listings that came into Fanatically from another script: 2 from Listing Admin and 1 from Enthusiast.'), $previewNotes);

            $result = $import();
            $report->check("{$label}: the first import has no errors", !$result->hasErrors(), $result->toText());
            [$fnLa, $fnEnth, $fnShared] = [$listingOf(1), $listingOf(2), $listingOf(3)];
            $report->check("{$label}: three listings of their own", count(array_unique([$fnLa, $fnEnth, $fnShared])) === 3 && min($fnLa, $fnEnth, $fnShared) > 0,
                "{$fnLa}, {$fnEnth}, {$fnShared}");
            $report->check("{$label}: each old number is saved with its listing, and a shared one with the lowest Fanatically ID",
                $origins() === [$la => ['7' => $fnLa], $enth => ['3' => $fnEnth]], (string) json_encode($origins()));
            $report->check("{$label}: the results name the listing that shares a number", str_contains($notes($result),
                'Listing Admin listing #7 was on two Fanatically listings: "FN Origin LA" (#1) and "FN Origin Shared" (#3). Old pages for #7 show "FN Origin LA" (#1). '
                . 'Set $luster_listing_id on the pages of "FN Origin Shared" (#3).'), $notes($result));

            // In Fanatically, #7 is only on Shared now, and Enthusiast #3 is gone. Skip only.
            $source->exec("UPDATE `fanatic_listings` SET data_source = 'native', ext_listing_id = 0 WHERE id IN (1, 2)");
            $result = $import();
            $report->check("{$label}: a Skip-only import has no errors", !$result->hasErrors(), $result->toText());
            $report->check("{$label}: it moves an origin and removes a gone one", $origins() === [$la => ['7' => $fnShared], $enth => []], (string) json_encode($origins()));
            $kept = $origins();

            // A step with errors: Enth's own record can't be written this time.
            $source->exec("UPDATE `fanatic_listings` SET data_source = 'enthusiast', ext_listing_id = 5 WHERE id = 2");
            $failed = false;
            $hooked->beforeStatement = static function (string $sql) use (&$failed): void {
                if (!$failed && str_starts_with($sql, 'REPLACE INTO lstr_listing_external_refs')) {
                    $failed = true;
                    throw new \PDOException('the check refused this write');
                }
            };
            $result = $import();
            $hooked->beforeStatement = null;
            $report->check("{$label}: the failed write is an error", $failed && $result->hasErrors(), $result->toText());
            $report->check("{$label}: a step with errors keeps the old set", $origins() === $kept, (string) json_encode($origins()));
            $report->check("{$label}: and says so", str_contains($notes($result), 'this step had errors.'), $notes($result));

            // A refused owner: Shared (#3, the one #7 belongs to now) moves to LA's address.
            $source->exec("UPDATE `fanatic_listings` SET url = 'https://c.example.com/la/' WHERE id = 3");
            $result = $import();
            $report->check("{$label}: a refused owner keeps the old set", $origins() === $kept, (string) json_encode($origins()));
            $report->check("{$label}: and names it", str_contains($notes($result),
                'Old pages for Listing Admin listing #7 belong to Fanatically listing "FN Origin Shared" (#3), which wasn\'t imported.'), $notes($result));

            $source->exec("UPDATE `fanatic_listings` SET url = 'https://c.example.com/shared/' WHERE id = 3");
            $result = $import();
            $report->check("{$label}: once it's back, the next import saves the whole set", !$result->hasErrors()
                && $origins() === [$la => ['7' => $fnShared], $enth => ['5' => $fnEnth]], $result->toText() . "\n" . json_encode($origins()));

            // A Fanatically version without the two columns: nothing is read or written.
            $source->exec('ALTER TABLE `fanatic_listings` DROP COLUMN `data_source`, DROP COLUMN `ext_listing_id`');
            $before  = $origins();
            $touched = [];
            $hooked->beforeStatement = static function (string $sql) use (&$touched): void {
                if (preg_match('/lstr_listing_external_refs\s+WHERE source IN/', $sql) === 1) {
                    $touched[] = $sql;
                }
            };
            $result = $import();
            $hooked->beforeStatement = null;
            $report->check("{$label}: without the columns, the import has no errors", !$result->hasErrors(), $result->toText());
            $report->check("{$label}: and leaves the old numbers alone", $origins() === $before && $touched === [], (string) json_encode($origins()));
            $report->check("{$label}: and says nothing about them",
                !str_contains($notes($result), 'Listing Admin') && !str_contains($notes($result), 'Enthusiast'), $notes($result));
        } catch (\Throwable $e) {
            $report->fail("{$label}: the check ran", get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        } finally {
            $hooked->beforeStatement = null;
        }
    }

    private static function fanaticallyBridge(Report $report, LusterSite $site): void
    {
        $records = [
            ['fanatically:site-a', '9001', 12], ['fanatically:site-b', '9001', 40],
            ['fanatically', '9002', 15], ['fanatically:site-a', '9002', 15],
            ['fanatically', '9003', 16], ['fanaticallyx', '9003', 17], ['listing-admin', '9003', 18],
        ];
        $insert = $site->pdo()->prepare('INSERT INTO lstr_listing_external_refs (listing_id, source, external_id) VALUES (?, ?, ?)');
        foreach ($records as [$source, $externalId, $listingId]) {
            $insert->execute([$listingId, $source, $externalId]);
        }

        try {
            $pdo   = $site->luster()->pdo();
            $cases = [
                'two sites share a listing number, no setting: no answer'   => [9001, '', null],
                'two sites share a listing number, with the setting'        => [9001, 'site-b', 40],
                'an old shared record and a keyed one that agree'           => [9002, '', 15],
                'the setting never falls back to another site'              => [9002, 'site-b', null],
                'other sources that only start the same way are left out'   => [9003, '', 16],
            ];
            foreach ($cases as $label => [$fnId, $sourceKey, $expected]) {
                $found = FanaticallyBridgeResolver::resolve($pdo, $fnId, $sourceKey);
                $report->check("Fanatically bridge: {$label}", $found === $expected, 'found ' . var_export($found, true));
            }
        } catch (\Throwable $e) {
            $report->fail('Fanatically bridge: the lookup runs', get_class($e) . ': ' . $e->getMessage());
        } finally {
            $site->pdo()->exec("DELETE FROM lstr_listing_external_refs WHERE external_id IN ('9001', '9002', '9003')");
        }
    }

    /**
     * Fanatically template rescue on a real server. A ZIP goes through the real
     * pages: its fanlisting folders are matched to listings, and one listing's Stats,
     * the collective Stats, the global Join email and the Global Stats are saved
     * together, with their history; a listing whose folder held Fanatically's
     * standard Stats is pinned to Luster's standard one in the same save. An edit
     * made after the preview refuses the whole set. A 65,535-byte
     * template is saved in full (the most a TEXT column holds) and a bigger one is
     * never offered. Then the races SQLite can't show, on two connections: the
     * apply's locked read holds until it commits, and a row created after that read
     * is never written over.
     */
    private static function fanaticallyTemplates(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $repo     = new ListingRepo($site->luster(), $site->config());
        $listings = $repo->getAll();
        if (!$report->check('template rescue: there are two listings to import into', count($listings) >= 2)) {
            return;
        }
        $moon    = $listings[0]->id;
        $oldUrl  = $listings[0]->url;
        $sun     = $listings[1]->id;
        $sunUrl  = $listings[1]->url;
        $pdo     = $site->pdo();
        $zipPath = $site->root . '/rdb-templates.zip';
        [$registry, $registryId] = $repo->registry();
        $setUrl = $pdo->prepare("UPDATE {$registry} SET url = ? WHERE {$registryId} = ?");

        $stored = static fn(string $sql, array $params = []): mixed => $site->value($sql, $params);
        $collective = static fn(): mixed => $stored("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'");

        try {
            $setUrl->execute(['https://example.test/fanlistings/rdbmoon/', $moon]);
            $setUrl->execute(['https://example.test/fanlistings/rdbsun/', $sun]);
            // No settings row for Moon or Sun, so their templates have to add one (INSERT ... SELECT).
            $pdo->prepare('DELETE FROM lstr_fanlisting_settings WHERE fanlisting_id IN (?, ?)')->execute([$moon, $sun]);
            $pdo->exec("DELETE FROM lstr_site_settings WHERE setting_key IN ('collective_stats_template', 'listing_default_stats_template')");
            $pdo->exec("DELETE FROM lstr_email_templates WHERE (fanlisting_id = 0 AND type IN ('join', 'approve', 'affiliate_applied'))
                OR (fanlisting_id = -1 AND type IN ('affiliate_applied', 'kim_applied'))");
            $pdo->exec("DELETE FROM lstr_email_template_revisions WHERE (fanlisting_id = 0 AND type IN ('approve', 'affiliate_applied'))
                OR (fanlisting_id = -1 AND type IN ('affiliate_applied', 'kim_applied'))");
            $historyFrom = (int) $stored('SELECT COALESCE(MAX(id), 0) FROM lstr_template_revisions');

            // Translated, {title} becomes {listing_title}: 65,535 bytes for Moon, one more for Star.
            $full = '<p>' . str_repeat('x', 65_513) . '{listing_title}</p>';
            $zip  = new \ZipArchive();
            $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('fanatically/admin/default-templates/display/stats.php', '<p>RDB stock {title}</p>');
            $zip->addFromString('fanatically/templates/display/stats.php', '<p>RDB site {title}</p>');
            $zip->addFromString('fanlistings/rdbsun/templates/stats.php', '<p>RDB stock {title}</p>');
            $zip->addFromString('fanatically/templates/display/collective-stats.php', '<p>{owned_count}</p>');
            // Can't come over (Luster has no members page template), but its address is listed.
            $zip->addFromString('fanatically/templates/display/members.php', '<p><img src="/fanatically/images/rdb-banner.png">{name}</p>');
            $zip->addFromString('fanatically/templates/email/join.txt', 'Dear {name},');
            // Offered for the global email and the collective one; for the collective's
            // only; and an approval that gets Luster's set-password sentence.
            $zip->addFromString('fanatically/templates/email/admin-new-affiliate.txt', "RDB {subject} applied\nReview: {admin_url}");
            $zip->addFromString('fanatically/templates/email/kim-suggestion.txt', "RDB {sender_name} for {listing_title}\nReview: {admin_url}");
            $zip->addFromString('fanatically/templates/email/approved.txt', "RDB hi {name}\r\n\r\nBye\r\n{owner_name}");
            $zip->addFromString('fanlistings/rdbmoon/templates/stats.php', '<p>' . str_repeat('x', 65_513) . '{title}</p>');
            $zip->addFromString('fanlistings/rdbstar/templates/stats.php', '<p>' . str_repeat('x', 65_514) . '{title}</p>');
            $zip->close();

            $site->browser->get('/public/admin/import/fanatically/templates');
            $page = $site->browser->upload('/public/admin/import/fanatically/templates', 'template_zip', $zipPath);
            if (!$report->check('template rescue: the ZIP is previewed', $page->contains('fanlistings/rdbmoon/templates/stats.php'), $page->excerpt())) {
                return;
            }
            $report->check(
                'template rescue: an address into the Fanatically folder is listed, with its mark',
                preg_match('~<code class="mono-sm">/fanatically/images/rdb-banner\.png</code>\s*<span class="badge badge-pending">in your Fanatically folder</span>~', $page->body) === 1,
                $page->excerpt(),
            );
            // Each folder's menu, by folder. Star's file can't come over, but it still
            // gets a menu: a Global Stats would reach Star otherwise.
            preg_match_all('~<code class="mono-sm">([^<]*)</code></td>\s*<td>\s*<div class="select-wrap">\s*<select name="listing\[(\d+)\]"[^>]*>(.*?)</select>~s', $page->body, $menus, PREG_SET_ORDER);
            $menuOf = [];
            foreach ($menus as [, $folder, $index, $options]) {
                $menuOf[$folder] = ['index' => $index, 'options' => $options];
            }
            $report->check(
                'template rescue: a template over 65,535 bytes is listed, never offered',
                $page->contains('fanlistings/rdbstar/templates/stats.php') && !str_contains($page->body, 'value="' . self::templateRow($page, 'fanlistings/rdbstar/templates/stats.php') . '" class="importable-cb"'),
                $page->excerpt(),
            );
            $report->check(
                'template rescue: each folder is suggested for the listing whose address ends in it',
                isset($menuOf['fanlistings/rdbmoon'], $menuOf['fanlistings/rdbsun'], $menuOf['fanlistings/rdbstar'])
                    && str_contains($menuOf['fanlistings/rdbmoon']['options'], '<option value="' . $moon . '" selected>')
                    && str_contains($menuOf['fanlistings/rdbsun']['options'], '<option value="' . $sun . '" selected>'),
                implode(', ', array_keys($menuOf)) . ' | ' . $page->excerpt(),
            );
            if (!isset($menuOf['fanlistings/rdbmoon'], $menuOf['fanlistings/rdbsun'], $menuOf['fanlistings/rdbstar'])) {
                return;
            }

            // The folder form says what it was drawn from, like the import form.
            $drawnFrom = preg_match('~name="scope" value="([0-9a-f]{64})"~', $page->body, $m) === 1 ? $m[1] : '';
            $page = $site->browser->post('/public/admin/import/fanatically/templates/folders', ['listing' => [
                $menuOf['fanlistings/rdbmoon']['index'] => (string) $moon,
                $menuOf['fanlistings/rdbsun']['index']  => (string) $sun,
                $menuOf['fanlistings/rdbstar']['index'] => '0',
            ], 'scope' => $drawnFrom]);
            $form = self::templateForm($page);
            $wanted = [
                'email:-1:affiliate_applied', 'email:-1:kim_applied', 'email:0:affiliate_applied', 'email:0:approve', 'email:0:join',
                'listing:' . $moon . ':stats_template', 'site:collective_stats_template', 'site:listing_default_stats_template',
            ];
            $offered = array_keys($form['pick']);
            sort($offered);
            if (!$report->check('template rescue: the matched folder, the collective and Global Stats and the emails are offered', $offered === $wanted, implode(', ', $offered) . ' | ' . $page->excerpt())) {
                return;
            }
            $report->check(
                'template rescue: the Global Stats says it won\'t reach the listing whose folder had the standard one',
                isset($form['expect']['listing:' . $sun . ':stats_template']) && str_contains(html_entity_decode($page->body, ENT_QUOTES), "Won't reach"),
                $page->excerpt(),
            );

            // Another admin saves the collective Stats after the preview was shown.
            $pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_stats_template', '<p>edited</p>')");
            $page = $site->browser->post('/public/admin/import/fanatically/templates/apply', $form);
            $report->check(
                'template rescue: an edit made after the preview refuses the whole set',
                $page->contains('something changed since the preview') && $collective() === '<p>edited</p>'
                    && $stored('SELECT COUNT(*) FROM lstr_fanlisting_settings WHERE fanlisting_id IN (?, ?)', [$moon, $sun]) === 0
                    && $stored("SELECT COUNT(*) FROM lstr_site_settings WHERE setting_key = 'listing_default_stats_template'") === 0
                    && $stored("SELECT COUNT(*) FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'join'") === 0,
                $page->excerpt(),
            );

            $pdo->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'");
            $page = $site->browser->post('/public/admin/import/fanatically/templates/apply', self::templateForm($site->browser->get('/public/admin/import/fanatically/templates/preview')));
            $report->check('template rescue: the eight save together, with the pin', $page->contains('Imported 8 templates') && $page->contains('looking the way it did'), $page->excerpt());
            $report->check(
                'template rescue: the import ends on its report, which lists every file',
                $page->contains('Here\'s what happened to every file in your ZIP') && $page->contains('<h2 class="section-heading">Imported</h2>') && !$page->contains('name="pick['),
                $page->excerpt(),
            );
            $upload = preg_match('~upload=([0-9a-f]{32})~', $page->url, $u) === 1 ? $u[1] : '';
            $bundle = $site->browser->get('/public/admin/import/fanatically/templates/bundle?upload=' . $upload);
            // Small enough to sit in PHP's output buffer whole, where a header sent
            // after it would still replace the ZIP's own.
            $report->check(
                'template rescue: "Download everything" is a ZIP of what\'s left to copy, with report.txt, and leaves nothing behind',
                $upload !== '' && $bundle->status === 200 && $bundle->contentType === 'application/zip'
                    && str_starts_with($bundle->body, 'PK') && str_contains($bundle->body, 'report.txt')
                    && str_contains($bundle->body, 'fanatically/templates/display/members.php')
                    && (glob($site->root . '/storage/cache/tpl_rescue_*.zip') ?: []) === [],
                'HTTP ' . $bundle->status . ', ' . $bundle->contentType . ': ' . substr($bundle->body, 0, 200),
            );
            // One file's own Download, from its row on the report, as the owner wrote it.
            $membersLink = preg_match('~<code class="mono-sm">fanatically/templates/display/members\.php</code>(?:(?!</tr>).)*?href="[^"]*(/admin/import/fanatically/templates/download\?upload=[0-9a-f]{32}&amp;id=\d+)"~s', $page->body, $l) === 1
                ? html_entity_decode($l[1], ENT_QUOTES)
                : '';
            $members = $membersLink === '' ? null : $site->browser->get('/public' . $membersLink);
            $report->check(
                'template rescue: a file\'s own Download is the file as written, sent as text',
                $members !== null && $members->status === 200 && $members->contentType === 'text/plain; charset=utf-8'
                    && $members->body === '<p><img src="/fanatically/images/rdb-banner.png">{name}</p>',
                $members === null ? 'No Download link on members.php\'s row. ' . $page->excerpt() : 'HTTP ' . $members->status . ', ' . $members->contentType . ': ' . substr($members->body, 0, 200),
            );
            $email = static fn(int $scope, string $type): array => $site->rows('SELECT subject, body FROM lstr_email_templates WHERE fanlisting_id = ? AND type = ?', [$scope, $type]);
            $report->check(
                'template rescue: an email Fanatically sent for both is saved as the global email and the collective one',
                $email(0, 'affiliate_applied') === [['subject' => EmailTemplateRepo::defaultSubject('affiliate_applied'), 'body' => "RDB {aff_name} applied\nReview: {admin_url}"]]
                    && $email(-1, 'affiliate_applied') === [['subject' => EmailTemplateRepo::collectiveDefaultSubject('affiliate_applied'), 'body' => "RDB {aff_name} applied\nReview: {admin_url}"]],
                var_export([$email(0, 'affiliate_applied'), $email(-1, 'affiliate_applied')], true),
            );
            $report->check(
                'template rescue: the KIM sign-up notice is saved as the collective\'s only',
                $email(-1, 'kim_applied') === [['subject' => EmailTemplateRepo::collectiveDefaultSubject('kim_applied'), 'body' => "RDB {kim_name} for {listing_subject_or_title}\nReview: {admin_url}"]]
                    && $email(0, 'kim_applied') === [],
                var_export($email(-1, 'kim_applied'), true),
            );
            $report->check(
                'template rescue: an approval email is saved with Luster\'s set-password sentence, in its own line endings',
                $email(0, 'approve') === [['subject' => EmailTemplateRepo::defaultSubject('approve'), 'body' => "RDB hi {fan_name}\r\n\r\n" . EmailTemplateRepo::KIM_SIGNUP_PASSWORD_SENTENCE . "\r\n\r\nBye\r\n{owner_name}"]],
                var_export($email(0, 'approve'), true),
            );
            $report->check(
                'template rescue: each imported email can be undone from the Emails page',
                (int) $stored("SELECT COUNT(*) FROM lstr_email_template_revisions WHERE (fanlisting_id = 0 AND type IN ('approve', 'affiliate_applied'))
                    OR (fanlisting_id = -1 AND type IN ('affiliate_applied', 'kim_applied'))") === 4,
            );
            $report->check(
                'template rescue: the Global Stats is saved, and the pinned listing keeps Luster\'s standard Stats',
                $stored("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'listing_default_stats_template'") === '<p>RDB site {listing_title}</p>'
                    && $stored('SELECT stats_template FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$sun]) === TemplateRescueScope::standardText('stats_template'),
                (string) $stored('SELECT stats_template FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$sun]),
            );
            $saved = (string) $stored('SELECT stats_template FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$moon]);
            $report->check('template rescue: a 65,535-byte template is saved in full', $saved === $full, strlen($saved) . ' bytes');
            $report->check('template rescue: the collective Stats is saved', $collective() === '<p>{owned_active}</p>', (string) $collective());
            $join = $site->rows("SELECT subject, body FROM lstr_email_templates WHERE fanlisting_id = 0 AND type = 'join'");
            $report->check(
                'template rescue: the Join email becomes the global one, with a subject so it\'s used',
                count($join) === 1 && $join[0]['body'] === 'Dear {fan_name},' && trim((string) $join[0]['subject']) !== '',
                var_export($join, true),
            );
            $history = $site->rows('SELECT fanlisting_id, template_key FROM lstr_template_revisions WHERE id > ? ORDER BY template_key, fanlisting_id', [$historyFrom]);
            $report->check(
                'template rescue: history is kept under the collective\'s, the Global Templates\' and each listing\'s ids',
                $history === [
                    ['fanlisting_id' => TemplateRevisionRepo::COLLECTIVE_ID, 'template_key' => 'collective_stats_template'],
                    ['fanlisting_id' => TemplateRevisionRepo::GLOBAL_DEFAULTS_ID, 'template_key' => 'listing_default_stats_template'],
                    ['fanlisting_id' => min($moon, $sun), 'template_key' => 'stats_template'],
                    ['fanlisting_id' => max($moon, $sun), 'template_key' => 'stats_template'],
                ],
                var_export($history, true),
            );
            $report->check(
                'template rescue: the Join email can be undone from the Emails page',
                $stored("SELECT had_row FROM lstr_email_template_revisions WHERE fanlisting_id = 0 AND type = 'join'") === 0,
            );

            self::templateRaces($report, $server, $site, $collective);
        } catch (\Throwable $e) {
            $report->fail('template rescue: the check runs', get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        } finally {
            $setUrl->execute([$oldUrl, $moon]);
            $setUrl->execute([$sunUrl, $sun]);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    /** A file's row number on a preview page, found by its download link next to its path ('' when it has none). */
    private static function templateRow(Page $page, string $path): string
    {
        return preg_match('~' . preg_quote($path, '~') . '</code>.*?download\?id=(\d+)~s', $page->body, $m) === 1 ? $m[1] : '';
    }

    /**
     * The apply form as a preview page fills it, with every offered row ticked.
     *
     * @return array{pick: array<string, string>, expect: array<string, string>, scope: string}
     */
    private static function templateForm(Page $page): array
    {
        preg_match_all('~name="pick\[([^\]"]+)\]" value="(\d+)"~', $page->body, $picks, PREG_SET_ORDER);
        preg_match_all('~name="expect\[([^\]"]+)\]" value="([0-9a-f]{64})"~', $page->body, $expects, PREG_SET_ORDER);
        // What the page was drawn from (its upload and folder matches).
        $scope = preg_match('~name="scope" value="([0-9a-f]{64})"~', $page->body, $m) === 1 ? $m[1] : '';
        $form  = ['pick' => [], 'expect' => [], 'scope' => $scope];
        foreach ($picks as [, $dest, $row]) {
            $form['pick'][$dest] = $row;
        }
        foreach ($expects as [, $dest, $fingerprint]) {
            $form['expect'][$dest] = $fingerprint;
        }

        return $form;
    }

    /**
     * The template import's save step on connection A, with connection B acting at
     * an exact point inside it (HookedPdo), on the collective Stats.
     *
     * 1. Between A's locked read and its UPDATE, B's save of that row waits and
     *    times out: the read's lock holds until A commits.
     * 2. With no row, and no gap lock (READ COMMITTED), B adds and commits the row
     *    between A's read and its INSERT: A's INSERT fails as a duplicate, A is
     *    refused, and B's row is what's left.
     * 3. With no row, at MySQL's usual REPEATABLE READ, B's INSERT waits on the gap
     *    A's read locked, and times out.
     *
     * @param \Closure(): mixed $collective the collective Stats as stored now
     */
    private static function templateRaces(Report $report, DatabaseServer $server, LusterSite $site, \Closure $collective): void
    {
        $controller = new ImportController(new Application($site->root, $site->root . '/config/app.php'));
        $save       = new \ReflectionMethod(ImportController::class, 'tplRescueSave');
        $save->setAccessible(true);
        $print = new \ReflectionMethod(ImportController::class, 'tplRescueFingerprint');
        $print->setAccessible(true);

        $id   = 'site:collective_stats_template';
        $dest = [$id => ['id' => $id, 'type' => 'site', 'key' => 'collective_stats_template', 'scope' => TemplateRevisionRepo::COLLECTIVE_ID, 'candidates' => [0]]];

        $other = $server->connect($site->database);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $waits = static function (string $sql) use ($other): bool {
            try {
                $other->exec($sql);
                return false;
            } catch (\PDOException $e) {
                return (int) ($e->errorInfo[1] ?? 0) === 1205; // lock wait timeout
            }
        };
        $apply = static function (?\Closure $hook, string $expected, ?string $isolation = null) use ($server, $site, $controller, $save, $dest, $id): array {
            /** @var HookedPdo $hooked */
            $hooked = $server->connect($site->database, HookedPdo::class);
            $a      = new Database($site->config());
            $prop   = new \ReflectionProperty(Database::class, 'pdo');
            $prop->setAccessible(true);
            $prop->setValue($a, $hooked);
            if ($isolation !== null) {
                $hooked->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            }
            $hooked->beforeStatement = $hook;

            $a->beginTransaction();
            $refused = $save->invoke($controller, $a, new ListingRepo($a, $site->config()), $dest, [$id => '<p>A</p>'], [$id => $expected], 1, [])['refused'];
            $refused === [] ? $a->commit() : $a->rollBack();

            return $refused;
        };

        // 1. A row that's there.
        $waited  = null;
        $refused = $apply(static function (string $sql) use (&$waited, $waits): void {
            if ($waited === null && str_starts_with($sql, 'UPDATE lstr_site_settings')) {
                $waited = $waits("UPDATE lstr_site_settings SET setting_value = '<p>B</p>' WHERE setting_key = 'collective_stats_template'");
            }
        }, $print->invoke(null, $collective()));
        $report->check(
            'template rescue race: another save waits while the apply holds the row it checked',
            $waited === true && $refused === [] && $collective() === '<p>A</p>',
            var_export([$waited, $refused, $collective()], true),
        );

        // 2. No row, no gap lock: B gets in between.
        $site->pdo()->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'");
        $refused = $apply(static function (string $sql) use ($other): void {
            if (str_starts_with($sql, 'INSERT INTO lstr_site_settings')) {
                $other->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_stats_template', '<p>B</p>')");
            }
        }, $print->invoke(null, null), 'READ COMMITTED');
        $report->check(
            'template rescue race: a row created after the check is never written over',
            $refused === ['Collective: Stats'] && $collective() === '<p>B</p>',
            var_export([$refused, $collective()], true),
        );

        // 3. No row, the usual isolation: B waits on the gap.
        $site->pdo()->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'collective_stats_template'");
        $waited  = null;
        $refused = $apply(static function (string $sql) use (&$waited, $waits): void {
            if ($waited === null && str_starts_with($sql, 'INSERT INTO lstr_site_settings')) {
                $waited = $waits("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('collective_stats_template', '<p>B</p>')");
            }
        }, $print->invoke(null, null));
        $report->check(
            'template rescue race: a new row waits on the gap the apply checked',
            $waited === true && $refused === [] && $collective() === '<p>A</p>',
            var_export([$waited, $refused, $collective()], true),
        );
    }

    /**
     * Previews and runs an import as the import page does: confirming where the members
     * are the way the wizard asks, then holding the run lock, with the address locks
     * handed to an importer that changes members, all on the import's own connection.
     *
     * @param array<string, string> $choices What the owner picked in the wizard.
     * @param (\Closure(ImportPreview): void)|null $previewed Called once the preview has run, with it.
     */
    /**
     * Source tables read in pages that can't skip a row (unit 7-1), on a real server.
     * Enthusiast: which member tables are read by address, as INFORMATION_SCHEMA tells
     * it (email alone the primary key or a unique index of its own), and a real import
     * of Enthusiast's own table across two pages, with the first member deleted
     * between them. Fanatically: members and codes across two pages with one deleted
     * and one added between them, and the queued updates read only up to the
     * members' bound. Its own sources, run after the other Fanatically sections.
     */
    private static function sourcePages(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        // ── Enthusiast ──────────────────────────────────────────────────
        $name   = $server->createDatabase('enthpages');
        $source = $server->connect($name);
        $other  = $server->connect($name);
        LegacyTables::enthusiast($source, $name, 'PagedFans');
        $source->exec("UPDATE `owned` SET title = 'Paged', subject = 'Paged Moons', url = 'https://example.com/paged-moons/'");
        // fan001@ to fan502@, every other one with a capital, so the order is the
        // server's own (moon1@ and moon2@ come after them).
        $values = [];
        for ($i = 1; $i <= 502; $i++) {
            $values[] = sprintf("('%s%03d@example.com', 'Fan %d', 'Peru', 0, '', '2012-01-01')", $i % 2 === 1 ? 'Fan' : 'fan', $i, $i);
        }
        $source->exec('INSERT INTO `PagedFans` (email, name, country, pending, password, added) VALUES ' . implode(', ', $values));

        $shapes = [
            "Enthusiast's own table (email the primary key, and in a FULLTEXT index)" => ['PagedFans', null, true],
            'a unique index on email alone'           => ['shape_unique', 'UNIQUE KEY `e` (`email`)', true],
            'a unique index on the first 20 letters'  => ['shape_prefix', 'UNIQUE KEY `e` (`email`(20))', true],
            'a unique index on email and name'        => ['shape_composite', 'UNIQUE KEY `e` (`email`, `name`)', false],
            'an index on email that isn\'t unique'    => ['shape_index', 'KEY `e` (`email`)', false],
            'no index at all'                         => ['shape_none', '', false],
        ];
        $decides = new \ReflectionMethod(EnthusiastImportSource::class, 'pagedByEmail');
        $decides->setAccessible(true);
        foreach ($shapes as $label => [$table, $key, $byEmail]) {
            if ($key !== null) {
                $source->exec("CREATE TABLE `{$table}` (`email` VARCHAR(64) NOT NULL DEFAULT '', `name` VARCHAR(128) NOT NULL DEFAULT ''"
                    . ($key !== '' ? ", {$key}" : '') . ') ENGINE=InnoDB');
            }
            $answer = $decides->invoke(null, $source, $table);
            $report->check("Source pages: Enthusiast, {$label}: " . ($byEmail ? 'read by address' : 'read by position'), $answer === $byEmail, var_export($answer, true));
        }

        /** @var HookedPdo $hooked */
        $hooked  = $server->connect($name, HookedPdo::class);
        $pages   = [];
        $choices = ['source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1', '_source_host' => $server->host];
        try {
            $result = self::runAsImportPage(new EnthusiastImportSource(), $hooked, $site, $choices, static function () use ($hooked, $other, &$pages): void {
                // Armed after the Preview: the first member leaves between the two pages.
                $hooked->beforeStatement = static function (string $sql) use ($other, &$pages): void {
                    if (str_starts_with($sql, 'SELECT * FROM `PagedFans`')) {
                        $pages[] = $sql;
                        if (count($pages) === 2) {
                            $other->exec("DELETE FROM `PagedFans` WHERE email = 'Fan001@example.com'");
                        }
                    }
                };
            });
        } catch (\Throwable $e) {
            $report->fail('Source pages: the Enthusiast import ran', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $hooked->beforeStatement = null;
        }
        $table = (string) $site->value("SELECT dbtable FROM owned WHERE subject = 'Paged Moons'");
        $count = $table === '' ? -1 : (int) $site->value("SELECT COUNT(*) FROM `{$table}`");
        $report->check(
            'Source pages: Enthusiast, a member deleted between two pages makes the next one skip nobody',
            !$result->hasErrors() && $count === 504 && $table !== ''
                && (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = 'fan501@example.com'") === 1,
            "found {$count}\n" . $result->toText()
        );
        $report->check(
            'Source pages: Enthusiast, its second page starts after the last address',
            count($pages) === 2 && str_contains($pages[1], 'WHERE email > :last ORDER BY email'),
            implode("\n", $pages)
        );

        // ── Fanatically ─────────────────────────────────────────────────
        $name   = $server->createDatabase('fnpages');
        $source = $server->connect($name);
        $other  = $server->connect($name);
        LegacyTables::fanatically($source, 'p');
        $source->exec("UPDATE `fanatic_listings` SET title = 'FN Pages', subject = 'FN Pages', url = 'https://p.example.com/pages/'");
        $source->exec('DELETE FROM `fanatic_codes`');
        // fan-p@ (asking for a new name, from LegacyTables) and 501 more, then 502 codes.
        $values = [];
        for ($i = 2; $i <= 502; $i++) {
            $values[] = sprintf("(1, 'Fan %d', 'fan%03d@example.com', 'Peru', '2016-06-06 00:00:00')", $i, $i);
        }
        $source->exec('INSERT INTO `fanatic_members` (listing_id, name, email, country, joined_at) VALUES ' . implode(', ', $values));
        $values = [];
        for ($i = 1; $i <= 502; $i++) {
            $values[] = sprintf("(%d, 1, 'paged%03d.png', '88x31')", $i, $i);
        }
        $source->exec('INSERT INTO `fanatic_codes` (id, listing_id, file_name, size_label) VALUES ' . implode(', ', $values));

        /** @var HookedPdo $hooked */
        $hooked  = $server->connect($name, HookedPdo::class);
        $seen    = ['members' => 0, 'codes' => 0];
        $choices = [
            'source' => 'fanatically', 'conflict_strategy' => 'skip', 'fn_table_prefix' => 'fanatic_',
            'import_listings' => '1', 'import_members' => '1', 'import_codes' => '1',
        ];
        try {
            $result = self::runAsImportPage(new FanaticallyImportSource($site->root . '/public'), $hooked, $site, $choices,
                static function () use ($hooked, $other, &$seen): void {
                    // Between each step's two pages: the second row leaves, and a new one
                    // arrives (a member asking for an update, and a code).
                    $hooked->beforeStatement = static function (string $sql) use ($other, &$seen): void {
                        foreach (['members' => 'fanatic_members', 'codes' => 'fanatic_codes'] as $kind => $table) {
                            if (str_starts_with($sql, "SELECT * FROM `{$table}`") && ++$seen[$kind] === 2) {
                                $other->exec("DELETE FROM `{$table}` WHERE id = 2");
                                $other->exec($kind === 'members'
                                    ? "INSERT INTO `{$table}` (listing_id, name, email, pending_update) VALUES (1, 'Late', 'late@example.com', '{\"name\":\"Later\"}')"
                                    : "INSERT INTO `{$table}` (listing_id, file_name, size_label) VALUES (1, 'late.png', '88x31')");
                            }
                        }
                    };
                });
        } catch (\Throwable $e) {
            $report->fail('Source pages: the Fanatically import ran', get_class($e) . ': ' . $e->getMessage());
            return;
        } finally {
            $hooked->beforeStatement = null;
        }
        $rowOf = static function (string $type) use ($result): array {
            foreach ($result->rows as $row) {
                if ($row['type'] === $type) {
                    return $row;
                }
            }
            return ['created' => -1, 'updated' => -1, 'unchanged' => -1, 'not_imported' => -1, 'warnings' => [], 'errors' => ['no row']];
        };
        $four    = static fn(array $row): string => json_encode([$row['created'], $row['updated'], $row['unchanged'], $row['not_imported']]) ?: '';
        $listing = (int) $site->value(
            "SELECT listing_id FROM lstr_listing_external_refs WHERE source = ? AND external_id = '1'",
            [FanaticallySourceKey::refSource((string) FanaticallySourceKey::resolve('', 'https://p.example.com/fanatically', 'fanatic_')['key'])]
        );
        $table   = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$listing]);
        $members = $rowOf('Members');
        $report->check(
            'Source pages: Fanatically, a member deleted between two pages makes the next one skip nobody, and one added waits',
            $members['errors'] === [] && $four($members) === '[502,0,0,0]' && $table !== ''
                && (int) $site->value("SELECT COUNT(*) FROM `{$table}`") === 502
                && (int) $site->value("SELECT COUNT(*) FROM `{$table}` WHERE email = 'late@example.com'") === 0
                && str_contains(implode(' ', $members['warnings']), '1 member(s) were added to Fanatically after this step started'),
            $four($members) . "\n" . $result->toText()
        );
        $queued = $site->rows('SELECT member_email FROM lstr_pending_updates WHERE fanlisting_id = ?', [$listing]);
        $report->check(
            "Source pages: Fanatically, the queued updates stop at the members' bound",
            array_column($queued, 'member_email') === ['fan-p@example.com'] && $rowOf('Pending Member Updates')['errors'] === [],
            json_encode($queued) ?: ''
        );
        $codes = $rowOf('Codes');
        $names = array_column($site->rows('SELECT name FROM lstr_codes WHERE fanlisting_id = ?', [$listing]), 'name');
        $report->check(
            'Source pages: Fanatically, a code deleted between two pages makes the next one skip nobody, and one added waits',
            $codes['errors'] === [] && $four($codes) === '[502,0,0,0]' && count($names) === 502
                && in_array('paged501.png', $names, true) && !in_array('late.png', $names, true)
                && str_contains(implode(' ', $codes['warnings']), '1 code(s) were added to Fanatically after this step started'),
            $four($codes) . "\n" . $result->toText()
        );
    }

    /**
     * Error text in import results (unit 7-2a), with a real server's own messages,
     * which name the user, the host and the database. The Connect check says a wrong
     * password and a database that isn't there in plain words, without them; a member
     * table that goes missing during an Enthusiast import is described in the results
     * without the database's name; and PHP's error log has each real message under
     * the reference the words give, never the password.
     */
    private static function errorText(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $log    = (string) tempnam(sys_get_temp_dir(), 'lstr_realdb_errors_');
        $before = ini_set('error_log', $log);
        $logged = static fn(): string => (string) file_get_contents($log);
        $shows  = static function (string $text, array $secrets): array {
            return array_values(array_filter($secrets, static fn(string $secret): bool => $secret !== '' && str_contains($text, $secret)));
        };
        $reference = static fn(string $text): string => preg_match("/reference ([0-9A-F]{6}) in your server's PHP error log/", $text, $m) === 1 ? $m[1] : 'none';

        try {
            $name     = $server->createDatabase('errtext');
            $password = 'wrong-' . bin2hex(random_bytes(6));
            $login    = ['host' => $server->host, 'port' => (string) $server->port, 'name' => $name, 'user' => $server->user, 'pass' => $password];
            $secrets  = [$server->user . '@', "'{$server->user}'", $name, $password];

            $wrong = (string) (new EnthusiastImportSource())->testConnection($login);
            $report->check(
                'Error text: a wrong password is said in plain words, without the user, host or database',
                str_starts_with($wrong, 'The database refused the user name or password; reference ') && $shows($wrong, $secrets) === [],
                $wrong
            );
            $missing = (string) (new FanaticallyImportSource())->testConnection(['name' => $name . '_gone', 'pass' => $server->password] + $login);
            $report->check(
                "Error text: a database that isn't there is said in plain words, without its name",
                str_starts_with($missing, "The database doesn't exist, or that user can't open it; reference ") && $shows($missing, [$name]) === [],
                $missing
            );
            $report->check(
                "Error text: PHP's error log has the server's own words under each reference, and never the password",
                str_contains($logged(), "Import error {$reference($wrong)}: PDOException: ") && str_contains($logged(), 'Access denied')
                    && str_contains($logged(), "Import error {$reference($missing)}: PDOException: ") && str_contains($logged(), "{$name}_gone")
                    && !str_contains($logged(), $password),
                $logged()
            );

            // A listing whose member table goes missing just as the import reads it.
            $source = $server->connect($name);
            $other  = $server->connect($name);
            LegacyTables::enthusiast($source, $name, 'GoneFans');
            $source->exec("UPDATE `owned` SET title = 'Gone', subject = 'Gone Moons', url = 'https://example.com/gone-moons/'");
            /** @var HookedPdo $hooked */
            $hooked  = $server->connect($name, HookedPdo::class);
            $choices = ['source' => 'enthusiast', 'conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1', '_source_host' => $server->host];
            $result  = self::runAsImportPage(new EnthusiastImportSource(), $hooked, $site, $choices, static function () use ($hooked, $other): void {
                $hooked->beforeStatement = static function (string $sql) use ($other): void {
                    if (str_starts_with($sql, 'SELECT * FROM `GoneFans`')) {
                        $other->exec('DROP TABLE IF EXISTS `GoneFans`');
                    }
                };
            });
            $hooked->beforeStatement = null;
            $text = $result->toText();
            $report->check(
                "Error text: a real missing table is described in the results, without the database's name",
                str_contains($text, 'Could not read `GoneFans`: a database error, SQLSTATE 42S02, error 1146; reference ') && $shows($text, [$name]) === []
                    && str_contains($logged(), "Import error {$reference($text)}: PDOException: ") && stripos($logged(), "{$name}.GoneFans") !== false,
                $text
            );
        } catch (\Throwable $e) {
            $report->fail('Error text: the checks ran', get_class($e) . ': ' . $e->getMessage());
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }

    /**
     * Every import keeps its report (Phase 7, 7-2b), on a real server:
     * - an SQL upload run through the real wizard pages writes its history row and
     *   finalizes it, lets go of its lock, and the result page and download read it;
     * - with a save left open on Luster's connection (a real InnoDB transaction holding
     *   row locks), the row is finalized through a second connection, which neither
     *   commits nor undoes that save; and it waits a few seconds at most when the row
     *   itself is locked;
     * - a report close to the 2 MB budget, with multibyte text, fits MEDIUMTEXT on a
     *   strict session and reads back byte for byte.
     */
    private static function importRuns(Report $report, DatabaseServer $server, LusterSite $site): void
    {
        $label = 'Import history';
        try {
            // A small Enthusiast export: one listing and its two members.
            $dump = (string) tempnam(sys_get_temp_dir(), 'luster-run-dump-');
            file_put_contents($dump,
                "CREATE TABLE `owned` (\n  `listingid` int(8) NOT NULL auto_increment,\n  `dbserver` varchar(255) NOT NULL default '',\n"
                . "  `dbuser` varchar(255) NOT NULL default '',\n  `dbpassword` varchar(255) NOT NULL default '',\n"
                . "  `dbdatabase` varchar(255) NOT NULL default '',\n  `dbtable` varchar(255) NOT NULL default '',\n"
                . "  `title` varchar(255) default NULL,\n  `subject` varchar(255) NOT NULL default '',\n  `email` varchar(255) NOT NULL default '',\n"
                . "  `url` varchar(255) default NULL,\n  `catid` varchar(255) NOT NULL default '0',\n  `additional` text,\n"
                . "  `status` tinyint(1) NOT NULL default '2',\n  `opened` date default NULL,\n  PRIMARY KEY (`listingid`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
                . "INSERT INTO `owned` VALUES (1,'localhost','old_user','old_pass','old_db','RunFans','Run Moons','Run Moons','me@example.com',"
                . "'https://example.com/run-moons/','0','',2,'2009-05-05');\n"
                . "CREATE TABLE `category` (\n  `catid` int(5) NOT NULL auto_increment,\n  `catname` varchar(255) NOT NULL default '',\n"
                . "  `parent` int(5) NOT NULL default '0',\n  PRIMARY KEY (`catid`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
                . "CREATE TABLE `RunFans` (\n  `email` varchar(64) NOT NULL default '',\n  `name` varchar(128) NOT NULL default '',\n"
                . "  `country` varchar(128) NOT NULL default '',\n  `url` varchar(254) default NULL,\n  `pending` tinyint(1) NOT NULL default '0',\n"
                . "  `password` varchar(255) NOT NULL default '',\n  `showemail` tinyint(1) NOT NULL default '1',\n  `showurl` tinyint(1) NOT NULL default '1',\n"
                . "  `added` date default NULL,\n  PRIMARY KEY (`email`)\n) ENGINE=MyISAM DEFAULT CHARSET=latin1;\n"
                . "INSERT INTO `RunFans` VALUES ('one@example.com','One','Canada','',0,'',1,1,'2009-05-05'),('two@example.com','Two','Canada','',0,'',1,1,'2009-05-05');\n"
            );

            $browser = $site->browser;
            $browser->upload('/public/admin/import/enthusiast/connect', 'sql_dump', $dump, ['_conn_mode' => 'dump']);
            unlink($dump);
            $browser->post('/public/admin/import/enthusiast/options', ['conflict_strategy' => 'skip', 'import_owned_listings' => '1', 'import_members' => '1']);
            $preview = $browser->get('/public/admin/import/enthusiast/preview');

            // Unit 7-5b: Run needs a checked backup first (or the owner's tick). Without
            // one nothing starts; the Preview's backup is made, checked and noted on this
            // server (an upsert into lstr_site_settings), and then Run starts.
            $runsBefore = (int) $site->value('SELECT COUNT(*) FROM lstr_import_runs');
            $back       = $browser->post('/public/admin/import/enthusiast/run'); // back on the Preview, with why
            $download   = $browser->post('/public/admin/import/enthusiast/backup');
            $noted      = json_decode((string) $site->value("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'backup_checked_database'"), true);
            $report->check(
                "{$label}: Run waits for a backup; the Preview's backup is a checked database one, noted",
                $preview->contains('Back Up Luster First') && $preview->contains('name="own_backup"')
                    && (int) $site->value('SELECT COUNT(*) FROM lstr_import_runs') === $runsBefore
                    && $back->contains('Back up Luster first')
                    && $download->status === 200 && str_starts_with($download->body, 'PK')
                    && is_array($noted) && ($noted['bytes'] ?? 0) === strlen($download->body)
                    && abs(time() - (int) ($noted['at'] ?? 0)) < 300,
                "status {$download->status}, {$download->contentType}, noted " . json_encode($noted) . "\n" . $back->excerpt()
            );
            $page = $browser->post('/public/admin/import/enthusiast/run');

            $row   = $site->rows('SELECT * FROM lstr_import_runs ORDER BY id DESC LIMIT 1')[0] ?? null;
            $saved = is_array($row) && is_string($row['report']) ? ImportReport::fromJson($row['report']) : null;
            $report->check(
                "{$label}: a run through the real pages writes its row and finalizes it",
                $row !== null && $row['source'] === 'enthusiast' && in_array($row['outcome'], ['finished', 'errors'], true)
                    && $row['finished_at'] !== null && (int) $row['admin_id'] > 0 && preg_match('/^[0-9a-f]{32}$/', (string) $row['lease']) === 1,
                json_encode($row === null ? null : array_diff_key($row, ['report' => 1]))
            );
            $report->check(
                "{$label}: its saved report reads back, names the upload by kind and holds no login",
                $saved !== null && $saved->header['connection'] === 'sql_file' && $saved->result !== null
                    && !str_contains((string) $row['report'], 'old_pass') && !str_contains((string) $row['report'], $server->user . '@'),
                $saved === null ? 'unreadable' : $saved->toText()
            );
            $report->check(
                "{$label}: the run let go of its lock",
                glob($site->root . '/storage/cache/import_run_*.lock') === [],
                implode(', ', glob($site->root . '/storage/cache/import_run_*.lock') ?: [])
            );
            $report->check("{$label}: the result page shows the saved run", $page->status === 200 && $page->contains('Your data came over.'), $page->excerpt());
            $download = $browser->get('/public/admin/import/enthusiast/report');
            $report->check("{$label}: the download is the saved report", $download->contains('Read from: an SQL file you uploaded'), $download->excerpt());

            // Unit 7-3: its totals, and the history's pages, through the real routes.
            $runId  = (int) ($row['id'] ?? 0);
            $totals = $saved !== null ? ImportRuns::totalsOf($saved) : null;
            $report->check(
                "{$label}: the row holds the run's totals (Migration 118)",
                $totals !== null && (int) $row['imported'] === $totals['imported'] && (int) $row['skipped'] === $totals['skipped']
                    && (int) $row['problems'] === $totals['problems'] && (int) $row['pictures_missing'] === $totals['pictures_missing'] && $totals['imported'] > 0,
                json_encode(['row' => array_intersect_key((array) $row, array_flip(ImportRunRepo::TOTALS)), 'report' => $totals])
            );
            $history = $browser->get('/public/admin/import/history');
            $report->check(
                "{$label}: the history lists the run with its totals",
                $history->status === 200 && $history->contains('Enthusiast #' . $runId) && $totals !== null
                    && $history->contains(number_format($totals['imported']) . ' imported, ' . number_format($totals['skipped']) . ' skipped'),
                $history->excerpt()
            );
            $runPage = $browser->get('/public/admin/import/runs/' . $runId);
            $report->check(
                "{$label}: the run's page draws from its saved report",
                $runPage->status === 200 && $runPage->contains('Your data came over.') && $runPage->contains('Old pages') && $runPage->contains('/admin/import/runs/' . $runId . '/report'),
                $runPage->excerpt()
            );
            $byNumber = $browser->get('/public/admin/import/runs/' . $runId . '/report');
            $report->check("{$label}: the report downloads by its number", $byNumber->contains('Read from: an SQL file you uploaded'), $byNumber->excerpt());

            // Unit 7-6a: what the run read stays for 2 hours (S5 = A): the upload's tables on
            // this server, named by a keep record with no login in it, and the result page
            // offers Run again.
            $keepRecord = static function () use ($site): ?array {
                $files = glob($site->root . '/storage/cache/import_keep_*.json') ?: [];
                $json  = count($files) === 1 ? file_get_contents($files[0]) : false;
                return $json === false ? null : ['file' => basename($files[0]), 'json' => $json, 'record' => json_decode($json, true)];
            };
            $kept    = $keepRecord();
            $kprefix = (string) ($kept['record']['prefix'] ?? '');
            $staged  = static fn(string $prefix): int => $prefix === '' ? -1 : (int) $site->value(
                'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
                [addcslashes($prefix, '_%') . '%']
            );
            $report->check(
                "{$label}: the run keeps the upload's tables on the server for 2 hours, by a keep that holds no login",
                $kept !== null && preg_match('/^lstr_tmp_[0-9a-f]{16}_$/', $kprefix) === 1 && $staged($kprefix) === 3
                    && ($kept['record']['run'] ?? null) === $runId && !str_contains($kept['json'], 'old_pass') && !str_contains($kept['json'], 'old_user')
                    && $page->contains('The old database stays connected until') && $page->contains('Run Again With the Same Settings'),
                json_encode($kept) . ' tables ' . $staged($kprefix) . "\n" . $page->excerpt()
            );

            // Run again is the Preview again; its run takes the same keep.
            $again   = $browser->get('/public/admin/import/enthusiast/preview');
            $browser->post('/public/admin/import/enthusiast/run');
            $second  = (int) $site->value('SELECT MAX(id) FROM lstr_import_runs');
            $handed  = $keepRecord();
            $report->check(
                "{$label}: Run again reads the kept tables and its run takes the keep on",
                $again->status === 200 && $again->contains('Back Up Luster First') && $second > $runId
                    && ($handed['file'] ?? null) === $kept['file'] && ($handed['record']['run'] ?? null) === $second && $staged($kprefix) === 3,
                json_encode($handed) . "\n" . $again->excerpt()
            );
            // Unit 7-6b: both pages say what Run again reads: the SQL file and when it was
            // uploaded, a copy from then.
            $report->check(
                "{$label}: the Preview and step 5 name the SQL file, when it was uploaded, and that it's a copy",
                $again->contains('The SQL file you uploaded on ') && $again->contains('An uploaded file is a copy from when it was exported')
                    && $page->contains('Run again reads the SQL file you uploaded on ') && !$again->contains('old_user'),
                $again->excerpt() . "\n" . $page->excerpt()
            );

            // The 24-hour sweep, made to count every staging table as old: the kept ones stay,
            // another upload's go.
            $site->luster()->pdo()->exec('CREATE TABLE `lstr_tmp_ffffffffffffffff_owned` (`id` int) ENGINE=InnoDB');
            $sweeper = new ImportController(new Application($site->root, $site->root . '/config/app.php'), keeps: new ImportKeeps($site->root . '/storage/cache', static fn(): int => time()));
            $sweep   = new \ReflectionMethod(ImportController::class, 'dropDumpTablesOlderThan');
            $sweep->invoke($sweeper, -1);
            $report->check(
                "{$label}: the 24-hour sweep leaves the tables a keep names and drops another upload's",
                $staged($kprefix) === 3 && $staged('lstr_tmp_ffffffffffffffff_') === 0,
                'kept ' . $staged($kprefix) . ', other ' . $staged('lstr_tmp_ffffffffffffffff_')
            );

            // A first run making its keep while the sweep looks for old tables (its upload a
            // day old, no keep yet) waits for the sweep, then finds its upload gone, instead
            // of keeping tables the sweep drops.
            $site->luster()->pdo()->exec('CREATE TABLE `lstr_tmp_eeeeeeeeeeeeeeee_owned` (`id` int) ENGINE=InnoDB');
            $runner = new ImportKeeps($site->root . '/storage/cache', static fn(): int => time(), 0);
            $upload = ['files' => [], 'prefix' => 'lstr_tmp_eeeeeeeeeeeeeeee_', 'tables' => ['owned']];
            /** @var HookedPdo $hooked */
            $hooked = $server->connect($site->database, HookedPdo::class);
            $during = null;
            $hooked->beforeStatement = static function (string $sql) use (&$during, $runner, $upload, $site): void {
                if ($during === null && str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
                    $during = $runner->make(1, 'enthusiast', 'sql_file', $upload, $site->luster()->pdo());
                }
            };
            $sweepApp = new Application($site->root, $site->root . '/config/app.php');
            (new \ReflectionProperty(Database::class, 'pdo'))->setValue($sweepApp->getDatabase(), $hooked);
            $sweep->invoke(new ImportController($sweepApp, keeps: new ImportKeeps($site->root . '/storage/cache', static fn(): int => time())), -1);
            $after = $runner->make(1, 'enthusiast', 'sql_file', $upload, $site->luster()->pdo());
            $report->check(
                "{$label}: a keep made while the sweep looks waits for it, then finds its day-old upload gone",
                $during === ImportKeeps::BUSY && $after === ImportKeeps::MISSING
                    && $staged('lstr_tmp_eeeeeeeeeeeeeeee_') === 0 && $staged($kprefix) === 3,
                json_encode(['during' => is_string($during) ? $during : get_debug_type($during), 'after' => is_string($after) ? $after : get_debug_type($after),
                    'upload' => $staged('lstr_tmp_eeeeeeeeeeeeeeee_'), 'kept' => $staged($kprefix)])
            );

            // A save left open on Luster's own connection: a real transaction with a
            // row lock in it, as an importer that couldn't undo a save leaves it.
            $luster = $site->luster();
            $runs   = new ImportRuns($luster, $site->root . '/storage/cache', static fn(): Database => $site->luster());
            $header = ImportReport::header('enthusiast', 'Enthusiast', 1, 'check', 'live', [], 'skip', 'none', [], gmdate('Y-m-d\TH:i:s\Z'));
            $run    = $runs->start(new ImportReport($header, ImportReport::RUNNING), 1);
            $luster->pdo()->beginTransaction();
            $luster->pdo()->exec("INSERT INTO lstr_activity_log (action, description) VALUES ('check.open', 'left open')");
            $done = $runs->finish($run, new ImportReport($header, ImportReport::FAILED, null, 'It stopped.'));
            $after = $site->rows('SELECT outcome FROM lstr_import_runs WHERE id = ?', [$run->id])[0]['outcome'] ?? null;
            $leaked = (int) ($site->rows("SELECT COUNT(*) AS n FROM lstr_activity_log WHERE action = 'check.open'")[0]['n'] ?? -1);
            $report->check(
                "{$label}: with a save left open, a second connection finalizes the row and the save stays open, uncommitted",
                $done['saved'] && $after === 'failed' && $luster->pdo()->inTransaction() && $leaked === 0,
                json_encode(['saved' => $done['saved'], 'outcome' => $after, 'open' => $luster->pdo()->inTransaction(), 'visible' => $leaked])
            );
            $luster->pdo()->rollBack();

            // The row itself locked by the open save: the second connection gives up
            // after a few seconds instead of waiting on it.
            $run = $runs->start(new ImportReport($header, ImportReport::RUNNING), 1);
            $luster->pdo()->beginTransaction();
            $lock = $luster->pdo()->prepare('SELECT id FROM lstr_import_runs WHERE id = ? FOR UPDATE');
            $lock->execute([$run->id]);
            $lock->fetchAll();
            $began = microtime(true);
            $done  = $runs->finish($run, new ImportReport($header, ImportReport::FAILED, null, 'It stopped.'));
            $took  = microtime(true) - $began;
            $luster->pdo()->rollBack();
            $report->check(
                "{$label}: a locked row makes the second connection give up within seconds, and the report goes to the session",
                !$done['saved'] && $took < 20.0 && $done['json'] !== '',
                sprintf('saved %s after %.1f s', $done['saved'] ? 'yes' : 'no', $took)
            );

            // Close to the budget, in multibyte text, on a strict session.
            $strict = $site->luster();
            $strict->pdo()->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            $errors = array_map(static fn(int $i): string => "Café #{$i} 🌙 " . str_repeat('é', 200), range(1, 4000));
            $big    = new ImportReport($header, ImportReport::ERRORS, new ImportResult(
                [['type' => 'Members', 'imported' => 0, 'skipped' => 0, 'warnings' => [], 'errors' => $errors, 'skipped_items' => []]], [], 1.0, 'enthusiast_unprefixed',
            ));
            $json = $big->encode();
            $repo = new \Luster\Repositories\ImportRunRepo($strict);
            $id   = $repo->start('enthusiast', 1, '', (new ImportReport($header, ImportReport::RUNNING))->encode());
            $ok   = $repo->finish($id, 'errors', '', $json);
            $back = (string) ($site->rows('SELECT report FROM lstr_import_runs WHERE id = ?', [$id])[0]['report'] ?? '');
            $read = ImportReport::fromJson($back)->result;
            $report->check(
                "{$label}: a report just under 2 MB in multibyte text fits MEDIUMTEXT on a strict session, byte for byte",
                $ok && strlen($json) > ImportReport::BUDGET / 2 && strlen($json) <= ImportReport::BUDGET && $back === $json
                    && $read !== null && count($read->rows[0]['errors']) + ($read->rows[0]['cut']['errors'] ?? 0) === 4000,
                sprintf('%d bytes saved, %d read back', strlen($json), strlen($back))
            );

            // A template import's row and coverage, read back on a real server.
            $coverage = new TemplateCoverage([['type' => 'listing', 'key' => 'stats_template', 'scope' => 5, 'label' => 'Café Moons: Stats']]);
            $tplId    = $runs->recordTemplateImport(new ImportReport(ImportReport::header(ImportRunRepo::TEMPLATES, 'Fanatically templates', 1, 'check', 'template_zip', [], '', 'none', [], gmdate('Y-m-d\TH:i:s\Z')), ImportReport::FINISHED,
                new ImportResult([['type' => 'Templates saved', 'imported' => 1, 'skipped' => 0, 'warnings' => [], 'errors' => [], 'skipped_items' => []]], [], 0.1, 'fanatically_templates')), $coverage, 1);
            $readBack = array_values(array_filter($runs->templateCoverage(), static fn(array $r): bool => $r['id'] === $tplId));
            $report->check(
                "{$label}: a template import's row keeps its coverage, multibyte labels included",
                $tplId !== null && count($readBack) === 1 && $readBack[0]['coverage']->saved === $coverage->saved && $readBack[0]['finished_at'] !== null,
                json_encode($readBack === [] ? null : $readBack[0]['coverage']->saved)
            );

            // Delete, through the real form (CSRF and all): the run's row goes, the history says so.
            $deleted = $browser->post('/public/admin/import/runs/' . $runId . '/delete');
            $left    = $site->rows('SELECT id FROM lstr_import_runs WHERE id = ?', [$runId]);
            $report->check(
                "{$label}: Delete removes a run's row and the history says so",
                $runId > 0 && $left === [] && $deleted->status === 200 && $deleted->contains('Import report #' . $runId . ' deleted.'),
                $deleted->excerpt()
            );

            // Unit 7-6a: deleting the first run's report leaves the keep (it's the second
            // run's); Forget, through the real form, drops the tables and the record.
            $report->check(
                "{$label}: deleting the old run's report leaves what's kept",
                ($keepRecord()['record']['run'] ?? null) === $second && $staged($kprefix) === 3,
                json_encode($keepRecord())
            );
            $forgot = $browser->post('/public/admin/import/enthusiast/forget');
            $report->check(
                "{$label}: Forget drops the kept tables and the keep, and says so",
                $forgot->status === 200 && $forgot->contains('Luster has let go of the old database')
                    && $staged($kprefix) === 0 && (glob($site->root . '/storage/cache/import_keep_*') ?: []) === [],
                'tables ' . $staged($kprefix) . "\n" . $forgot->excerpt()
            );
        } catch (\Throwable $e) {
            $report->fail("{$label}: the checks ran", get_class($e) . ': ' . $e->getMessage());
        }
    }

    private static function runAsImportPage(ImportSourceInterface $adapter, \PDO $source, LusterSite $site, array $choices, ?\Closure $previewed = null): ImportResult
    {
        $db      = $site->luster();
        $target  = $db->pdo();
        $runLock = new MemberTableClaims($db, 'realdb-check');
        if ($adapter instanceof WritesMembers) {
            $adapter->useLocks(new ImportLocks(
                $db, $runLock, new MemberAddressLock($db, 'realdb-check'),
                new MemberAddressHandover($db, $site->config()), new FieldRepo($db, $site->config()),
            ));
        }

        // The import page gives the Preview a connection of its own to compare addresses on.
        if ($adapter instanceof MatchesAddresses) {
            $adapter->useOwnConnection(static fn(): \PDO => $site->luster()->pdo());
        }

        $options = ImportOptions::fromPost($choices);
        $preview = $adapter->preview($source, $target, $options);
        if ($previewed !== null) {
            $previewed($preview);
        }

        // The wizard shows where the members are and asks the owner to confirm it.
        if ($preview->memberConfirmation !== null) {
            $options = ImportOptions::fromPost($choices + ['_member_consent' => $preview->memberConfirmation['fingerprint']]);
        }

        return $runLock->run(static fn(): ImportResult => $adapter->run($source, $target, $options));
    }

    /** @param array<string, string> $choices What the owner picked in the wizard. */
    private static function importAndReport(Report $report, string $label, ImportSourceInterface $adapter, \PDO $source, LusterSite $site, array $choices): ?ImportResult
    {
        try {
            $result = self::runAsImportPage($adapter, $source, $site, $choices, static function () use ($report, $label): void {
                $report->check("{$label}: the preview runs", true);
            });
        } catch (\Throwable $e) {
            $report->fail("{$label}: the import ran", get_class($e) . ': ' . $e->getMessage());
            return null;
        }

        $report->check("{$label}: the import has no errors ({$result->totalImported()} records)", !$result->hasErrors() && $result->totalImported() > 0, $result->toText());

        return $result;
    }
}
