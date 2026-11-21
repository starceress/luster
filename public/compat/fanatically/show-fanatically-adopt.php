<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-adopt.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original adoption listings + application form display. No listing ID is
 needed — this is a collective-level page showing every listing available for
 adoption, matching Fanatically's own file (which never filters by a single
 listing either). The output is rendered by Luster's adopt embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'adopt', get_defined_vars());
}
