<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-stats.php. Drop this file
 and luster-bridge.php into your Fanatically folder to replace the original
 listing stats display. The listing is auto-detected from Fanatically's
 $fanatically_listing_id variable and rendered by Luster's stats embed.
 Afterwards the page has the same $luster_description, $luster_page_title,
 $luster_listing_title, $luster_listing_subject, $luster_listing_url and
 $luster_meta_description the stats embed sets, empty when there's no listing.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    $luster_bridge_result = \Luster\Support\CompatBridge::run('fanatically', 'stats', get_defined_vars());
    extract($luster_bridge_result['exports']);
    echo $luster_bridge_result['html'];
    unset($luster_bridge_result);
}
