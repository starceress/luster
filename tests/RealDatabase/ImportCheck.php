<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Addons\Wishlist\WishlistRepo;
use Luster\Import\EnthusiastImportSource;
use Luster\Import\FanaticallyImportSource;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\ImportOptions;
use Luster\Import\ImportResult;
use Luster\Import\ImportSourceInterface;
use Luster\Import\ListingAdminImportSource;
use Luster\Import\SqlDumpLoader;
use Luster\Repositories\ImportRecordRepo;
use Luster\Support\FanaticallyBridgeResolver;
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
        self::listingAdmin($report, $server, $site);
        self::sqlDumps($report, $site);
        self::fanatically($report, $server, $site);
        self::fanaticallyBridge($report, $site);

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
        // queued updates, both on the import's own connection.
        $db          = $site->luster();
        $target      = $db->pdo();
        $runLock     = new MemberTableClaims($db, 'realdb-check');
        $addressLock = new MemberAddressLock($db, 'realdb-check');
        $import      = static function (\PDO $source, string $strategy) use ($target, $runLock, $addressLock, $choices): ImportResult {
            $adapter = new FanaticallyImportSource();
            $adapter->useLocks($runLock, $addressLock);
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
        $records = (int) $site->value("SELECT COUNT(*) FROM lstr_import_records WHERE source LIKE 'fanatically:%'");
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

        self::fanaticallyAddressLock($report, $site, $sources['a'], $import, $addressLock->nameFor($moon, 'fan-a@example.com'));
        self::fanaticallyDeletes($report, $site);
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
