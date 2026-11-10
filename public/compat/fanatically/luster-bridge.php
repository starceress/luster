<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for Fanatically (https://fansfansfans.net). Place this file
 alongside the Fanatically show-fanatically-*.php compatibility wrappers. It reads
 Fanatically's $fanatically_listing_id variable and resolves it to a Luster listing
 ID via the lstr_listing_external_refs table. LUSTER_PATH must be set to the
 absolute server path of your Luster installation.

 LUSTER_FN_SOURCE is only needed if you imported more than one Fanatically site
 into the same Luster. Set it to this site's Source ID (shown on the import's
 results page) so the bridge only uses this site's listings. Leave it blank
 otherwise.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
}

if (!defined('LUSTER_FN_SOURCE')) {
    define('LUSTER_FN_SOURCE', '');
}

// A listing ID set by hand always wins over auto-detection: $luster_fanlisting_id
// first, then the documented $luster_listing_id override. Checked before the
// lookup below, so a page that picked its listing by hand keeps it.
if ((!isset($luster_fanlisting_id) || (int) $luster_fanlisting_id === 0) && (int) ($luster_listing_id ?? 0) > 0) {
    $luster_fanlisting_id = (int) $luster_listing_id;
}

// Auto-detect listing ID from Fanatically's $fanatically_listing_id variable
if (!isset($luster_fanlisting_id) || (int) $luster_fanlisting_id === 0) {
    $_lbId = (int) ($fanatically_listing_id ?? 0);

    if ($_lbId > 0 && is_file(LUSTER_PATH . '/bootstrap.php')) {
        defined('LUSTER_BASE') || define('LUSTER_BASE', LUSTER_PATH);

        /** @var \Luster\Core\Application $_lbApp */
        $_lbApp = require LUSTER_PATH . '/bootstrap.php';

        try {
            $_lbFound = \Luster\Support\FanaticallyBridgeResolver::resolve(
                $_lbApp->getDatabase()->pdo(),
                $_lbId,
                (string) LUSTER_FN_SOURCE,
            );

            if ($_lbFound !== null) {
                $luster_fanlisting_id = $_lbFound;
            }
        } catch (\Throwable) {
        }

        unset($_lbApp, $_lbFound, $_lbId);
    }
}

// Nothing found: the wrappers check for 0 and show "listing not found".
$luster_fanlisting_id = (int) ($luster_fanlisting_id ?? 0);
