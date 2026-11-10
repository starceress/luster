<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Turns a Fanatically listing ID into a Luster listing ID for the Fanatically
 compatibility bridge (public/compat/fanatically/luster-bridge.php), using the
 listing records the Fanatically import saves.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Import\FanaticallySourceKey;
use Luster\Import\ListingAdminSourceKey;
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
 */
final class FanaticallyBridgeResolver
{
    /**
     * @param string $sourceKey '' for no setting, or one site's Source ID.
     * @return int|null The Luster listing ID, or null when there's no single
     *                  answer (the bridge then shows "listing not found").
     */
    public static function resolve(PDO $db, int $fnListingId, string $sourceKey): ?int
    {
        if ($fnListingId <= 0) {
            return null;
        }

        if ($sourceKey !== '') {
            if (!ListingAdminSourceKey::isValid($sourceKey)) {
                return null;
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

        return count($ids) === 1 ? $ids[0] : null;
    }
}
