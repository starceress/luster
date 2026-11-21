<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-random-joined.php. Drop
 this file and luster-bridge.php into your Fanatically folder to replace the
 original random joined listing display. No listing ID is needed. The output
 is rendered by Luster's random-joined-listing embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'random-joined', get_defined_vars());
}
