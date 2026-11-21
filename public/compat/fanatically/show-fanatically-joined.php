<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-joined.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original joined listings display. No listing ID is needed because this shows
 all joined listings. The output is rendered by Luster's joined embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'joined', get_defined_vars());
}
