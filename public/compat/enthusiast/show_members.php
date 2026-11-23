<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Compatibility shim for Enthusiast's show_members.php. Drop this file and
 luster-bridge.php into your Enthusiast folder to replace the original member
 list. The listing is auto-detected from Enthusiast's $listing variable and
 the member list is rendered by Luster's members embed. Right after
 show_sort.php, which already drew the same list, this shows nothing.
*/

require __DIR__ . '/luster-bridge.php';

if ($luster_bridge_ready) {
    echo \Luster\Support\CompatBridge::show('enthusiast', 'members', get_defined_vars());
}
