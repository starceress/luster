<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for Enthusiast (https://github.com/DudeThatsErin/enth).
 Place this file alongside the Enthusiast show_*.php compatibility wrappers.
 LUSTER_PATH must be set to the absolute server path of your Luster installation.

 This file only gets things ready. Every wrapper loads it again, then asks
 Luster to draw that one include (Luster\Support\CompatBridge), which works out
 the listing from the page's $listing each time: the listing's number set by
 the fanlisting page's config.php (the same number in Luster, which the import
 keeps unless it was already taken), or its member table name (like 'huntrix').
 A listing picked by hand with
 $luster_listing_id always wins. So two includes on one page each show their
 own listing.

 It's written so even very old PHP can read it: on anything older than PHP 8.1
 it shows a short message instead of an error, and Luster itself never loads.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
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
