<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-owned.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original owned listings display. No listing ID is needed because this shows
 all owned listings. The output is rendered by Luster's owned embed. Like
 Fanatically's, it shows the pending, upcoming, closed, adopted-out or past
 listings when the address has ?status= or the page sets $fanatically_status.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'owned', get_defined_vars());
}
