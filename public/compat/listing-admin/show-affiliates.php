<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-affiliates.php. Drop this file
 and luster-bridge.php into your Listing Admin folder to replace the original
 affiliates display. The listing is auto-detected from Listing Admin's $fKey
 variable and the affiliates are rendered by Luster's affiliates embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'affiliates', get_defined_vars());
}
