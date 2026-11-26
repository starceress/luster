<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility bridge for CodeSort (https://gitlab.com/tfl-php-scripts/codesort).
 Place this file alongside the CodeSort show-codes.php and show-donate.php
 compatibility wrappers. LUSTER_PATH must be set to the absolute server path
 of your Luster installation.

 LUSTER_CS_VIA_FANATICALLY is for CodeSort pages whose listings went to
 Fanatically and then to Luster. Set it to that Fanatically site's Source ID
 (shown on the Fanatically import's results page), and the bridge reads
 $listing the way Fanatically's own files did: the Listing Admin or Enthusiast
 number Fanatically kept (when both are there, they have to be the same
 listing), then Fanatically's own listing number. It never uses the CodeSort
 import's links then. Downloading the bridge from the links on Admin,
 Collective, Migration & Bridges fills it in. Leave it blank for pages Luster's
 own CodeSort import brought over.

 This file only gets things ready. Every wrapper loads it again, then asks
 Luster to draw that one include (Luster\Support\CompatBridge), which works out
 the listing from the page's $listing each time, through the links the CodeSort
 import saved. So two includes on one page each show their own listing.

 It's written so even very old PHP can read it: on anything older than PHP 8.1
 it shows a short message instead of an error, and Luster itself never loads.
*/

if (!defined('LUSTER_PATH')) {
    define('LUSTER_PATH', '%%LUSTER_PATH%%');
}

if (!defined('LUSTER_CS_VIA_FANATICALLY')) {
    define('LUSTER_CS_VIA_FANATICALLY', '');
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
