<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-random-owned.php. Drop
 this file and luster-bridge.php into your Fanatically folder to replace the
 original random owned listing display. No listing ID is needed. The output
 is rendered by Luster's random-listing embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'random-owned', get_defined_vars());
}
