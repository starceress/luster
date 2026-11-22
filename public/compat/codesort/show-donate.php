<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for CodeSort's show-donate.php. Drop this file and
 luster-bridge.php into your CodeSort folder to replace the original fan code
 donation form. The listing is auto-detected from CodeSort's $listing variable
 and the submission form is rendered by Luster's codes-submit embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('codesort', 'donate', get_defined_vars());
}
