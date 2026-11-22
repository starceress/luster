<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Enthusiast's show_join.php. Drop this file and
 luster-bridge.php into your Enthusiast folder to replace the original join
 form. The listing is auto-detected from Enthusiast's $listing variable and
 the form is rendered by Luster's join embed.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('enthusiast', 'join', get_defined_vars());
}
