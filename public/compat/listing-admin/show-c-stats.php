<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Listing Admin's show-c-stats.php. Drop this file and
 luster-bridge.php into your Listing Admin folder to replace the original
 collective statistics. No listing is needed. The stats are drawn by Luster's
 collective stats embed, with its own template (Collective, Templates in
 Luster's admin).
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('listing-admin', 'c-stats', get_defined_vars());
}
