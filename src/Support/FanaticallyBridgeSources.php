<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Fanatically sites a bridge can be set up for, and the setting each bridge
 uses for pages that went through Fanatically. Read by the bridge downloads
 (SettingsController::compatBridgeDownload()) and the Fanatically Bridge page
 that offers them (SettingsController::fanaticallyBridges()).
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Repositories\ImportRecordRepo;
use PDO;

/**
 * One Fanatically site is one source key (FanaticallySourceKey). Its import saves
 * two kinds of listing links in lstr_listing_external_refs:
 *  - 'fanatically:<key>': Fanatically's own listing numbers;
 *  - 'fn-la:<key>' and 'fn-enth:<key>': the Listing Admin and Enthusiast numbers
 *    Fanatically kept for listings that came into it from those scripts (origin
 *    links, FanaticallySourceKey::originSource()).
 * It can also save import records under 'fanatically:<key>' (lstr_import_records:
 * its joined listings, categories and so on), which an import of only those
 * leaves without any listing link.
 *
 * The Fanatically bridge reads Fanatically's own listing numbers and those
 * records (LUSTER_FN_SOURCE: its category links and latest joined box). The
 * Listing Admin, Enthusiast and CodeSort bridges read listing links only, in
 * "moved through Fanatically" mode (VIA_SETTINGS): the origin links of their
 * scripts (VIA_SCRIPTS), then Fanatically's own numbers, as Fanatically's own
 * files for those pages did.
 */
final class FanaticallyBridgeSources
{
    /** Each old-script bridge's "moved through Fanatically" setting, in its luster-bridge.php. */
    public const VIA_SETTINGS = [
        'listing-admin' => 'LUSTER_LA_VIA_FANATICALLY',
        'enthusiast'    => 'LUSTER_ENTH_VIA_FANATICALLY',
        'codesort'      => 'LUSTER_CS_VIA_FANATICALLY',
    ];

    /**
     * Which scripts' old numbers (FanaticallySourceKey::ORIGIN_SCRIPTS) a page of
     * each set can hold. A CodeSort page's number is its Listing Admin or
     * Enthusiast listing's, so it reads both.
     */
    public const VIA_SCRIPTS = [
        'listing-admin' => ['listing_admin'],
        'enthusiast'    => ['enthusiast'],
        'codesort'      => ['listing_admin', 'enthusiast'],
    ];

    /** The Fanatically bridge's own setting: which site's listing numbers and records it reads. */
    public const FANATICALLY_SETTING = 'LUSTER_FN_SOURCE';

    /** The kinds of listing links all() counts, by the start of their source. */
    private const KINDS = [
        'fanatically'   => FanaticallySourceKey::LEGACY_SOURCE . ':',
        'listing_admin' => 'fn-la:',
        'enthusiast'    => 'fn-enth:',
    ];

    /**
     * Every Fanatically site with a listing link or an import record saved, by
     * Source ID, with how many of each kind it has. Sites whose source doesn't
     * hold a valid Source ID are left out (they can't be a bridge setting). An
     * install from before the records table (Migration 115) has no records.
     *
     * @return list<array{key: string, fanatically: int, listing_admin: int, enthusiast: int, records: int}>
     * @throws \Throwable when the links or records can't be read.
     */
    public static function all(PDO $db): array
    {
        $sites = [];
        $count = static function (string $key, string $kind, int $n) use (&$sites): void {
            if (!ListingAdminSourceKey::isValid($key)) {
                return;
            }
            $sites[$key] ??= ['key' => $key, 'fanatically' => 0, 'listing_admin' => 0, 'enthusiast' => 0, 'records' => 0];
            $sites[$key][$kind] += $n;
        };

        foreach (self::countsBySource($db, 'lstr_listing_external_refs', array_values(self::KINDS)) as $source => $n) {
            foreach (self::KINDS as $kind => $start) {
                if (str_starts_with($source, $start)) {
                    $count(substr($source, strlen($start)), $kind, $n);
                    break;
                }
            }
        }

        if ((new ImportRecordRepo($db))->isAvailable()) {
            $start = FanaticallySourceKey::LEGACY_SOURCE . ':';
            foreach (self::countsBySource($db, ImportRecordRepo::TABLE, [$start]) as $source => $n) {
                if (str_starts_with($source, $start)) {
                    $count(substr($source, strlen($start)), 'records', $n);
                }
            }
        }
        ksort($sites, SORT_STRING);

        return array_values($sites);
    }

    /**
     * How many links or records a bridge of $set set to Source ID $key would
     * read: 0 means the key names no Fanatically site that bridge can use. For
     * the Fanatically bridge, its own listing numbers and import records; for
     * the others, their scripts' origin links plus Fanatically's own numbers
     * (the lookup's second step), never the records.
     *
     * @throws \InvalidArgumentException for a set with no Fanatically setting or a key that isn't a valid Source ID.
     * @throws \Throwable when the links or records can't be read.
     */
    public static function linksFor(PDO $db, string $set, string $key): int
    {
        if (!ListingAdminSourceKey::isValid($key)) {
            throw new \InvalidArgumentException("That isn't a valid Source ID.");
        }
        if ($set !== 'fanatically' && !isset(self::VIA_SCRIPTS[$set])) {
            throw new \InvalidArgumentException('The ' . $set . " bridge has no Fanatically setting.");
        }

        $sources = [FanaticallySourceKey::refSource($key)];
        foreach (self::VIA_SCRIPTS[$set] ?? [] as $script) {
            $sources[] = FanaticallySourceKey::originSource($script, $key);
        }
        $links = self::countIn($db, 'lstr_listing_external_refs', $sources);

        if ($set === 'fanatically' && (new ImportRecordRepo($db))->isAvailable()) {
            $links += self::countIn($db, ImportRecordRepo::TABLE, [FanaticallySourceKey::refSource($key)]);
        }

        return $links;
    }

    /**
     * The bridge downloads one Fanatically site can use, as the bridge's name, its
     * set and the query parameter that fills in the site's Source ID: the
     * Fanatically bridge for its own listing numbers or import records, and each
     * old-script bridge with a listing link it reads. Those bridges read the old
     * numbers Fanatically kept from their own scripts (VIA_SCRIPTS), and
     * Fanatically's own numbers when there aren't any, as Fanatically's own files
     * did. So a bridge is offered when the site has either, the same links
     * linksFor() counts, and never one that the download would then refuse. The
     * Fanatically Bridge page (templates/admin/collective/fanatically-bridges.php)
     * shows them.
     *
     * @param array{key: string, fanatically: int, listing_admin: int, enthusiast: int, records: int} $site
     * @return list<array{name: string, set: string, param: string}>
     */
    public static function downloadsFor(array $site): array
    {
        $downloads = [];
        if ($site['fanatically'] + $site['records'] > 0) {
            $downloads[] = ['name' => 'Fanatically', 'set' => 'fanatically', 'param' => 'source'];
        }
        $names = ['listing-admin' => 'Listing Admin', 'enthusiast' => 'Enthusiast', 'codesort' => 'CodeSort'];
        foreach (self::VIA_SCRIPTS as $set => $scripts) {
            $links = $site['fanatically'];
            foreach ($scripts as $script) {
                $links += $site[$script];
            }
            if ($links > 0) {
                $downloads[] = ['name' => $names[$set], 'set' => $set, 'param' => 'via'];
            }
        }

        return $downloads;
    }

    /**
     * How many rows of $table each source starting with one of $starts has.
     * The starts are compared as fixed strings, never with LIKE.
     *
     * @param list<string> $starts
     * @return array<string, int> source => rows
     */
    private static function countsBySource(PDO $db, string $table, array $starts): array
    {
        $where = [];
        foreach (array_keys($starts) as $i) {
            $where[] = "SUBSTR(source, 1, :len{$i}) = :start{$i}";
        }
        $stmt = $db->prepare(
            'SELECT source, COUNT(*) AS n FROM ' . $table . '
              WHERE ' . implode(' OR ', $where) . '
              GROUP BY source'
        );
        foreach ($starts as $i => $start) {
            $stmt->bindValue(':len' . $i, strlen($start), PDO::PARAM_INT);
            $stmt->bindValue(':start' . $i, $start);
        }
        if (!$stmt->execute()) {
            throw new \RuntimeException("the database didn't answer");
        }

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['source']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * How many rows of $table have one of $sources.
     *
     * @param list<string> $sources
     */
    private static function countIn(PDO $db, string $table, array $sources): int
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM ' . $table . '
              WHERE source IN (' . implode(', ', array_fill(0, count($sources), '?')) . ')'
        );
        if (!$stmt->execute($sources)) {
            throw new \RuntimeException("the database didn't answer");
        }

        return (int) $stmt->fetchColumn();
    }
}
