<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-wishlist.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original wishlist display. No listing ID is needed because the wishlist is a
 collective-level feature. The output is rendered by Luster's wishlist embed
 (requires the Wishlist add-on to be installed).
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'wishlist', get_defined_vars());
}
