<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for Fanatically (https://fansfansfans.net). Place this file
 alongside the Fanatically show-fanatically-*.php compatibility wrappers.
 LUSTER_PATH must be set to the absolute server path of your Luster installation.

 LUSTER_FN_SOURCE is only needed if you imported more than one Fanatically site
 into the same Luster. Set it to this site's Source ID (shown on the import's
 results page) so the bridge only uses this site's listings. Leave it blank
 otherwise.

 This file only gets things ready. Every wrapper loads it again, then asks
 Luster to draw that one include (Luster\Support\CompatBridge), which works out
 the listing from the page's $fanatically_listing_id each time (or $listing_id,
 when the page doesn't set $fanatically_listing_id). So two includes on one
 page each show their own listing.

 It's written so even very old PHP can read it: on anything older than PHP 8.1
 it shows a short message instead of an error, and Luster itself never loads.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
}

if (!defined('LUSTER_FN_SOURCE')) {
    define('LUSTER_FN_SOURCE', '');
}

$luster_bridge_ready = false;

// show-fanatically-head.php sets $luster_bridge_quiet first: it goes in the
// page's <head>, where nothing may show, so there these lines are only comments.
if (PHP_VERSION_ID < 80100) {
    if (isset($luster_bridge_quiet)) {
        echo '<!-- Luster compat: This part of the page needs PHP 8.1 or newer. '
            . 'Your host&#039;s control panel can switch this folder&#039;s PHP version. -->';
    } else {
        echo '<p class="fl-errors">This part of the page needs PHP 8.1 or newer. '
            . 'Your host&#039;s control panel can switch this folder&#039;s PHP version.</p>';
    }
} elseif (!is_file(LUSTER_PATH . '/bootstrap.php') || !is_file(LUSTER_PATH . '/vendor/autoload.php')) {
    if (!isset($luster_bridge_quiet)) {
        echo '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>';
    }
    echo '<!-- Luster compat: LUSTER_PATH in luster-bridge.php does not point at a Luster folder. '
        . 'Download the bridge again from Admin, Collective, Migration & Bridges. -->';
} else {
    if (!defined('LUSTER_BASE')) {
        define('LUSTER_BASE', LUSTER_PATH);
    }
    require_once LUSTER_PATH . '/vendor/autoload.php';
    $luster_bridge_ready = true;
}
