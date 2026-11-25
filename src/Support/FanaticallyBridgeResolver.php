<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Turns a Fanatically listing ID into a Luster listing ID for the Fanatically
 compatibility bridge (public/compat/fanatically/), using the listing records
 the Fanatically import saves. It also finds old category links' categories and
 the listings Fanatically's "latest" boxes pick from.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Import\FanaticallyCategorySlugs;
use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
use Luster\Repositories\ImportRecordRepo;
use PDO;

/**
 * Lookup used by the Fanatically bridge.
 *
 * Every Fanatically site numbers its listings from 1, so a listing number on
 * its own can belong to more than one site.
 *
 *  - With a source key (the bridge's LUSTER_FN_SOURCE setting): only that
 *    site's own records ('fanatically:<key>'). Never anything else, not the
 *    shared records earlier imports left and not another site's, so a page
 *    can't show another site's listing or take its joins.
 *  - Without one: every Fanatically record for that listing number, from any
 *    site, plus the shared ones. If they all point at one Luster listing,
 *    that's the answer; none, or more than one, is no answer.
 *
 * A failed database read is never "no answer": PDO throws, and the bridge shows
 * an error instead of guessing (CompatBridge).
 */
final class FanaticallyBridgeResolver
{
    /** A "latest" box of owned listings, found through the listing links. */
    public const LATEST_OWNED = 'owned';

    /** A "latest" box of joined listings, found through the import records. */
    public const LATEST_JOINED = 'joined';

    /**
     * @param string $sourceKey '' for no setting, or one site's Source ID.
     * @return int|null The Luster listing ID, or null when there's no single
     *                  answer.
     */
    public static function resolve(PDO $db, int $fnListingId, string $sourceKey): ?int
    {
        $ids = self::matches($db, $fnListingId, $sourceKey);

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * Every Luster listing the records point at for this listing number, each
     * once. One is the answer; none means no link; more than one means the
     * number belongs to more than one site, and LUSTER_FN_SOURCE has to say
     * which. A source key that isn't a valid Source ID matches nothing.
     *
     * @return list<int>
     */
    public static function matches(PDO $db, int $fnListingId, string $sourceKey): array
    {
        if ($fnListingId <= 0) {
            return [];
        }

        if ($sourceKey !== '') {
            if (!ListingAdminSourceKey::isValid($sourceKey)) {
                return [];
            }
            $stmt = $db->prepare(
                'SELECT DISTINCT listing_id FROM lstr_listing_external_refs
                  WHERE source = :src AND external_id = :eid'
            );
            $stmt->execute(['src' => FanaticallySourceKey::refSource($sourceKey), 'eid' => (string) $fnListingId]);
        } else {
            // The 'fanatically:' start is compared as a fixed string, never with LIKE.
            $prefix = FanaticallySourceKey::LEGACY_SOURCE . ':';
            $stmt   = $db->prepare(
                'SELECT DISTINCT listing_id FROM lstr_listing_external_refs
                  WHERE external_id = :eid
                    AND (source = :legacy OR SUBSTR(source, 1, :len) = :prefix)'
            );
            $stmt->bindValue(':eid', (string) $fnListingId);
            $stmt->bindValue(':legacy', FanaticallySourceKey::LEGACY_SOURCE);
            $stmt->bindValue(':len', strlen($prefix), PDO::PARAM_INT);
            $stmt->bindValue(':prefix', $prefix);
            $stmt->execute();
        }

        $ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
        sort($ids);

        return $ids;
    }

    /**
     * The Luster category an old Fanatically category link leads to (?fan_cat= on
     * the owned page, ?category= on the joined page), through the records the
     * Fanatically import saved. Read the way Fanatically read it: a value of only
     * digits is Fanatically's category number (CATEGORY records), anything else a
     * slug (CATEGORY_SLUG records, by the slug's SHA-256; FanaticallyCategorySlugs).
     *
     * The same sites as matches(): with a source key only that site's records,
     * without one every Fanatically site's, and an answer only when they all lead
     * to one category. Null for no answer, a key that isn't a valid Source ID, or
     * an install from before the records table (Migration 115).
     *
     * @throws \Throwable when the records can't be read.
     */
    public static function category(PDO $db, string $value, string $sourceKey): ?int
    {
        if ($value === '' || ($sourceKey !== '' && !ListingAdminSourceKey::isValid($sourceKey))) {
            return null;
        }
        if (ctype_digit($value)) {
            // Fanatically reads it as a number, so '007' is 7.
            $number = ltrim($value, '0');
            if ($number === '' || strlen($number) > 18) {
                return null;
            }
            [$entity, $externalId] = [ImportRecordRepo::CATEGORY, $number];
        } else {
            [$entity, $externalId] = [ImportRecordRepo::CATEGORY_SLUG, FanaticallyCategorySlugs::recordId($value)];
        }
        if (!(new ImportRecordRepo($db))->isAvailable()) {
            return null;
        }

        $sql    = 'SELECT DISTINCT target_id FROM ' . ImportRecordRepo::TABLE . "
                    WHERE entity = :entity AND external_id = :eid AND placement = ''";
        $params = ['entity' => $entity, 'eid' => $externalId];
        if ($sourceKey !== '') {
            $sql          .= ' AND source = :src';
            $params['src'] = FanaticallySourceKey::refSource($sourceKey);
        } else {
            // As in matches(): the 'fanatically:' start compared as a fixed string.
            $prefix            = FanaticallySourceKey::LEGACY_SOURCE . ':';
            $sql              .= ' AND (source = :legacy OR SUBSTR(source, 1, :len) = :prefix)';
            $params['legacy']  = FanaticallySourceKey::LEGACY_SOURCE;
            $params['len']     = strlen($prefix);
            $params['prefix']  = $prefix;
        }

        $stmt = $db->prepare($sql);
        foreach ($params as $name => $param) {
            $stmt->bindValue(':' . $name, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * Which Fanatically site a "latest" box picks from (the latest-listing and
     * latest-joined-listing embeds with $luster_latest_by = 'fanatically'), as
     * that site's records' source:
     *  - with a source key, that site's ('fanatically:<key>'), whatever else is
     *    imported. A key that isn't a valid Source ID is '', so nothing;
     *  - without one, the one Fanatically site Luster has records for, listing
     *    links and import records together. The old shared 'fanatically' source
     *    counts as a site of its own. '' when there's none.
     *
     * Null when there's no key and more than one site: the page has to say which
     * (LUSTER_FN_SOURCE), since picking from every site could show a listing this
     * site never had.
     *
     * @throws \Throwable when the records can't be read.
     */
    public static function latestSource(PDO $db, string $sourceKey): ?string
    {
        if ($sourceKey !== '') {
            return ListingAdminSourceKey::isValid($sourceKey) ? FanaticallySourceKey::refSource($sourceKey) : '';
        }

        $sources = self::fanaticallySources($db, 'lstr_listing_external_refs');
        if ((new ImportRecordRepo($db))->isAvailable()) {
            $sources = array_merge($sources, self::fanaticallySources($db, ImportRecordRepo::TABLE));
        }
        $sources = array_values(array_unique($sources));

        return match (count($sources)) {
            0       => '',
            1       => $sources[0],
            default => null,
        };
    }

    /**
     * One site's imported owned listings (LATEST_OWNED: the listing links) or
     * joined listings (LATEST_JOINED: the import records), as Luster IDs, newest
     * first by the Fanatically ID each had. That's Fanatically's own "latest"
     * (show-fanatically-latest-owned.php:27, show-fanatically-latest-joined.php:22),
     * which Luster's own IDs don't keep: an import that matched an existing
     * listing keeps that listing's ID. Each Luster listing comes once, at its
     * newest place (an import can put two Fanatically listings into one). Whether
     * one is still shown is the embed's to check.
     *
     * @param string $source A latestSource() answer.
     * @return list<int>
     * @throws \Throwable when the records can't be read.
     */
    public static function latestCandidates(PDO $db, string $kind, string $source): array
    {
        if ($source === '') {
            return [];
        }

        if ($kind === self::LATEST_JOINED) {
            if (!(new ImportRecordRepo($db))->isAvailable()) {
                return [];
            }
            $stmt = $db->prepare(
                'SELECT target_id AS luster_id, external_id FROM ' . ImportRecordRepo::TABLE . "
                  WHERE source = :src AND entity = :entity AND placement = ''"
            );
            $stmt->execute(['src' => $source, 'entity' => ImportRecordRepo::JOINED]);
        } elseif ($kind === self::LATEST_OWNED) {
            $stmt = $db->prepare('SELECT listing_id AS luster_id, external_id FROM lstr_listing_external_refs WHERE source = :src');
            $stmt->execute(['src' => $source]);
        } else {
            throw new \LogicException('No "latest" box for ' . $kind . '.');
        }

        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $number = (string) $row['external_id'];
            if ($number !== '' && strlen($number) <= 18 && ctype_digit($number)) {
                $found[] = [(int) $number, (int) $row['luster_id']];
            }
        }
        usort($found, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return array_values(array_unique(array_column($found, 1)));
    }

    /**
     * The Fanatically sources one table's records have: the old shared one and
     * every 'fanatically:<key>', the start compared as a fixed string, as in
     * matches().
     *
     * @param string $table lstr_listing_external_refs or the import records table, never from outside.
     * @return list<string>
     */
    private static function fanaticallySources(PDO $db, string $table): array
    {
        $prefix = FanaticallySourceKey::LEGACY_SOURCE . ':';
        $stmt   = $db->prepare(
            "SELECT DISTINCT source FROM {$table}
              WHERE source = :legacy OR SUBSTR(source, 1, :len) = :prefix"
        );
        $stmt->bindValue(':legacy', FanaticallySourceKey::LEGACY_SOURCE);
        $stmt->bindValue(':len', strlen($prefix), PDO::PARAM_INT);
        $stmt->bindValue(':prefix', $prefix);
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
