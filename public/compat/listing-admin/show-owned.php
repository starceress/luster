<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-owned.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 owned listings display. No listing ID is needed because this shows all owned
 listings. The output is rendered by Luster's owned embed. The page's $status
 ('current', 'upcoming' or 'pending', as Listing Admin's pages set it) picks
 which listings show, unless the page sets $luster_status itself.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'owned', get_defined_vars());
}
