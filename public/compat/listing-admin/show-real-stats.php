<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-real-stats.php. Like the original,
 it draws nothing: it sets the collective's counts for the page to print, with
 the same names Listing Admin used. Luster works them out from its own
 collective stats:
   $affiliates (every affiliate), $affiliates_collective (the collective's own),
   $categories (every category), $categories_listed (each category's listings,
   added up), $current, $upcoming and $pending (your listings), $listings (those
   three added up), $joined (every joined listing), $approved and $unapproved
   (members), $members (both added up), and $newest (a link to your newest
   current listing).
 No listing is needed, and $fKey isn't read.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    $luster_bridge_result = \Luster\Support\CompatBridge::run('listing-admin', 'real-stats', get_defined_vars());
    extract($luster_bridge_result['exports']);
    echo $luster_bridge_result['html'];
    unset($luster_bridge_result);
}
