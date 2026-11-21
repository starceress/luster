<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Fanatically's show-fanatically-rules.php. Drop this
 file and luster-bridge.php into your Fanatically folder to replace the
 original membership rules display. The listing is auto-detected from
 Fanatically's $fanatically_listing_id variable and rendered by Luster's
 rules-gate embed. Place it before your join form embed, same as Fanatically's
 original.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('fanatically', 'rules', get_defined_vars());
}
