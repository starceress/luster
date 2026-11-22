<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for Listing Admin (https://github.com/DudeThatsErin/listingadmin).
 Place this file alongside the Listing Admin show-*.php compatibility wrappers.
 LUSTER_PATH must be set to the absolute server path of your Luster installation.

 LUSTER_LA_SOURCE is only needed if you imported more than one Listing Admin
 install into the same Luster. Set it to this install's Source ID (shown on
 the import's results page) so the bridge only uses this install's listing
 links. Leave it blank otherwise.

 This file only gets things ready. Every wrapper loads it again, then asks
 Luster to draw that one include (Luster\Support\CompatBridge), which works out
 the listing from the page's $fKey (the listing number every Listing Admin page
 sets, like $fKey = 1;) each time, through the links the Listing Admin import
 saved. So two includes on one page each show their own listing.

 It's written so even very old PHP can read it: on anything older than PHP 8.1
 it shows a short message instead of an error, and Luster itself never loads.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
}

if (!defined('LUSTER_LA_SOURCE')) {
    define('LUSTER_LA_SOURCE', '');
}

$luster_bridge_ready = false;

if (PHP_VERSION_ID < 80100) {
    echo '<p class="fl-errors">This part of the page needs PHP 8.1 or newer. '
        . 'Your host&#039;s control panel can switch this folder&#039;s PHP version.</p>';
} elseif (!is_file(LUSTER_PATH . '/bootstrap.php') || !is_file(LUSTER_PATH . '/vendor/autoload.php')) {
    echo '<p class="fl-errors">Luster embed error: this part of the page couldn&#039;t be shown.</p>'
        . '<!-- Luster compat: LUSTER_PATH in luster-bridge.php does not point at a Luster folder. '
        . 'Download the bridge again from Admin, Collective, Migration & Bridges. -->';
} else {
    if (!defined('LUSTER_BASE')) {
        define('LUSTER_BASE', LUSTER_PATH);
    }
    require_once LUSTER_PATH . '/vendor/autoload.php';
    $luster_bridge_ready = true;
}
