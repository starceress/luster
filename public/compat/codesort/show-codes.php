<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for CodeSort's show-codes.php. Drop this file and
 luster-bridge.php into your CodeSort folder to replace the original fan
 codes gallery. The listing is auto-detected from CodeSort's $listing variable
 and the codes are rendered by Luster's codes embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('codesort', 'codes', get_defined_vars());
}
