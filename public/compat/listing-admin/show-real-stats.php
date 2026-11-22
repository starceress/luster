<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-real-stats.php. Listing Admin
 had two stats displays (show-stats for simple counts, show-real-stats for
 detailed statistics). Luster unifies both into a single stats embed, so this
 wrapper routes to the same stats embed as show-stats.php.
 Afterwards the page has the same $luster_description, $luster_page_title,
 $luster_listing_title, $luster_listing_subject, $luster_listing_url and
 $luster_meta_description the stats embed sets, empty when there's no listing.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    $luster_bridge_result = \Luster\Support\CompatBridge::run('listing-admin', 'real-stats', get_defined_vars());
    extract($luster_bridge_result['exports']);
    echo $luster_bridge_result['html'];
    unset($luster_bridge_result);
}
