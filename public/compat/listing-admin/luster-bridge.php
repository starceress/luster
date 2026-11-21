<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for Listing Admin (https://github.com/DudeThatsErin/listingadmin).
 Place this file alongside the Listing Admin show-*.php compatibility wrappers.
 It reads Listing Admin's $fKey variable (the listing number every Listing Admin
 page sets, like $fKey = 1;) and resolves it to a Luster listing ID via the
 lstr_listing_external_refs table. LUSTER_PATH must be set to the absolute
 server path of your Luster installation.

 LUSTER_LA_SOURCE is only needed if you imported more than one Listing Admin
 install into the same Luster. Set it to this install's Source ID (shown on
 the import's results page) so the bridge only uses this install's listing
 links. Leave it blank otherwise.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
}

if (!defined('LUSTER_LA_SOURCE')) {
    define('LUSTER_LA_SOURCE', '');
}

// A listing ID set by hand always wins over auto-detection: $luster_fanlisting_id
// first, then the documented $luster_listing_id override. Checked before the
// lookup below, so a page that picked its listing by hand keeps it even when the
// import has saved a link for its $fKey.
if ((!isset($luster_fanlisting_id) || (int) $luster_fanlisting_id === 0) && (int) ($luster_listing_id ?? 0) > 0) {
    $luster_fanlisting_id = (int) $luster_listing_id;
}

// Auto-detect the listing from Listing Admin's $fKey. $listid and $listing_id are
// older names Luster's own guide used, still read for pages set up with them.
// The first one that is set decides, even when it's 0 (Listing Admin's number for
// the collective), so an unrelated $listing_id elsewhere on the page can't pick a
// listing. Only a whole number counts: 7 or '7', never '7abc', a list or -7.
if (!isset($luster_fanlisting_id) || (int) $luster_fanlisting_id === 0) {
    if (isset($fKey)) {
        $_lbRaw = $fKey;
    } elseif (isset($listid)) {
        $_lbRaw = $listid;
    } else {
        $_lbRaw = $listing_id ?? null;
    }

    $_lbId = (is_int($_lbRaw) || (is_string($_lbRaw) && ctype_digit($_lbRaw))) ? (int) $_lbRaw : 0;
    unset($_lbRaw);

    if ($_lbId > 0 && is_file(LUSTER_PATH . '/bootstrap.php')) {
        defined('LUSTER_BASE') || define('LUSTER_BASE', LUSTER_PATH);

        /** @var \Luster\Core\Application $_lbApp */
        $_lbApp = require LUSTER_PATH . '/bootstrap.php';

        try {
            $_lbFound = \Luster\Support\ListingAdminBridgeResolver::resolve(
                $_lbApp->getDatabase()->pdo(),
                $_lbId,
                (string) LUSTER_LA_SOURCE,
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
